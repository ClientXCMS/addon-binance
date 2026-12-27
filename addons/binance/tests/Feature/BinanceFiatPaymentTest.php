<?php

namespace Binance\Tests\Feature;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Extensions\ExtensionManager;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Store\GatewayService;
use Closure;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BinanceFiatPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    /** What the next order created announces, then what the order reads once paid. */
    private array $created = [];

    private array $paid = [];

    /** The order that Binance Pay cannot read. */
    private ?string $unreadable = null;

    /** The seconds given to the last reading of an order. */
    private ?int $waited = null;

    /** The only order paid, when several are opened. */
    private ?string $paidOrder = null;

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        ExtensionManager::writeExtensionJson([
            'addons' => [[
                'uuid' => 'binance',
                'type' => 'addon',
                'version' => '1.0.1',
                'enabled' => true,
                'installed' => true,
                'api' => ['name' => 'Binance', 'providers' => [['provider' => 'App\\Addons\\Binance\\BinanceServiceProvider']]],
            ]],
        ]);
        $app['extension']->autoload($app);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Http::preventStrayRequests();
        config(['binance.api_key' => 'key-from-config', 'binance.secret_key' => 'secret-from-config']);
        $this->seed(EmailTemplateSeeder::class);
        Gateway::updateOrCreate(['uuid' => 'binance'], ['name' => 'Binance', 'status' => 'active']);
        Cache::forget('gateways');
        $this->customer = $this->createCustomerModel();
        $this->invoice = Invoice::factory()->create([
            'customer_id' => $this->customer->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => 'EUR',
            'subtotal' => 19.9,
            'tax' => 0,
            'total' => 19.9,
            'paymethod' => 'binance',
        ]);
        Http::fake([
            'bpay.binanceapi.com/binancepay/openapi/v3/order' => fn (Request $request) => Http::response(['status' => 'SUCCESS', 'code' => '000000', 'data' => $this->created + [
                'currency' => 'USDT',
                'totalFee' => '23.17377391',
                'fiatCurrency' => $request['fiatCurrency'],
                'fiatAmount' => (string) $request['fiatAmount'],
                'checkoutUrl' => 'https://pay.example.com/checkout',
            ]]),
            'bpay.binanceapi.com/binancepay/openapi/v2/order/query' => function (Request $request, array $options) {
                $this->waited = $options['timeout'];

                return $request['merchantTradeNo'] === $this->unreadable ? Http::response('', 503) : Http::response(['status' => 'SUCCESS', 'code' => '000000', 'data' => $this->paid + [
                    'merchantTradeNo' => $request['merchantTradeNo'],
                    'status' => in_array($this->paidOrder, [null, $request['merchantTradeNo']], true) ? 'PAID' : 'INITIAL',
                    'currency' => 'USDT',
                    'orderAmount' => '23.17377391',
                ]]);
            },
            '*' => Http::response('', 500),
        ]);
    }

    public static function fiatCurrencies(): array
    {
        return ['euros' => ['EUR'], 'dollars' => ['USD']];
    }

    #[DataProvider('fiatCurrencies')]
    public function test_an_invoice_in_a_fiat_currency_is_paid_by_the_order_created_for_it(string $currency): void
    {
        $this->invoice->update(['currency' => $currency]);

        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v3/order')
            && $request['merchantTradeNo'] === $this->invoice->fresh()->external_id
            && $request['fiatAmount'] === 19.9
            && $request['fiatCurrency'] === $currency
            && $request['description'] !== ''
            && count($request['goodsDetails']) === 1
            && ! isset($request['orderAmount'], $request['currency']));
        $this->assertInvoiceStaysUnpaid();

        $this->returnFromBinance()->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertEquals(19.9, $this->invoice->fresh()->total);
    }

    public static function ordersThatDoNotMatch(): array
    {
        return [
            'smaller amount' => [['orderAmount' => '23.17377390']],
            'larger amount' => [['orderAmount' => '23.17377392']],
            'amount of the invoice' => [['orderAmount' => '19.90']],
            'missing amount' => [['orderAmount' => null]],
            'other currency' => [['currency' => 'USDC']],
            'currency of the invoice' => [['currency' => 'EUR']],
            'other reference' => [['merchantTradeNo' => 'ctx999999xAbCdEf0123456789']],
            'not paid yet' => [['status' => 'PENDING']],
        ];
    }

    #[DataProvider('ordersThatDoNotMatch')]
    public function test_an_order_that_differs_from_the_announced_one_leaves_the_invoice_unpaid(array $order): void
    {
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->paid = $order;

        $this->assertReturnIsRefused();
    }

    public function test_an_invoice_whose_amount_due_changed_since_the_order_stays_unpaid(): void
    {
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->invoice->fresh()->forceFill(['subtotal' => 29.9, 'total' => 29.9])->save();

        $this->assertReturnIsRefused();
    }

    public function test_an_invoice_whose_currency_changed_since_the_order_stays_unpaid(): void
    {
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->invoice->fresh()->update(['currency' => 'USD']);

        $this->assertReturnIsRefused();
    }

    public function test_an_order_without_an_announcement_of_its_own_leaves_the_invoice_unpaid(): void
    {
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->invoice->fresh()->update(['external_id' => 'ctx'.$this->invoice->id.'xAbCdEf0123456789']);

        $this->assertReturnIsRefused();
        $invoice = $this->invoice->fresh();
        $invoice->attachMetadata('binance_order_'.$invoice->external_id, json_encode(['due' => '19.90', 'due_currency' => 'EUR']));
        $this->paid = ['currency' => '', 'orderAmount' => ''];
        $this->assertReturnIsRefused();
        $invoice->metadata()->delete();
        $this->assertReturnIsRefused();
    }

    public static function openedOrders(): array
    {
        return ['the first' => [0], 'the second' => [1], 'the last' => [2]];
    }

    #[DataProvider('openedOrders')]
    public function test_each_order_opened_for_an_invoice_settles_it(int $paid): void
    {
        $orders = [$this->openedOrder('21.10000001'), $this->openedOrder('22.20000002'), $this->openedOrder('23.30000003')];
        $this->paidOrder = $orders[$paid]['merchantTradeNo'];
        $this->paid = ['orderAmount' => ['21.10000001', '22.20000002', '23.30000003'][$paid]];

        $this->get($orders[$paid]['returnUrl'])->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertSame($this->paidOrder, $this->invoice->fresh()->external_id);
    }

    public function test_an_order_is_settled_at_the_amount_announced_for_it(): void
    {
        $first = $this->openedOrder('21.10000001');
        $this->openedOrder('22.20000002');
        $this->paidOrder = $first['merchantTradeNo'];
        $this->paid = ['orderAmount' => '22.20000002'];

        $this->get($first['returnUrl'])->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    public function test_the_return_address_of_an_order_suits_binance_pay(): void
    {
        $address = $this->openedOrder('21.10000001')['returnUrl'];

        parse_str((string) parse_url($address, PHP_URL_QUERY), $parameters);
        $this->assertCount(1, $parameters);
        $this->assertLessThanOrEqual(256, strlen($address));
    }

    public function test_a_return_for_an_order_that_was_not_opened_for_the_invoice_leaves_it_unpaid(): void
    {
        $mine = $this->invoice;
        $this->invoice = Invoice::factory()->create($mine->only(['customer_id', 'status', 'currency', 'subtotal', 'tax', 'total', 'paymethod']));
        $other = $this->openedOrder('21.10000001')['merchantTradeNo'];
        $this->invoice = $mine;
        $this->openedOrder('21.10000001');
        $this->paid = ['orderAmount' => '21.10000001'];

        foreach ([$other, 'ctx'.$mine->id.'xAbCdEf0123456789', [$other]] as $order) {
            $this->get(route('gateways.return', ['invoice' => $mine, 'gateway' => 'binance', 'order' => $order]))
                ->assertSessionHas('error', __('store.checkout.wrong_payment'));
            $this->assertInvoiceStaysUnpaid();
        }
    }

    public function test_a_paid_order_settles_its_invoice_without_the_return_of_the_customer(): void
    {
        $first = $this->openedOrder('21.10000001');
        $this->openedOrder('22.20000002');
        $this->paidOrder = $first['merchantTradeNo'];
        $this->paid = ['orderAmount' => '21.10000001'];
        auth('web')->logout();

        $this->artisan('binance:settle')->expectsOutputToContain('1 invoice(s) settled')->assertSuccessful();

        $this->assertSame([$this->paidOrder], $this->ordersRead());
        $paid = $this->invoice->fresh();
        $this->assertSame([Invoice::STATUS_PAID, $this->paidOrder], [$paid->status, $paid->external_id]);
        $this->travel(5)->minutes();
        $this->artisan('binance:settle')->expectsOutputToContain('0 order(s) read')->assertSuccessful();
        $this->actingAs($this->customer)->get($first['returnUrl'])->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionMissing('error');
        $this->assertEquals($paid->paid_at, $this->invoice->fresh()->paid_at);
        $this->assertSame(1, ActionLog::where('action', ActionLog::INVOICE_PAID)->where('model_id', $this->invoice->id)->count());
    }

    #[DataProvider('ordersThatDoNotMatch')]
    public function test_an_order_read_by_the_scheduler_that_differs_from_the_announced_one_leaves_the_invoice_unpaid(array $order): void
    {
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->paid = $order;

        $this->artisan('binance:settle')->expectsOutputToContain('1 order(s) read, 0 invoice(s) settled')->assertSuccessful();

        $this->assertInvoiceStaysUnpaid();
    }

    public static function ordersLeftAside(): array
    {
        return [
            'invoice cancelled' => [fn (Invoice $invoice) => $invoice->forceFill(['status' => Invoice::STATUS_CANCELLED])->saveQuietly()],
            'invoice deleted' => [fn (Invoice $invoice) => $invoice->forceFill(['deleted_at' => now()])->saveQuietly()],
            'other payment method' => [fn (Invoice $invoice) => $invoice->forceFill(['paymethod' => 'stripe'])->saveQuietly()],
            'payment method hidden' => [fn () => Gateway::where('uuid', 'binance')->update(['status' => 'hidden'])],
            'no key' => [fn () => config(['binance.api_key' => null])],
            'no secret' => [fn () => config(['binance.secret_key' => null])],
        ];
    }

    #[DataProvider('ordersLeftAside')]
    public function test_the_scheduler_reads_the_orders_of_pending_invoices_paid_by_binance_pay_only(Closure $change): void
    {
        $this->openedOrder('21.10000001');
        $change($this->invoice->fresh());

        $this->artisan('binance:settle')->doesntExpectOutputToContain('1 order(s) read')->assertSuccessful();

        $this->assertSame([], $this->ordersRead());
    }

    public function test_the_scheduler_reads_an_order_during_the_time_set(): void
    {
        config(['binance.orders_max_age' => 60]);
        $this->paidOrder = 'none';
        $reference = $this->openedOrder('21.10000001')['merchantTradeNo'];

        $this->travel(59)->minutes();
        $this->artisan('binance:settle')->assertSuccessful();
        $this->assertSame([$reference], $this->ordersRead());

        $this->travel(2)->minutes();
        $this->artisan('binance:settle')->assertSuccessful();
        $this->assertSame([$reference], $this->ordersRead());
    }

    public function test_the_scheduler_reads_a_set_number_of_orders_in_turn(): void
    {
        config(['binance.orders_per_run' => 2]);
        $this->paidOrder = 'none';
        $orders = [];
        foreach (range(0, 2) as $i) {
            $orders[] = $this->openedOrder('21.10000001')['merchantTradeNo'];
            $this->travel(1)->minutes();
        }

        $this->artisan('binance:settle')->assertSuccessful();
        $this->assertSame([$orders[0], $orders[1]], $this->ordersRead());

        $this->travel(5)->minutes();
        $this->artisan('binance:settle')->assertSuccessful();
        $this->assertSame([$orders[0], $orders[1], $orders[2], $orders[0]], $this->ordersRead());
    }

    public function test_an_order_that_cannot_be_read_or_settled_does_not_hold_the_others(): void
    {
        $invoices = [$this->invoice];
        foreach (range(1, 2) as $i) {
            $invoices[] = Invoice::factory()->create($this->invoice->only(['customer_id', 'status', 'currency', 'subtotal', 'tax', 'total', 'paymethod']));
        }
        $references = [];
        foreach ($invoices as $this->invoice) {
            $references[] = $this->openedOrder('23.17377391')['merchantTradeNo'];
        }
        $this->unreadable = $references[0];
        Event::listen(InvoiceCompleted::class, fn (InvoiceCompleted $event) => throw_if($event->invoice->id === $invoices[1]->id, new RuntimeException('Refused for '.$this->customer->email)));
        $journal = '';
        Log::listen(function ($line) use (&$journal) {
            $journal .= $line->message.json_encode($line->context);
        });

        $this->artisan('binance:settle')->expectsOutputToContain('3 order(s) read, 1 invoice(s) settled, 1 error(s).')->assertFailed();

        $this->assertSame(Invoice::STATUS_PENDING, $invoices[0]->fresh()->status);
        $this->assertSame(Invoice::STATUS_PAID, $invoices[2]->fresh()->status);
        $this->assertStringContainsString('Binance Pay Query Error', $journal);
        $this->assertStringContainsString('Binance Pay order not settled', $journal);
        foreach (['key-from-config', 'secret-from-config', $this->customer->email] as $private) {
            $this->assertStringNotContainsString($private, $journal);
        }
    }

    public function test_the_orders_are_read_every_five_minutes_with_a_short_wait(): void
    {
        $task = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'binance:settle'));
        $this->assertSame('*/5 * * * *', $task->expression);
        $this->assertTrue($task->withoutOverlapping);
        $this->openedOrder('21.10000001');

        $this->artisan('binance:settle')->assertSuccessful();

        $this->assertSame(5, $this->waited);
    }

    /** The references read from Binance Pay, in order. */
    private function ordersRead(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/order/query'))->map(fn (array $call) => $call[0]['merchantTradeNo'])->values()->all();
    }

    private function openedOrder(string $announced): array
    {
        $this->created = ['totalFee' => $announced];
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');

        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/v3/order'))->last()[0]->data();
    }

    public static function announcementsThatDoNotMatch(): array
    {
        return [
            'other fiat amount' => [['fiatAmount' => '19.89']],
            'other fiat currency' => [['fiatCurrency' => 'USD']],
            'no fiat amount' => [['fiatAmount' => null]],
            'no amount to pay' => [['totalFee' => null]],
            'no order currency' => [['currency' => null]],
        ];
    }

    #[DataProvider('announcementsThatDoNotMatch')]
    public function test_an_order_announced_for_something_else_brings_the_customer_back_to_the_payable_invoice(array $announcement): void
    {
        $this->created = $announcement;

        $this->payWithBinance()
            ->assertRedirect(route('front.invoices.show', $this->invoice))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
        $this->assertSame($this->invoice->external_id, $this->invoice->fresh()->external_id);
        $this->assertSame(0, $this->invoice->metadata()->where('key', 'like', 'binance_order%')->count());
    }

    public function test_binance_pay_is_offered_for_the_currencies_it_takes(): void
    {
        if (! method_exists(GatewayService::class, 'getAvailableFor')) {
            $this->markTestSkipped('The payment methods are filtered by currency from ClientXCMS 2.18.');
        }

        foreach (['EUR' => true, 'USD' => true, 'USDT' => true, 'GBP' => false, 'CAD' => false, 'CHF' => false] as $currency => $offered) {
            $this->assertSame($offered, GatewayService::getAvailableFor($currency)->contains('uuid', 'binance'), $currency);
        }
    }

    private function payWithBinance()
    {
        return $this->actingAs($this->customer)
            ->get(route('front.invoices.pay', ['invoice' => $this->invoice, 'gateway' => 'binance']));
    }

    private function assertReturnIsRefused(): void
    {
        $this->returnFromBinance()
            ->assertRedirect(route('front.invoices.show', $this->invoice))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));
        $this->assertInvoiceStaysUnpaid();
    }

    private function returnFromBinance()
    {
        return $this->actingAs($this->customer)
            ->get(route('gateways.return', ['invoice' => $this->invoice, 'gateway' => 'binance']));
    }

    private function assertInvoiceStaysUnpaid(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->invoice->fresh()->status);
        $this->assertNull($this->invoice->fresh()->paid_at);
    }
}
