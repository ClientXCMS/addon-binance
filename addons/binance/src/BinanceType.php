<?php

namespace App\Addons\Binance;

use App\Abstracts\AbstractGatewayType;
use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Helpers\EnvEditor;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Metadata;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BinanceType extends AbstractGatewayType implements GatewayTypeInterface
{
    const UUID = 'binance';
    private const API_URL = 'https://bpay.binanceapi.com/binancepay/openapi';
    private const REFERENCE_LENGTH = 32;
    private const TIMEOUT = 15;
    // Order currencies listed by Create Order v2, which refuses fiat ones.
    private const CURRENCIES = ['BUSD', 'USDT', 'MBOX'];
    // Converted by Create Order v3, which announces the amount to pay in the currency of the order.
    private const FIAT_CURRENCIES = ['EUR', 'USD'];
    // One per order opened, followed by its reference: a customer may pay any of them.
    private const ANNOUNCED_ORDER = 'binance_order_';
    protected string $name = 'Binance';
    protected string $uuid = self::UUID;
    protected string $icon = 'bi bi-wallet2';

    public static function acceptsCurrency(?string $currency): bool
    {
        return in_array(strtoupper((string) $currency), [...self::CURRENCIES, ...self::FIAT_CURRENCIES], true);
    }

    private static function isFiat(string $currency): bool
    {
        return in_array(strtoupper($currency), self::FIAT_CURRENCIES, true);
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        if (!self::acceptsCurrency($invoice->currency)) {
            return $this->backToInvoice($invoice, __('binance::lang.currency_not_supported', ['currency' => $invoice->currency]));
        }

        $prefix = $this->referencePrefix($invoice);
        $reference = $prefix . Str::random(self::REFERENCE_LENGTH - strlen($prefix));

        try {
            $due = $this->expectedAmount($invoice);
            $currency = strtoupper($invoice->currency);
            $fiat = self::isFiat($currency);
            $goods = [
                'goodsType' => '01',
                'goodsCategory' => 'D000',
                'referenceGoodsId' => (string) $invoice->id,
                'goodsName' => 'Invoice #' . $invoice->id,
                'goodsDetail' => 'Payment for invoice #' . $invoice->id
            ];
            $body = $this->send($fiat ? '/v3/order' : '/v2/order', [
                'env' => [
                    'terminalType' => 'WEB'
                ],
                'merchantTradeNo' => $reference,
                'returnUrl' => $dto->returnUri . '?order=' . $reference,
                'cancelUrl' => $dto->cancelUri
            ] + ($fiat ? [
                'fiatAmount' => (float) $due,
                'fiatCurrency' => $currency,
                'description' => $goods['goodsDetail'],
                'goodsDetails' => [$goods]
            ] : [
                'orderAmount' => (float) $due,
                'currency' => $currency,
                'goods' => $goods
            ]));

            $order = $body['data'] ?? [];
            $checkoutUrl = $order['checkoutUrl'] ?? null;
            $announced = !$fiat || $this->announces($order, $due, $currency);

            if (($body['status'] ?? 'FAIL') === 'SUCCESS' && $checkoutUrl && $announced) {
                $invoice->attachMetadata(self::ANNOUNCED_ORDER . $reference, json_encode([
                    'currency' => $fiat ? (string) $order['currency'] : $currency,
                    'amount' => $fiat ? (string) $order['totalFee'] : $due,
                    'due' => $due,
                    'due_currency' => $currency,
                ]));
                $invoice->update(['external_id' => $reference]);
                return redirect($checkoutUrl);
            }
            \Log::error('Binance Pay did not create the order', ['invoice_id' => $invoice->id, 'code' => $body['code'] ?? null]);
        } catch (\Exception $e) {
            \Log::error('Binance Pay Create Error: ' . $e->getMessage());
        }

        return $this->backToInvoice($invoice, __('store.checkout.wrong_payment'));
    }

    public function image(): string
    {
        return "https://upload.wikimedia.org/wikipedia/commons/thumb/e/e8/Binance_Logo.svg/960px-Binance_Logo.svg.png";
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        if (!$invoice->canPay()) {
            return redirect()->route('front.invoices.show', $invoice);
        }

        $reference = $request->query('order', $invoice->external_id);
        if (!is_string($reference) || !$this->settle($invoice, $reference)) {
            \Log::warning('Binance Pay order does not settle the invoice', ['invoice_id' => $invoice->id]);

            return $this->backToInvoice($invoice, __('store.checkout.wrong_payment'));
        }

        return redirect()->route('front.invoices.show', $invoice)->with('success', __('store.checkout.success'));
    }

    /** The one way an order settles its invoice, when the customer comes back as when the scheduler reads it. */
    public function settle(Invoice $invoice, string $reference, int $timeout = self::TIMEOUT): bool
    {
        if (!$invoice->canPay() || !$this->hasMatchingPaidOrder($invoice, $reference, $timeout)) {
            return false;
        }
        $invoice->update(['external_id' => $reference]);
        $invoice->complete();

        return true;
    }

    /** The orders to read again, the one read the longest ago first: their key ends with their reference. */
    public static function openOrders(int $minutes, int $limit): Collection
    {
        return Metadata::select('metadata.*')
            ->join('invoices', 'invoices.id', '=', 'metadata.model_id')
            ->where('metadata.model_type', (new Invoice)->getMorphClass())
            ->where('metadata.key', 'like', str_replace('_', '\\_', self::ANNOUNCED_ORDER) . '%')
            ->where('metadata.created_at', '>=', now()->subMinutes($minutes))
            ->where('invoices.status', Invoice::STATUS_PENDING)
            ->where('invoices.paymethod', self::UUID)
            ->whereNull('invoices.deleted_at')
            ->orderBy('metadata.updated_at')
            ->orderBy('metadata.id')
            ->limit($limit)
            ->get();
    }

    public static function referenceOf(Metadata $order): string
    {
        return substr($order->key, strlen(self::ANNOUNCED_ORDER));
    }

    public function configForm(array $context = [])
    {
        return view('binance_admin::gateway');
    }

    public function saveConfig(array $data)
    {
        EnvEditor::updateEnv([
            'BINANCE_API_KEY' => $data['api_key'],
            'BINANCE_SECRET_KEY' => $data['secret_key'],
        ]);
    }

    public function validate(): array
    {
        return [
            'api_key' => ['required', 'string'],
            'secret_key' => ['required', 'string'],
        ];
    }

    private function backToInvoice(Invoice $invoice, string $error): RedirectResponse
    {
        return redirect()->route('front.invoices.show', $invoice)->with('error', $error);
    }

    private function hasMatchingPaidOrder(Invoice $invoice, string $reference, int $timeout): bool
    {
        if (!str_starts_with($reference, $this->referencePrefix($invoice))) {
            return false;
        }

        $expected = $this->expectedOrder($invoice, $reference);
        if ($expected === null) {
            return false;
        }

        try {
            $body = $this->send('/v2/order/query', ['merchantTradeNo' => $reference], $timeout);
        } catch (\Exception $e) {
            \Log::error('Binance Pay Query Error: ' . $e->getMessage());

            return false;
        }
        $order = $body['data'] ?? [];

        return ($body['status'] ?? '') === 'SUCCESS'
            && ($order['status'] ?? '') === 'PAID'
            && ($order['merchantTradeNo'] ?? '') === $reference
            && strcasecmp((string) ($order['currency'] ?? ''), $expected['currency']) === 0
            && $this->normalizeAmount((string) ($order['orderAmount'] ?? '')) === $this->normalizeAmount($expected['amount']);
    }

    private function announces(array $order, string $due, string $currency): bool
    {
        return !empty($order['currency'])
            && $this->normalizeAmount((string) ($order['totalFee'] ?? '')) !== null
            && ($order['fiatCurrency'] ?? '') === $currency
            && $this->normalizeAmount((string) ($order['fiatAmount'] ?? '')) === $this->normalizeAmount($due);
    }

    private function expectedOrder(Invoice $invoice, string $reference): ?array
    {
        $due = $this->expectedAmount($invoice);
        $announcement = $invoice->getMetadata(self::ANNOUNCED_ORDER . $reference);
        // Opened before the orders were announced on their invoice.
        if ($announcement === null && $reference === $invoice->external_id && !self::isFiat($invoice->currency)) {
            return ['currency' => $invoice->currency, 'amount' => $due];
        }
        $announced = (array) json_decode((string) $announcement, true)
            + array_fill_keys(['currency', 'amount', 'due', 'due_currency'], '');
        $isStillDue = [$announced['due'], $announced['due_currency']] === [$due, strtoupper($invoice->currency)];

        return $isStillDue && $this->normalizeAmount((string) $announced['amount']) !== null ? $announced : null;
    }

    private function referencePrefix(Invoice $invoice): string
    {
        return 'ctx' . $invoice->id . 'x';
    }

    private function expectedAmount(Invoice $invoice): string
    {
        // Invoice::amountDue() appeared in ClientXCMS 2.18.
        $amount = method_exists($invoice, 'amountDue') ? $invoice->amountDue() : $invoice->total;

        return number_format((float) $amount, 2, '.', '');
    }

    private function normalizeAmount(string $amount): ?string
    {
        if (!preg_match('/^\d+(\.\d+)?$/D', $amount)) {
            return null;
        }

        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }

    private function send(string $path, array $payload, int $timeout = self::TIMEOUT): array
    {
        $body = json_encode($payload);
        $nonce = Str::random(32);
        $timestamp = now()->getTimestampMs();

        return Http::withHeaders([
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Certificate-SN' => (string) config('binance.api_key'),
            'BinancePay-Signature' => strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$body\n", (string) config('binance.secret_key'))),
        ])->timeout($timeout)->withBody($body, 'application/json')->post(self::API_URL . $path)->throw()->json() ?? [];
    }
}
