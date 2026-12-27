<div class="grid md:grid-cols-2 gap-4 grid-cols-1">
    <div>
        @include('admin/shared/password', ['name' => 'api_key', 'label' => __('admin.settings.store.gateways.fields.client_id'), 'value' => config('binance.api_key')])
    </div>
    <div>
        @include('admin/shared/password', ['name' => 'secret_key', 'label' => __('admin.settings.store.gateways.fields.client_secret'), 'value' => config('binance.secret_key')])
    </div>
</div>