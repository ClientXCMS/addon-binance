<?php

namespace App\Addons\Binance\Commands;

use App\Addons\Binance\BinanceType;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SettleOrdersCommand extends Command
{
    // With MAX_ORDERS, a run ends before the ten minutes its schedule keeps it alone.
    private const TIMEOUT = 5;

    private const MAX_ORDERS = 100;

    protected $signature = 'binance:settle';

    protected $description = 'Settle the pending invoices whose Binance Pay order was paid without the return of the customer.';

    public function handle(BinanceType $binance): int
    {
        // The return of a customer is refused with a hidden payment method too.
        $offered = Gateway::where('uuid', BinanceType::UUID)->where('status', '!=', 'hidden')->exists();
        if (! $offered || blank(config('binance.api_key')) || blank(config('binance.secret_key'))) {
            $this->info('Binance Pay is not in use.');

            return self::SUCCESS;
        }

        $read = $settled = $failed = 0;
        foreach (BinanceType::openOrders(max(1, (int) config('binance.orders_max_age')), min(self::MAX_ORDERS, max(1, (int) config('binance.orders_per_run')))) as $order) {
            // Moved to the end of the queue first: an order that cannot be read does not hold the others.
            $order->touch();
            $read++;
            try {
                $settled += (int) $binance->settle(Invoice::findOrFail($order->model_id), BinanceType::referenceOf($order), self::TIMEOUT);
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Binance Pay order not settled', ['invoice_id' => $order->model_id, 'exception' => $e::class]);
            }
        }
        $this->info("{$read} order(s) read, {$settled} invoice(s) settled, {$failed} error(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
