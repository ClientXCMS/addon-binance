<?php

namespace App\Addons\Binance;

use App\Services\Core\PaymentTypeService;
use App\Addons\Binance\BinanceType;
use App\Extensions\BaseAddonServiceProvider;
use Database\Seeders\BinanceSeeder;

class BinanceServiceProvider extends BaseAddonServiceProvider
{
    protected string $uuid = "binance";

    public function register()
    {
        $this->mergeConfigFrom($this->addonPath('config/binance.php'), 'binance');
        $this->app->make(PaymentTypeService::class)->add(BinanceType::UUID, BinanceType::class);
    }

    public function boot()
    {
        $this->loadMigrations();
        $this->loadViews();
        $this->loadTranslations();
        $this->addSeeder(BinanceSeeder::class);

        //$this->app['settings']->addCardItem('store', 'binance_settings', 'Binance', 'Configure API Keys', 'bi bi-gear', [Controllers\BinanceAdminController::class, 'showSettings'], 'admin.settings.manage');
    }
}
