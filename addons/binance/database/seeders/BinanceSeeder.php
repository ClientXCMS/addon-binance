<?php

namespace Database\Seeders;

use App\Models\Billing\Gateway;
use Illuminate\Database\Seeder;
use App\Addons\Binance\BinanceType;

class BinanceSeeder extends Seeder
{
    public function run()
    {
        Gateway::updateOrCreate(['uuid' => BinanceType::UUID], [
            'name' => 'Binance',
            'status' => 'unreferenced',
        ]);
    }
}
