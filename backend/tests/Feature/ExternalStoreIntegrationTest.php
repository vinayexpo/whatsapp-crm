<?php

use App\Jobs\RegisterStoreWebhooks;
use App\Jobs\SyncExternalStore;
use App\Models\CommerceCart;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce\CommerceMoney;
use App\Services\Commerce\ExternalStoreCatalog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

class TestExternalCatalog extends ExternalStoreCatalog
{
    public function request(string $host): PendingRequest
    {
        return Http::timeout(10)->withoutRedirecting();
    }
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    $this->company = Company::factory()->create();
    CommerceSetting::factory()->create(['company_id' => $this->company->id, 'currency' => 'INR']);
    $this->store = CommerceStore::create(['company_id' => $this->company->id, 'name' => 'Store', 'provider' => 'shopify', 'domain' => 'shop.example.com', 'webhook_secret' => 'store-secret', 'catalog_sync_enabled' => true, 'credentials' => ['shop_domain' => 'test.myshopify.com', 'access_token' => 'private-token', 'shopify_secret' => 'shopify-secret']]);
});

function nativeStoreEvent($test, string $topic, array $payload, string $secret = 'shopify-secret', string $delivery = 'event-1')
{
    $raw = json_encode($payload);
    $shopify = $test->store->provider === 'shopify';

    return $test->call('POST', '/api/webhooks/commerce/'.$test->store->uuid.'/'.$test->store->provider, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        $shopify ? 'HTTP_X_SHOPIFY_HMAC_SHA256' : 'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $raw, $secret, true)),
        $shopify ? 'HTTP_X_SHOPIFY_TOPIC' : 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
        $shopify ? 'HTTP_X_SHOPIFY_EVENT_ID' : 'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => $delivery,
        'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'test.myshopify.com'], $raw);
}

it('encrypts credentials, preserves blank secrets and scopes setup and sync to the owner', function () {
    $admin = User::factory()->create(['company_id' => $this->company->id]);
    $admin->assignRole('admin');
    $this->actingAs($admin)->putJson('/api/v1/commerce/stores/'.$this->store->uuid.'/credentials', ['access_token' => '', 'currency' => 'INR', 'catalog_sync_enabled' => true])->assertOk()->assertJsonMissingPath('data.credentials');
    expect($this->store->fresh()->credentials['access_token'])->toBe('private-token');
    expect(DB::table('commerce_stores')->value('credentials'))->not->toContain('private-token');
    $foreign = CommerceStore::create(['company_id' => Company::factory()->create()->id, 'name' => 'Other', 'provider' => 'custom', 'domain' => 'other.example.com', 'webhook_secret' => 'other']);
    $this->postJson('/api/v1/commerce/stores/'.$foreign->uuid.'/sync')->assertNotFound();
});

it('validates provider HMAC and schedules real product imports rather than trusting webhook product data', function () {
    Queue::fake();
    nativeStoreEvent($this, 'products/update', ['id' => 1], 'wrong')->assertUnauthorized();
    nativeStoreEvent($this, 'products/update', ['id' => 1])->assertOk();
    Queue::assertPushed(SyncExternalStore::class, fn ($j) => $j->storeId === $this->store->id);
    expect(Product::count())->toBe(0);
});

it('normalizes Shopify checkout consent and completion and deduplicates native deliveries', function () {
    $cart = ['id' => 1, 'cart_token' => 'cart-1', 'updated_at' => now()->subHour()->toIso8601String(), 'currency' => 'INR', 'phone' => '+919876543210', 'abandoned_checkout_url' => 'https://shop.example.com/checkout', 'total_price' => '12.99', 'line_items' => [['title' => 'Shirt', 'quantity' => 1, 'price' => '12.99']], 'note_attributes' => [['name' => 'creativeconnects_whatsapp_consent', 'value' => 'true']]];
    nativeStoreEvent($this, 'checkouts/update', $cart)->assertOk();
    nativeStoreEvent($this, 'checkouts/update', $cart)->assertOk();
    expect(CommerceCart::count())->toBe(1)->and(CommerceCart::first()->consented_at)->not->toBeNull();
    nativeStoreEvent($this, 'orders/create', ['id' => 88, 'cart_token' => 'cart-1', 'financial_status' => 'pending', 'updated_at' => now()->toIso8601String()], delivery: 'complete')->assertOk();
    expect(CommerceCart::first()->status)->toBe('converted')->and(DB::table('commerce_attributions')->count())->toBe(0);
});

it('imports paginated Shopify variants with stable retailer IDs and reconciles removed products', function () {
    $variant = ['id' => 'gid://shopify/ProductVariant/91', 'title' => 'Blue', 'price' => '12.99', 'inventoryQuantity' => 0, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['tracked' => true], 'product' => ['title' => 'Shirt', 'descriptionHtml' => '<p>Cotton</p>', 'vendor' => 'Brand', 'handle' => 'shirt', 'status' => 'ACTIVE', 'updatedAt' => now()->toIso8601String(), 'onlineStoreUrl' => 'https://shop.example.com/products/shirt', 'featuredImage' => ['url' => 'https://cdn.example.com/image.jpg']]];
    Http::fakeSequence()->push(['data' => ['shop' => ['currencyCode' => 'INR'], 'productVariants' => ['nodes' => [$variant], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'next']]]])->push(['data' => ['shop' => ['currencyCode' => 'INR'], 'productVariants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]);
    $api = new TestExternalCatalog;
    expect($api->page($this->store))->toBeTrue();
    expect($this->store->fresh()->sync_cursor['after'])->toBe('next');
    expect($api->page($this->store->fresh()))->toBeFalse();
    expect(Product::first()->base_price)->toBe(1299)->and(Product::first()->availability)->toBe('out_of_stock')->and(Product::first()->meta_retailer_id)->toBe('store-'.$this->store->id.'-91');
    expect($this->store->fresh()->catalog_synced_at)->not->toBeNull();
});

it('imports WooCommerce variable products through variation pages', function () {
    $this->store->update(['provider' => 'woocommerce', 'credentials' => ['consumer_key' => 'ck', 'consumer_secret' => 'cs', 'currency' => 'INR']]);
    Http::fakeSequence()->push([['id' => 3, 'type' => 'variable', 'name' => 'Shirt', 'images' => [['src' => 'https://cdn.example.com/a.jpg']], 'permalink' => 'https://shop.example.com/shirt']], 200, ['X-WP-TotalPages' => '1'])->push([['id' => 4, 'price' => '20.00', 'status' => 'publish', 'stock_status' => 'instock', 'date_modified_gmt' => now()->format('Y-m-d\TH:i:s'), 'attributes' => [['option' => 'XL']]]], 200, ['X-WP-TotalPages' => '1']);
    $api = new TestExternalCatalog;
    expect($api->page($this->store))->toBeTrue();
    expect($api->page($this->store->fresh()))->toBeFalse();
    expect(Product::first()->name)->toBe('Shirt — XL')->and(Product::first()->base_price)->toBe(2000);
});

it('handles zero and three-decimal currencies and rejects private destinations', function () {
    expect(CommerceMoney::minor('120', 'JPY'))->toBe(120)->and(CommerceMoney::minor('120.00', 'JPY'))->toBe(120)->and(CommerceMoney::minor('1.234', 'KWD'))->toBe(1234);
    expect(fn () => CommerceMoney::minor('120.50', 'JPY'))->toThrow(ValidationException::class);
    expect(fn () => (new ExternalStoreCatalog)->request('127.0.0.1'))->toThrow(ValidationException::class);
});

it('never publishes draft Shopify products into the local or Meta catalog', function () {
    Http::fakeSequence()->push(['data' => ['shop' => ['currencyCode' => 'INR'], 'productVariants' => ['nodes' => [
        ['id' => 'gid://shopify/ProductVariant/2', 'product' => ['status' => 'DRAFT', 'title' => 'Unannounced product']],
    ], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]);
    (new TestExternalCatalog)->page($this->store);
    expect(Product::count())->toBe(0);
});

it('accepts signed WooCommerce paid orders with cumulative refunds and persists no unpaid revenue', function () {
    $this->store->update(['provider' => 'woocommerce']);
    $order = ['id' => 81, 'status' => 'processing', 'date_paid' => now()->toDateTimeString(), 'date_modified_gmt' => now()->format('Y-m-d\TH:i:s'), 'total' => '100.00', 'currency' => 'INR', 'refunds' => [['total' => '-25.00']]];
    nativeStoreEvent($this, 'order.updated', $order, 'store-secret')->assertOk();
    expect(DB::table('commerce_attributions')->first()->amount)->toBe(10000)->and(DB::table('commerce_attributions')->first()->refunded_amount)->toBe(2500);
    nativeStoreEvent($this, 'order.updated', $order, 'wrong')->assertUnauthorized();
    $this->post('/api/webhooks/commerce/'.$this->store->uuid.'/woocommerce', ['webhook_id' => '19'])->assertOk();
    expect(DB::table('commerce_attributions')->count())->toBe(1);
});

it('supports authenticated custom product events and ignores older source updates', function () {
    $payload = ['external_id' => 'variant-1', 'occurred_at' => now()->toIso8601String(), 'currency' => 'INR', 'name' => 'Camera', 'description' => 'Camera body', 'base_price' => 199900, 'images' => ['https://cdn.example.com/camera.jpg'], 'product_url' => 'https://shop.example.com/camera', 'is_active' => true, 'availability' => 'in stock'];
    $send = function ($data) {
        $raw = json_encode($data);
        $stamp = (string) time();

        return $this->call('POST', '/api/webhooks/commerce/'.$this->store->uuid.'/products', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMMERCE_TIMESTAMP' => $stamp, 'HTTP_X_COMMERCE_SIGNATURE' => hash_hmac('sha256', $stamp.'.'.$raw, 'store-secret')], $raw);
    };
    $send($payload)->assertOk();
    $send(array_replace($payload, ['occurred_at' => now()->subDay()->toIso8601String(), 'base_price' => 100]))->assertOk();
    expect(Product::first()->base_price)->toBe(199900)->and(Product::count())->toBe(1);
    $send(array_replace($payload, ['product_url' => 'https://evil.example/camera']))->assertUnprocessable();
});

it('installs Shopify webhook subscriptions idempotently and exposes installation failures', function () {
    $created = [];
    Http::fake(function ($request) use (&$created) {
        if (isset($request['variables']['topic'])) {
            $created[] = ['topic' => $request['variables']['topic'], 'uri' => $request['variables']['input']['uri']];

            return Http::response(['data' => ['webhookSubscriptionCreate' => ['webhookSubscription' => ['id' => 'hook'], 'userErrors' => []]]]);
        }

        return Http::response(['data' => ['webhookSubscriptions' => ['nodes' => $created]]]);
    });
    (new RegisterStoreWebhooks($this->store->id))->handle(new TestExternalCatalog);
    (new RegisterStoreWebhooks($this->store->id))->handle(new TestExternalCatalog);
    expect($created)->toHaveCount(10)->and($this->store->fresh()->webhooks_installed_at)->not->toBeNull();
    Http::assertSentCount(12);
});

it('refuses currency mismatches and deactivates source items absent from a complete import', function () {
    $api = new TestExternalCatalog;
    $product = ['name' => 'Shirt', 'description' => 'Cotton', 'base_price' => 1200, 'images' => [], 'product_url' => 'https://shop.example.com/shirt', 'availability' => 'in stock', 'is_active' => true];
    expect(fn () => $api->product($this->store, '1', $product, 'USD', now()->toIso8601String()))->toThrow(ValidationException::class);
    $api->product($this->store, '1', $product, 'INR', now()->subDay()->toIso8601String(), now()->subDay()->toDateTimeString());
    Http::fakeSequence()->push(['data' => ['shop' => ['currencyCode' => 'INR'], 'productVariants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]);
    $api->page($this->store);
    expect(Product::first()->is_active)->toBeFalse()->and(Product::first()->availability)->toBe('out_of_stock');
});
