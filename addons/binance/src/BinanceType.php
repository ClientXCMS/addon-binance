<?php

namespace App\Addons\Binance;

use App\Abstracts\AbstractGatewayType;
use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Helpers\EnvEditor;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BinanceType extends AbstractGatewayType implements GatewayTypeInterface
{
    const UUID = 'binance';
    protected string $name = 'Binance';
    protected string $uuid = self::UUID;
    protected string $icon = 'bi bi-wallet2';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $transactionId = "ctx-" . Str::uuid();

        $client = new Client();
        $apiKey = env('BINANCE_API_KEY');
        $secretKey = env('BINANCE_SECRET_KEY');
        $nonce = Str::random(32);
        $timestamp = round(microtime(true) * 1000);

        $payload = [
            'env' => [
                'terminalType' => 'WEB'
            ],
            'merchantTradeNo' => $transactionId,
            'orderAmount' => (float) $invoice->total,
            'currency' => $invoice->currency,
            'goods' => [
                'goodsType' => '01',
                'goodsCategory' => 'D000',
                'referenceGoodsId' => (string) $invoice->id,
                'goodsName' => 'Invoice #' . $invoice->id,
                'goodsDetail' => 'Payment for invoice #' . $invoice->id
            ],
            'returnUrl' => $dto->returnUri,
            'cancelUrl' => $dto->cancelUri
        ];

        $jsonPayload = json_encode($payload);
        $signature = strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$jsonPayload\n", $secretKey));

        $headers = [
            'Content-Type' => 'application/json',
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Certificate-SN' => $apiKey,
            'BinancePay-Signature' => $signature
        ];

        try {
            $response = $client->post('https://bpay.binanceapi.com/binancepay/openapi/v2/order', [
                'headers' => $headers,
                'body' => $jsonPayload
            ]);

            $body = json_decode($response->getBody(), true);

            if (($body['status'] ?? 'FAIL') === 'SUCCESS') {
                session(['binance_txn_' . $invoice->id => $transactionId]);
                return redirect($body['data']['checkoutUrl']);
            }
        } catch (\Exception $e) {
            \Log::error('Binance Pay Create Error: ' . $e->getMessage());
        }

        return redirect($dto->cancelUri);
    }

    public function image(): string
    {
        return "https://upload.wikimedia.org/wikipedia/commons/thumb/e/e8/Binance_Logo.svg/960px-Binance_Logo.svg.png";
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $transactionId = session('binance_txn_' . $invoice->id);

        if (!$transactionId) {
            return redirect()->route('front.invoices.show', $invoice->id)->with('error', 'Transaction ID missing.');
        }

        $client = new Client();
        $apiKey = env('BINANCE_API_KEY');
        $secretKey = env('BINANCE_SECRET_KEY');
        $nonce = Str::random(32);
        $timestamp = round(microtime(true) * 1000);

        // Query Order
        $payload = [
            'merchantTradeNo' => $transactionId
        ];

        $jsonPayload = json_encode($payload);
        $signature = strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$jsonPayload\n", $secretKey));

        $headers = [
            'Content-Type' => 'application/json',
            'BinancePay-Timestamp' => $timestamp,
            'BinancePay-Nonce' => $nonce,
            'BinancePay-Certificate-SN' => $apiKey,
            'BinancePay-Signature' => $signature
        ];

        try {
            $response = $client->post('https://bpay.binanceapi.com/binancepay/openapi/v2/order/query', [
                'headers' => $headers,
                'body' => $jsonPayload
            ]);

            $body = json_decode($response->getBody(), true);

            if (($body['status'] ?? 'FAIL') === 'SUCCESS' && ($body['data']['status'] ?? '') === 'PAID') {
                $invoice->complete();
                return redirect()->route('front.invoices.show', $invoice->id)->with('success', 'Payment successful.');
            }
        } catch (\Exception $e) {
            \Log::error('Binance Pay Query Error: ' . $e->getMessage());
        }

        return redirect()->route('front.invoices.show', $invoice->id)->with('error', 'Payment verification failed.');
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
}
