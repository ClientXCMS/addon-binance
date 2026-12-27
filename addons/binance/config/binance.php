<?php

return [
    'api_key' => env('BINANCE_API_KEY'),
    'secret_key' => env('BINANCE_SECRET_KEY'),
    'orders_max_age' => env('BINANCE_ORDERS_MAX_AGE', 1440),
    'orders_per_run' => env('BINANCE_ORDERS_PER_RUN', 20),
];
