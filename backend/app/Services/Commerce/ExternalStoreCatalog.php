<?php

namespace App\Services\Commerce;

use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class ExternalStoreCatalog
{
    /** Resolve and pin the public address; credentials must never follow redirects or reach private networks. */
    public function request(string $host): PendingRequest
    {
        if (! preg_match('/^[a-z0-9]+(?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i', $host)) {
            throw ValidationException::withMessages(['domain' => 'Use a public store domain.']);
        }
        $ips = gethostbynamel($host) ?: [];
        if (! $ips || collect($ips)->contains(fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            throw ValidationException::withMessages(['domain' => 'Store domain must resolve only to public addresses.']);
        }

        return Http::connectTimeout(5)->timeout(20)->withoutRedirecting()->withOptions(['curl' => [CURLOPT_RESOLVE => [$host.':443:'.$ips[0]]]]);
    }

    public function page(CommerceStore $store): bool
    {
        $config = $store->credentials ?? [];
        $cursor = $store->sync_cursor ?: ['started_at' => now()->toDateTimeString()];
        $cursor['started_at'] ??= now()->toDateTimeString();
        if ($store->provider === 'shopify') {
            $host = $config['shop_domain'] ?? '';
            abort_unless(preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $host), 422, 'Enter the permanent Shopify domain.');
            $response = $this->request($host)->withHeaders(['X-Shopify-Access-Token' => $config['access_token'] ?? ''])->post('https://'.$host.'/admin/api/2026-10/graphql.json', [
                'query' => 'query($after: String) { shop { currencyCode } productVariants(first: 50, after: $after) { pageInfo { hasNextPage endCursor } nodes { id title sku price compareAtPrice inventoryQuantity inventoryPolicy inventoryItem { tracked } image { url } product { id title handle status descriptionHtml vendor onlineStoreUrl featuredImage { url } updatedAt } } } }',
                'variables' => ['after' => $cursor['after'] ?? null],
            ])->throw()->json();
            if (! empty($response['errors']) || ! isset($response['data']['productVariants']['nodes'])) {
                throw ValidationException::withMessages(['store' => 'Shopify rejected the catalog request. Check read_products and read_inventory access.']);
            }
            $currency = $response['data']['shop']['currencyCode'];
            foreach ($response['data']['productVariants']['nodes'] as $variant) {
                $p = $variant['product'];
                // Unpublished source products must not leak into a public Meta catalog.
                // Previously imported items are withdrawn by the completed-run reconciliation below.
                if ($p['status'] !== 'ACTIVE') {
                    continue;
                }
                $id = basename($variant['id']);
                $this->product($store, $id, [
                    'name' => $p['title'].($variant['title'] === 'Default Title' ? '' : ' — '.$variant['title']),
                    'description' => strip_tags($p['descriptionHtml']), 'brand' => $p['vendor'],
                    'base_price' => CommerceMoney::minor($variant['price'], $currency),
                    'images' => array_values(array_filter([$variant['image']['url'] ?? $p['featuredImage']['url'] ?? null])),
                    'product_url' => $p['onlineStoreUrl'] ?: 'https://'.$store->domain.'/products/'.$p['handle'],
                    'availability' => ! $variant['inventoryItem']['tracked'] || $variant['inventoryPolicy'] === 'CONTINUE' || $variant['inventoryQuantity'] > 0 ? 'in stock' : 'out of stock',
                    'is_active' => $p['status'] === 'ACTIVE',
                ], $currency, $p['updatedAt'], $cursor['started_at']);
            }
            $next = $response['data']['productVariants']['pageInfo'];
            $cursor['after'] = $next['endCursor'];
            $more = $next['hasNextPage'];
        } elseif ($store->provider === 'woocommerce') {
            $host = $store->domain;
            $request = $this->request($host)->withBasicAuth($config['consumer_key'] ?? '', $config['consumer_secret'] ?? '');
            $parents = $cursor['parents'] ?? [];
            if ($parents) {
                $parent = $parents[0];
                $response = $request->get('https://'.$host.'/wp-json/wc/v3/products/'.$parent['id'].'/variations', ['per_page' => 50, 'page' => $cursor['variant_page'] ?? 1])->throw();
                $items = $response->json();
                foreach ($items as $v) {
                    if (($v['status'] ?? '') !== 'publish') {
                        continue;
                    }
                    $title = implode(' / ', array_column($v['attributes'] ?? [], 'option'));
                    $this->wooProduct($store, $v + ['name' => $parent['name'].' — '.$title, 'images' => isset($v['image']) ? [$v['image']] : $parent['images'], 'permalink' => $parent['permalink']], $config['currency'] ?? 'INR', $cursor['started_at']);
                }
                if ((int) ($response->header('X-WP-TotalPages') ?: 1) > ($cursor['variant_page'] ?? 1)) {
                    $cursor['variant_page'] = ($cursor['variant_page'] ?? 1) + 1;
                } else {
                    array_shift($parents);
                    $cursor['parents'] = $parents;
                    $cursor['variant_page'] = 1;
                }
                $more = true;
            } else {
                $response = $request->get('https://'.$host.'/wp-json/wc/v3/products', ['per_page' => 25, 'page' => $cursor['page'] ?? 1, 'status' => 'publish'])->throw();
                foreach ($response->json() as $p) {
                    if ($p['type'] === 'variable') {
                        $parents[] = array_intersect_key($p, array_flip(['id', 'name', 'images', 'permalink']));
                    } else {
                        $this->wooProduct($store, $p, $config['currency'] ?? 'INR', $cursor['started_at']);
                    }
                }
                $page = $cursor['page'] ?? 1;
                $cursor['parents'] = $parents;
                $cursor['page'] = $page + 1;
                $cursor['last_page'] = (int) ($response->header('X-WP-TotalPages') ?: 1);
                $more = $page < $cursor['last_page'] || count($parents) > 0;
            }
            // Once variation pages finish, no extra out-of-range products request is needed.
            if (! ($cursor['parents'] ?? []) && ($cursor['page'] ?? 1) > ($cursor['last_page'] ?? PHP_INT_MAX)) {
                $more = false;
            }
        } else {
            throw ValidationException::withMessages(['store' => 'Custom stores use signed product events instead of an API pull.']);
        }
        if (! $more) {
            DB::table('commerce_store_products')->where('commerce_store_id', $store->id)->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', $cursor['started_at']))
                ->orderBy('id')->chunkById(100, function ($rows) use ($store) {
                    Product::where('company_id', $store->company_id)->whereIn('id', $rows->pluck('product_id'))->update(['is_active' => false, 'availability' => 'out_of_stock', 'meta_sync_state' => 'pending']);
                });
        }
        $store->update(['sync_cursor' => $more ? $cursor : null, 'catalog_error' => null] + ($more ? [] : ['catalog_synced_at' => now()]));

        return $more;
    }

    private function wooProduct(CommerceStore $store, array $p, string $currency, string $started): void
    {
        $this->product($store, (string) $p['id'], [
            'name' => $p['name'] ?? '', 'description' => strip_tags($p['description'] ?? ''),
            'base_price' => CommerceMoney::minor($p['price'] === '' ? '0' : $p['price'], $currency),
            'images' => array_column($p['images'] ?? [], 'src'), 'product_url' => $p['permalink'] ?? '',
            'availability' => ($p['stock_status'] ?? '') === 'outofstock' ? 'out of stock' : 'in stock',
            'is_active' => ($p['status'] ?? '') === 'publish',
        ], $currency, ! empty($p['date_modified_gmt']) ? $p['date_modified_gmt'].'Z' : now()->toIso8601String(), $started);
    }

    public function product(CommerceStore $store, string $externalId, array $data, string $currency, string $updated, ?string $seen = null): void
    {
        $settings = CommerceSetting::where('company_id', $store->company_id)->first();
        if (! $settings || strtoupper($currency) !== $settings->currency) {
            throw ValidationException::withMessages(['currency' => 'Store currency must match Commerce setup before importing products.']);
        }
        DB::transaction(function () use ($store, $externalId, $data, $updated, $seen) {
            $mapping = DB::table('commerce_store_products')->where('commerce_store_id', $store->id)->where('external_id', $externalId)->lockForUpdate()->first();
            $at = Carbon::parse($updated)->utc();
            if ($mapping && Carbon::parse($mapping->source_updated_at)->gt($at)) {
                DB::table('commerce_store_products')->where('id', $mapping->id)->update(['seen_at' => $seen ?? now()]);

                return;
            }
            $product = $mapping ? Product::withTrashed()->where('company_id', $store->company_id)->findOrFail($mapping->product_id) : new Product;
            $product->company_id = $store->company_id;
            if ($product->trashed()) {
                $product->restore();
            }
            $key = 'store-'.$store->id.'-'.$externalId;
            $data['availability'] = str_replace(' ', '_', $data['availability']);
            $data['sale_price'] = null;
            $data['description'] = $data['description'] ?: $data['name'];
            $product->fill($data + ['sku' => $key, 'meta_retailer_id' => $key, 'condition' => 'new', 'meta_sync_state' => 'pending']);
            $product->save();
            DB::table('commerce_store_products')->updateOrInsert(['commerce_store_id' => $store->id, 'external_id' => $externalId], [
                'product_id' => $product->id, 'source_updated_at' => $at, 'seen_at' => $seen ?? now(), 'created_at' => $mapping?->created_at ?? now(), 'updated_at' => now(),
            ]);
        });
    }
}
