<?php

namespace App\Addons\Binance;

use App\Abstracts\AbstractGatewayType;
use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Helpers\EnvEditor;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BinanceType extends AbstractGatewayType implements GatewayTypeInterface
{
    const UUID = 'binance';
    private const API_URL = 'https://bpay.binanceapi.com/binancepay/openapi/v2';
    private const REFERENCE_LENGTH = 32;
    // Order currencies listed by Create Order v2, which refuses fiat ones.
    private const CURRENCIES = ['BUSD', 'USDT', 'MBOX'];
    protected string $name = 'Binance';
    protected string $uuid = self::UUID;
    protected string $icon = 'bi bi-wallet2';

    public static function acceptsCurrency(?string $currency): bool
    {
        return in_array(strtoupper((string) $currency), self::CURRENCIES, true);
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        if (!self::acceptsCurrency($invoice->currency)) {
            return $this->backToInvoice($invoice, __('binance::lang.currency_not_supported', ['currency' => $invoice->currency]));
        }

        $prefix = $this->referencePrefix($invoice);
        $reference = $prefix . Str::random(self::REFERENCE_LENGTH - strlen($prefix));

        try {
            $body = $this->send('/order', [
                'env' => [
                    'terminalType' => 'WEB'
                ],
                'merchantTradeNo' => $reference,
                'orderAmount' => (float) $this->expectedAmount($invoice),
                'currency' => strtoupper($invoice->currency),
                'goods' => [
                    'goodsType' => '01',
                    'goodsCategory' => 'D000',
                    'referenceGoodsId' => (string) $invoice->id,
                    'goodsName' => 'Invoice #' . $invoice->id,
                    'goodsDetail' => 'Payment for invoice #' . $invoice->id
                ],
                'returnUrl' => $dto->returnUri,
                'cancelUrl' => $dto->cancelUri
            ]);

            $checkoutUrl = $body['data']['checkoutUrl'] ?? null;

            if (($body['status'] ?? 'FAIL') === 'SUCCESS' && $checkoutUrl) {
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

        if (!$this->hasMatchingPaidOrder($invoice)) {
            \Log::warning('Binance Pay order does not settle the invoice', ['invoice_id' => $invoice->id]);

            return $this->backToInvoice($invoice, __('store.checkout.wrong_payment'));
        }

        $invoice->complete();

        return redirect()->route('front.invoices.show', $invoice)->with('success', __('store.checkout.success'));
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

    private function hasMatchingPaidOrder(Invoice $invoice): bool
    {
        $reference = (string) $invoice->external_id;
        if (!str_starts_with($reference, $this->referencePrefix($invoice))) {
            return false;
        }

        try {
            $body = $this->send('/order/query', ['merchantTradeNo' => $reference]);
        } catch (\Exception $e) {
            \Log::error('Binance Pay Query Error: ' . $e->getMessage());

            return false;
        }
        $order = $body['data'] ?? [];

        return ($body['status'] ?? '') === 'SUCCESS'
            && ($order['status'] ?? '') === 'PAID'
            && ($order['merchantTradeNo'] ?? '') === $reference
            && strcasecmp((string) ($order['currency'] ?? ''), (string) $invoice->currency) === 0
            && $this->normalizeAmount((string) ($order['orderAmount'] ?? '')) === $this->normalizeAmount($this->expectedAmount($invoice));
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

    private function send(string $path, array $payload): array
    {
        $body = json_encode($payload);
        $nonce = Str::random(32);
        $timestamp = now()->getTimestampMs();

        return Http::withHeaders([
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Certificate-SN' => (string) config('binance.api_key'),
            'BinancePay-Signature' => strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$body\n", (string) config('binance.secret_key'))),
        ])->timeout(15)->withBody($body, 'application/json')->post(self::API_URL . $path)->throw()->json() ?? [];
    }
}
