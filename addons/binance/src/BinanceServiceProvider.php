<?php

namespace App\Addons\Binance;

use App\Services\Core\PaymentTypeService;
use App\Addons\Binance\BinanceType;
use App\Addons\Binance\Commands\SettleOrdersCommand;
use App\Extensions\BaseAddonServiceProvider;
use Database\Seeders\BinanceSeeder;
use Illuminate\Console\Scheduling\Schedule;

class BinanceServiceProvider extends BaseAddonServiceProvider
{
    protected string $uuid = "binance";

    public function register()
    {
        $this->mergeConfigFrom($this->addonPath('config/binance.php'), 'binance');
        $this->app->make(PaymentTypeService::class)->add(BinanceType::UUID, BinanceType::class);
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->command('binance:settle')->everyFiveMinutes()
            ->name('binance:settle')
            ->withoutOverlapping(10)
            ->sendOutputTo(storage_path('logs/binance-settle.log'));
    }

    public function boot()
    {
        $this->loadMigrations();
        $this->loadViews();
        $this->loadTranslations();
        $this->addSeeder(BinanceSeeder::class);
        $this->commands([SettleOrdersCommand::class]);
        $this->registerSchedule();

        //$this->app['settings']->addCardItem('store', 'binance_settings', 'Binance', 'Configure API Keys', 'bi bi-gear', [Controllers\BinanceAdminController::class, 'showSettings'], 'admin.settings.manage');
    }
}
