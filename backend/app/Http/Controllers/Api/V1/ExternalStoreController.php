<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RegisterStoreWebhooks;
use App\Jobs\SyncExternalStore;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Services\Commerce\ExternalStoreCatalog;
use App\Services\Commerce\NativeStoreWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExternalStoreController extends Controller
{
    public function configure(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        $store = CommerceStore::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail();
        $data = $request->validate([
            'catalog_sync_enabled' => 'required|boolean',
            'shop_domain' => ['nullable', 'regex:/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/'],
            'access_token' => 'nullable|string|max:1000', 'shopify_secret' => 'nullable|string|max:1000',
            'consumer_key' => 'nullable|string|max:200', 'consumer_secret' => 'nullable|string|max:200',
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
        ]);
        abort_unless(in_array($store->provider, ['shopify', 'woocommerce']), 422, 'Custom stores send signed product events.');
        $keys = $store->provider === 'shopify' ? ['shop_domain', 'access_token', 'shopify_secret', 'currency'] : ['consumer_key', 'consumer_secret', 'currency'];
        $credentials = array_replace($store->credentials ?? [], array_filter(array_intersect_key($data, array_flip($keys)), fn ($v) => filled($v)));
        $required = $store->provider === 'shopify' ? ['shop_domain', 'access_token', 'shopify_secret'] : ['consumer_key', 'consumer_secret'];
        abort_if(collect($required)->contains(fn ($key) => empty($credentials[$key])), 422, 'Complete the store API credentials first.');
        $store->update(['credentials' => $credentials, 'catalog_sync_enabled' => $data['catalog_sync_enabled'], 'sync_cursor' => null, 'catalog_error' => null]);

        return response()->json(['data' => $store])->header('Cache-Control', 'no-store');
    }

    public function sync(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        $store = CommerceStore::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail();
        abort_unless($store->enabled && $store->catalog_sync_enabled && $store->credentials, 422, 'Enable catalog import and save store credentials first.');
        SyncExternalStore::dispatch($store->id);

        return response()->json(['data' => ['queued' => true]], 202);
    }

    public function install(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        $store = CommerceStore::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail();
        abort_unless($store->enabled && $store->credentials, 422, 'Save the store API credentials first.');
        RegisterStoreWebhooks::dispatch($store->id);

        return response()->json(['data' => ['queued' => true]], 202);
    }

    public function webhook(Request $request, string $uuid, string $provider, NativeStoreWebhook $handler)
    {
        abort_if(strlen($request->getContent()) > 2097152, 413);
        $store = CommerceStore::where('uuid', $uuid)->where('enabled', true)->where('provider', $provider)->firstOrFail();
        $handler->handle($store, $request);

        return response()->json(['accepted' => true]);
    }

    public function product(Request $request, string $uuid, ExternalStoreCatalog $catalog)
    {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $store = CommerceStore::where('uuid', $uuid)->where('enabled', true)->firstOrFail();
        $stamp = (string) $request->header('X-Commerce-Timestamp');
        abort_unless(ctype_digit($stamp) && abs(time() - (int) $stamp) <= 300 && hash_equals(hash_hmac('sha256', $stamp.'.'.$request->getContent(), $store->webhook_secret), (string) $request->header('X-Commerce-Signature')), 401);
        $data = $request->validate([
            'external_id' => 'required|string|max:100', 'occurred_at' => 'required|date|before_or_equal:now',
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'], 'name' => 'required|string|max:255',
            'description' => 'required|string|max:10000', 'base_price' => 'required|integer|min:0|max:4294967295',
            'images' => 'required|array|max:10', 'images.*' => 'required|url:https|max:2000',
            'product_url' => 'required|url:https|max:2000', 'is_active' => 'required|boolean',
            'availability' => 'required|in:in stock,out of stock,preorder', 'brand' => 'nullable|string|max:255',
        ]);
        abort_unless(strtolower(parse_url($data['product_url'], PHP_URL_HOST) ?? '') === $store->domain, 422, 'Product URL must use the registered store domain.');
        DB::transaction(function () use ($store, $data, $catalog) {
            CommerceStore::whereKey($store->id)->lockForUpdate()->firstOrFail();
            $catalog->product($store, $data['external_id'], array_diff_key($data, array_flip(['external_id', 'occurred_at', 'currency'])), $data['currency'], $data['occurred_at']);
        });

        return response()->json(['accepted' => true]);
    }
}
