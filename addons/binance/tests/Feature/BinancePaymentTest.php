<?php

namespace Binance\Tests\Feature;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Extensions\ExtensionManager;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BinancePaymentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    private string $reference;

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
        $this->reference = 'ctx'.$this->invoice->id.'xAbCdEf0123456789';
        $this->announce('19.90');
    }

    /** The order created for the invoice, as announced: one USDT for one euro. */
    private function announce(string $amount): void
    {
        $this->invoice->update(['external_id' => $this->reference]);
        $this->invoice->attachMetadata('binance_order_'.$this->reference, json_encode([
            'currency' => 'USDT',
            'amount' => $amount,
            'due' => $amount,
            'due_currency' => 'EUR',
        ]));
    }

    private function fakeBinance(array $order = []): void
    {
        Http::fake([
            'bpay.binanceapi.com/binancepay/openapi/v2/order/query' => fn () => Http::response(['status' => 'SUCCESS', 'code' => '000000', 'data' => array_merge([
                'merchantTradeNo' => $this->reference,
                'status' => 'PAID',
                'currency' => 'USDT',
                'orderAmount' => '19.90',
            ], $order)]),
            'bpay.binanceapi.com/binancepay/openapi/v2/order' => Http::response(['status' => 'SUCCESS', 'data' => ['checkoutUrl' => 'https://pay.example.com/checkout']]),
            '*' => Http::response('', 500),
        ]);
    }

    private function returnFromBinance()
    {
        return $this->actingAs($this->customer)
            ->get(route('gateways.return', ['invoice' => $this->invoice, 'gateway' => 'binance']));
    }

    private function payWithBinance()
    {
        return $this->actingAs($this->customer)
            ->get(route('front.invoices.pay', ['invoice' => $this->invoice, 'gateway' => 'binance']));
    }

    private function assertInvoiceStaysUnpaid(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->invoice->fresh()->status);
        $this->assertNull($this->invoice->fresh()->paid_at);
    }

    public static function matchingAmounts(): array
    {
        return ['two decimals' => ['19.90'], 'trimmed' => ['19.9'], 'eight decimals' => ['19.90000000'], 'json number' => [19.9]];
    }

    #[DataProvider('matchingAmounts')]
    public function test_a_paid_order_that_matches_the_invoice_settles_it(string|float $amount): void
    {
        $this->fakeBinance(['orderAmount' => $amount]);

        $this->returnFromBinance()->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    public static function ordersThatDoNotMatch(): array
    {
        return [
            'smaller amount' => [['orderAmount' => '19.89']],
            'larger amount' => [['orderAmount' => '19.91']],
            'amount below the cent' => [['orderAmount' => '19.89999999']],
            'unreadable amount' => [['orderAmount' => '19.90 EUR']],
            'missing amount' => [['orderAmount' => null]],
            'other currency' => [['currency' => 'USD']],
            'missing currency' => [['currency' => null]],
            'other reference' => [['merchantTradeNo' => 'ctx999999xAbCdEf0123456789']],
            'missing reference' => [['merchantTradeNo' => null]],
            'not paid yet' => [['status' => 'PENDING']],
        ];
    }

    #[DataProvider('ordersThatDoNotMatch')]
    public function test_an_order_that_does_not_match_the_invoice_leaves_it_unpaid(array $order): void
    {
        $this->fakeBinance($order);

        $this->returnFromBinance()
            ->assertRedirect(route('front.invoices.show', $this->invoice))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    public function test_the_reference_of_another_invoice_leaves_it_unpaid(): void
    {
        $this->reference = 'ctx'.$this->invoice->id.'9xAbCdEf0123456789';
        $this->announce('19.90');
        $this->fakeBinance();

        $this->returnFromBinance()->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    public function test_an_unreachable_provider_leaves_the_invoice_unpaid(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->returnFromBinance()->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    public function test_a_second_return_does_not_settle_the_invoice_twice(): void
    {
        $this->fakeBinance();
        $stale = $this->invoice->fresh();
        Event::fake([InvoiceCompleted::class]);

        $this->returnFromBinance();
        $paidAt = $this->invoice->fresh()->paid_at;
        $this->travel(5)->minutes();
        $this->returnFromBinance();
        Gateway::where('uuid', 'binance')->first()->processPayment($stale, request());

        $this->assertEquals($paidAt, $this->invoice->fresh()->paid_at);
        Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
        $this->assertSame(1, ActionLog::where('action', ActionLog::INVOICE_PAID)->where('model_id', $this->invoice->id)->count());
    }

    public function test_a_new_order_carries_the_reference_amount_and_currency_of_the_invoice(): void
    {
        $this->fakeBinance();
        $this->invoice->update(['currency' => 'usdt']);

        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');

        $reference = $this->invoice->fresh()->external_id;
        $this->assertMatchesRegularExpression('/^ctx'.$this->invoice->id.'x[A-Za-z0-9]+$/', $reference);
        $this->assertSame(32, strlen($reference));
        $this->assertNotSame($this->reference, $reference);
        Http::assertSent(fn (Request $request) => $request->hasHeader('BinancePay-Signature')
            && $request['merchantTradeNo'] === $reference
            && $request['orderAmount'] === 19.9
            && $request['currency'] === 'USDT');
    }

    public function test_the_order_of_a_partly_paid_invoice_carries_the_amount_left(): void
    {
        $this->fakeBinance();
        $this->payFiveFromTheBalance('USDT');

        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/order') && $request['orderAmount'] === 14.9);
    }

    public function test_a_paid_order_of_the_amount_left_settles_a_partly_paid_invoice(): void
    {
        $this->fakeBinance(['orderAmount' => '14.90']);
        $this->payFiveFromTheBalance('EUR');
        $this->announce('14.90');

        $this->returnFromBinance()->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertEquals(19.9, $this->invoice->fresh()->total);
    }

    public function test_an_invoice_in_an_order_currency_is_settled_at_its_own_amount(): void
    {
        $this->invoice->update(['currency' => 'USDT', 'total' => 29.9, 'subtotal' => 29.9]);
        Event::fake([InvoiceCompleted::class]);
        $this->fakeBinance(['orderAmount' => '29.90']);
        $this->payWithBinance()->assertRedirect('https://pay.example.com/checkout');
        $this->reference = $this->invoice->fresh()->external_id;

        $this->returnFromBinance()->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    public function test_an_order_opened_without_an_announcement_settles_an_invoice_in_its_currency(): void
    {
        $this->forgetTheAnnouncement('USDT');
        Event::fake([InvoiceCompleted::class]);
        $this->fakeBinance();

        $this->returnFromBinance()->assertSessionHas('success', __('store.checkout.success'));

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    public static function ordersWithoutAnAnnouncement(): array
    {
        return [
            'smaller amount' => ['USDT', ['orderAmount' => '19.89']],
            'other currency' => ['USDT', ['currency' => 'BUSD']],
            'other reference' => ['USDT', ['merchantTradeNo' => 'ctx999999xAbCdEf0123456789']],
            'not paid yet' => ['USDT', ['status' => 'INITIAL']],
            'invoice in euros' => ['EUR', ['currency' => 'EUR']],
        ];
    }

    #[DataProvider('ordersWithoutAnAnnouncement')]
    public function test_an_order_without_an_announcement_that_does_not_match_leaves_the_invoice_unpaid(string $currency, array $order): void
    {
        $this->forgetTheAnnouncement($currency);
        $this->fakeBinance($order);

        $this->returnFromBinance()->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    public function test_an_order_without_an_announcement_is_only_the_one_recorded_on_the_invoice(): void
    {
        $this->forgetTheAnnouncement('USDT');
        $this->reference = 'ctx'.$this->invoice->id.'xZyXwVu9876543210';
        $this->fakeBinance();

        $this->actingAs($this->customer)
            ->get(route('gateways.return', ['invoice' => $this->invoice, 'gateway' => 'binance', 'order' => $this->reference]))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
    }

    private function forgetTheAnnouncement(string $currency): void
    {
        $this->invoice->update(['currency' => $currency]);
        $this->invoice->metadata()->delete();
    }

    private function payFiveFromTheBalance(string $currency): void
    {
        $this->invoice->forceFill(['currency' => $currency, 'balance' => 5, 'issued_at' => now()])->save();
    }

    public static function refusedOrders(): array
    {
        return [
            'refused in the body' => [200, ['status' => 'FAIL', 'code' => '400202', 'errorMessage' => 'refused']],
            'refused by the status' => [400, ['status' => 'FAIL', 'code' => '400202', 'errorMessage' => 'refused']],
            'no checkout address' => [200, ['status' => 'SUCCESS', 'data' => []]],
        ];
    }

    #[DataProvider('refusedOrders')]
    public function test_an_order_that_cannot_be_created_brings_the_customer_back_to_the_payable_invoice(int $status, array $body): void
    {
        Http::fake(['bpay.binanceapi.com/*' => Http::response($body, $status), '*' => Http::response('', 500)]);
        $this->invoice->update(['currency' => 'USDT']);

        $this->payWithBinance()
            ->assertRedirect(route('front.invoices.show', $this->invoice))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));

        $this->assertInvoiceStaysUnpaid();
        $this->assertSame($this->reference, $this->invoice->fresh()->external_id);
    }

    public function test_an_invoice_in_a_currency_binance_does_not_accept_stays_payable_without_an_order(): void
    {
        $this->fakeBinance();
        $this->invoice->update(['currency' => 'GBP']);

        // From ClientXCMS 2.18 the invoice page no longer reaches a payment method that refuses its currency.
        $this->payWithBinance()->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionHas('error');
        $refusal = Gateway::where('uuid', 'binance')->first()->createPayment($this->invoice->fresh(), request());

        $this->assertSame(route('front.invoices.show', $this->invoice), $refusal->getTargetUrl());
        $this->assertSame(__('binance::lang.currency_not_supported', ['currency' => 'GBP']), session('error'));

        $this->assertNotSame('binance::lang.currency_not_supported', __('binance::lang.currency_not_supported'));
        $this->assertInvoiceStaysUnpaid();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'binanceapi.com'));
    }

    public function test_requests_are_signed_with_the_configured_keys(): void
    {
        $this->fakeBinance();

        $this->returnFromBinance();

        Http::assertSent(function (Request $request) {
            if (! $request->hasHeader('BinancePay-Signature')) {
                return false;
            }
            $signed = $request->header('BinancePay-Timestamp')[0]."\n".$request->header('BinancePay-Nonce')[0]."\n".$request->body()."\n";

            return $request->header('BinancePay-Certificate-SN') === ['key-from-config']
                && $request->header('BinancePay-Signature') === [strtoupper(hash_hmac('sha512', $signed, 'secret-from-config'))];
        });
    }

    public function test_the_existing_environment_variables_feed_the_configuration(): void
    {
        $_ENV['BINANCE_API_KEY'] = $_SERVER['BINANCE_API_KEY'] = 'key-from-env';
        $_ENV['BINANCE_SECRET_KEY'] = $_SERVER['BINANCE_SECRET_KEY'] = 'secret-from-env';

        try {
            $config = require base_path('addons/binance/config/binance.php');
        } finally {
            unset($_ENV['BINANCE_API_KEY'], $_SERVER['BINANCE_API_KEY'], $_ENV['BINANCE_SECRET_KEY'], $_SERVER['BINANCE_SECRET_KEY']);
        }

        $this->assertSame(['api_key' => 'key-from-env', 'secret_key' => 'secret-from-env'], Arr::only($config, ['api_key', 'secret_key']));
    }

    public function test_the_settings_form_shows_the_configured_keys(): void
    {
        $form = Gateway::where('uuid', 'binance')->first()->paymentType()->configForm()->render();

        $this->assertStringContainsString('key-from-config', $form);
        $this->assertStringContainsString('secret-from-config', $form);
    }
}
