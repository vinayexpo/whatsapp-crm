<?php

namespace App\Services\Commerce;

use App\Http\Controllers\Api\V1\CommerceRecoveryController;
use App\Jobs\SyncExternalStore;
use App\Models\CommerceStore;
use Carbon\Carbon;
use Illuminate\Http\Request;

class NativeStoreWebhook
{
    public function handle(CommerceStore $store, Request $request): void
    {
        $shopify = $store->provider === 'shopify';
        abort_unless($shopify || $store->provider === 'woocommerce', 404);
        // WooCommerce validates delivery URLs with an unsigned, form-encoded ping.
        // This no-op response authenticates no event and changes no application state.
        if (! $shopify && ! $request->header('X-WC-Webhook-Topic') && count($request->all()) === 1 && ctype_digit((string) $request->input('webhook_id', ''))) {
            return;
        }
        $credentials = $store->credentials ?? [];
        $secret = $shopify ? ($credentials['shopify_secret'] ?? '') : $store->webhook_secret;
        $header = $shopify ? 'X-Shopify-Hmac-Sha256' : 'X-WC-Webhook-Signature';
        abort_unless($secret && hash_equals(base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true)), (string) $request->header($header)), 401);
        if ($shopify) {
            abort_unless(strtolower((string) $request->header('X-Shopify-Shop-Domain')) === ($credentials['shop_domain'] ?? ''), 401);
        }
        $topic = (string) $request->header($shopify ? 'X-Shopify-Topic' : 'X-WC-Webhook-Topic');
        $id = (string) $request->header($shopify ? 'X-Shopify-Event-Id' : 'X-WC-Webhook-Delivery-Id', $request->header('X-Shopify-Webhook-Id', ''));
        abort_unless($id !== '' && strlen($id) <= 150, 422, 'Webhook delivery ID is required.');
        $payload = $request->json()->all();
        abort_unless(is_array($payload), 422);
        if (str_starts_with($topic, 'products/') || str_starts_with($topic, 'product.') || $topic === 'inventory_levels/update') {
            if ($store->catalog_sync_enabled) {
                SyncExternalStore::dispatch($store->id);
            }
            $store->update(['last_event_at' => now()]);

            return;
        }
        $isOrder = $shopify ? str_starts_with($topic, 'orders/') : str_starts_with($topic, 'order.');
        $isCart = $shopify && (str_starts_with($topic, 'checkouts/') || str_starts_with($topic, 'carts/'));
        if (! $isOrder && ! $isCart) {
            return;
        }
        $at = $payload['updated_at'] ?? ($payload['date_modified_gmt'] ?? $payload['created_at'] ?? null);
        abort_unless($at, 422, 'Store timestamp is required.');
        if (! $shopify) {
            $at .= str_ends_with($at, 'Z') ? '' : 'Z';
        }
        $attributes = $shopify ? ($payload['note_attributes'] ?? $payload['attributes'] ?? []) : ($payload['meta_data'] ?? []);
        $meta = [];
        foreach ($attributes as $key => $attribute) {
            if (is_array($attribute)) {
                $meta[$attribute['name'] ?? $attribute['key'] ?? ''] = $attribute['value'] ?? null;
            } elseif (is_string($key)) {
                $meta[$key] = $attribute;
            }
        }
        $cartId = $payload['cart_token'] ?? ($meta['_cc_recovery_cart_id'] ?? ($isCart ? $payload['token'] ?? null : 'order-'.($payload['id'] ?? '')));
        if (! $cartId) {
            return;
        }
        $currency = strtoupper($payload['currency'] ?? $credentials['currency'] ?? 'INR');
        $status = $shopify ? ($payload['financial_status'] ?? '') : ($payload['status'] ?? '');
        $paid = $shopify ? in_array($status, ['paid', 'partially_refunded', 'refunded']) || $topic === 'orders/paid' : ! empty($payload['date_paid']) || in_array($status, ['processing', 'completed', 'refunded']);
        $cancelled = $shopify ? $topic === 'orders/cancelled' : in_array($status, ['cancelled', 'failed']);
        $event = ['event_id' => hash('sha256', $topic.':'.$id), 'cart_id' => (string) $cartId, 'occurred_at' => Carbon::parse($at)->toIso8601String(),
            'type' => $isCart ? 'cart.updated' : ($paid ? 'order.paid' : ($cancelled ? 'cart.cancelled' : 'checkout.completed'))];
        if ($isCart) {
            $phone = preg_replace('/[\s().-]/', '', $payload['phone'] ?? $payload['billing_address']['phone'] ?? '');
            if (! $phone || empty($payload['abandoned_checkout_url']) || ! isset($payload['total_price'])) {
                return;
            }
            $event += ['phone' => $phone, 'customer_name' => $payload['billing_address']['first_name'] ?? '', 'checkout_url' => $payload['abandoned_checkout_url'],
                'total' => CommerceMoney::minor($payload['total_price'], $currency), 'currency' => $currency,
                'items' => array_map(fn ($i) => ['name' => $i['title'], 'quantity' => $i['quantity'], 'unit_price' => CommerceMoney::minor($i['price'], $currency)], $payload['line_items'] ?? [])];
            $consent = $meta['creativeconnects_whatsapp_consent'] ?? null;
            if (in_array($consent, [true, 'true', false, 'false'], true)) {
                $event['whatsapp_consent'] = $consent === true || $consent === 'true';
            }
        } elseif ($paid) {
            $refund = 0;
            foreach ($payload['refunds'] ?? [] as $r) {
                if ($shopify) {
                    foreach ($r['transactions'] ?? [] as $t) {
                        if (($t['kind'] ?? '') === 'refund' && ($t['status'] ?? '') === 'success') {
                            $refund += CommerceMoney::minor($t['amount'], $currency);
                        }
                    }
                } else {
                    $refund += CommerceMoney::minor(ltrim((string) ($r['total'] ?? '0'), '-'), $currency);
                }
            }
            $click = $meta['cc_click'] ?? $meta['_cc_click'] ?? null;
            if (! $click && ! empty($payload['landing_site'])) {
                parse_str(parse_url($payload['landing_site'], PHP_URL_QUERY) ?? '', $query);
                $click = $query['cc_click'] ?? null;
            }
            $event += ['order_id' => (string) $payload['id'], 'total' => CommerceMoney::minor($payload[$shopify ? 'total_price' : 'total'] ?? '0', $currency), 'currency' => $currency, 'refunded_total' => $refund];
            if ($click) {
                $event['click_id'] = $click;
            }
        }
        // Reuse the exact normalized contract and deduplication used by custom stores and the Woo connector.
        $raw = json_encode($event, JSON_THROW_ON_ERROR);
        $stamp = (string) time();
        $normalized = Request::create('/api/webhooks/commerce/'.$store->uuid, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMMERCE_TIMESTAMP' => $stamp, 'HTTP_X_COMMERCE_SIGNATURE' => hash_hmac('sha256', $stamp.'.'.$raw, $store->webhook_secret)], $raw);
        app(CommerceRecoveryController::class)->webhook($normalized, $store->uuid);
    }
}
