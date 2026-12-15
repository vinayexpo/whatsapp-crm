<?php

namespace App\Jobs;

use App\Models\CommerceStore;
use App\Services\Commerce\ExternalStoreCatalog;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RegisterStoreWebhooks implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ExternalStoreCatalog $api): void
    {
        $store = CommerceStore::find($this->storeId);
        if (! $store?->enabled || ! $store->credentials) {
            return;
        }
        $config = $store->credentials;
        $url = url('/api/webhooks/commerce/'.$store->uuid.'/'.$store->provider);
        try {
            if ($store->provider === 'shopify') {
                $request = $api->request($config['shop_domain'])->timeout(5)->withHeaders(['X-Shopify-Access-Token' => $config['access_token']]);
                $endpoint = 'https://'.$config['shop_domain'].'/admin/api/2026-10/graphql.json';
                $r = $request->post($endpoint, ['query' => '{ webhookSubscriptions(first: 250) { nodes { topic uri } } }'])->throw()->json();
                if (! isset($r['data']['webhookSubscriptions']['nodes'])) {
                    throw new \RuntimeException;
                }
                $topics = collect($r['data']['webhookSubscriptions']['nodes'])->where('uri', $url)->pluck('topic')->all();
                foreach (['PRODUCTS_CREATE', 'PRODUCTS_UPDATE', 'PRODUCTS_DELETE', 'INVENTORY_LEVELS_UPDATE', 'ORDERS_CREATE', 'ORDERS_PAID', 'ORDERS_UPDATED', 'ORDERS_CANCELLED', 'CHECKOUTS_CREATE', 'CHECKOUTS_UPDATE'] as $topic) {
                    if (in_array($topic, $topics)) {
                        continue;
                    }
                    $r = $request->post($endpoint, ['query' => 'mutation($topic: WebhookSubscriptionTopic!, $input: WebhookSubscriptionInput!) { webhookSubscriptionCreate(topic: $topic, webhookSubscription: $input) { webhookSubscription { id } userErrors { message } } }', 'variables' => ['topic' => $topic, 'input' => ['uri' => $url, 'format' => 'JSON']]])->throw()->json();
                    if (! empty($r['errors']) || ! empty($r['data']['webhookSubscriptionCreate']['userErrors']) || empty($r['data']['webhookSubscriptionCreate']['webhookSubscription']['id'])) {
                        throw new \RuntimeException;
                    }
                }
            } else {
                $request = $api->request($store->domain)->timeout(5)->withBasicAuth($config['consumer_key'], $config['consumer_secret']);
                $endpoint = 'https://'.$store->domain.'/wp-json/wc/v3/webhooks';
                $existing = $request->get($endpoint, ['per_page' => 100])->throw()->json();
                foreach (['product.created', 'product.updated', 'product.deleted', 'order.created', 'order.updated'] as $topic) {
                    $hook = collect($existing)->first(fn ($h) => ($h['topic'] ?? '') === $topic && ($h['delivery_url'] ?? '') === $url);
                    $data = ['name' => 'Creative Connects '.$topic, 'topic' => $topic, 'delivery_url' => $url, 'secret' => $store->webhook_secret, 'status' => 'active'];
                    $r = $hook ? $request->put($endpoint.'/'.$hook['id'], $data) : $request->post($endpoint, $data);
                    $r->throw();
                }
            }
            $store->update(['webhook_error' => null, 'webhooks_installed_at' => now()]);
        } catch (\Throwable $e) {
            $store->update(['webhook_error' => 'Webhook installation incomplete. Check product, inventory, order and checkout permissions; retry to finish missing subscriptions.']);
        }
    }
}
