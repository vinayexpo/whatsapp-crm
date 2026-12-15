<?php

use App\Models\Campaign;
use App\Models\CommerceStore;
use App\Models\Company;
use App\Models\MarketingLink;
use App\Models\User;
use App\Services\Commerce\MarketingAttribution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->company = Company::factory()->create();
    $this->store = CommerceStore::create(['company_id' => $this->company->id, 'name' => 'Store', 'provider' => 'custom', 'domain' => 'shop.example.com', 'webhook_secret' => 'store-secret']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id]);
    $this->admin->assignRole('admin');
    $this->campaign = Campaign::factory()->create(['company_id' => $this->company->id]);
});

function attributionEvent($test, array $changes = [], ?CommerceStore $store = null)
{
    $store ??= $test->store;
    $data = array_replace(['event_id' => 'paid-1', 'type' => 'order.paid', 'cart_id' => 'cart-1', 'order_id' => 'order-1', 'occurred_at' => now()->toIso8601String(), 'total' => 20000, 'currency' => 'INR'], $changes);
    $raw = json_encode($data);
    $stamp = (string) time();

    return $test->call('POST', '/api/webhooks/commerce/'.$store->uuid, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMMERCE_TIMESTAMP' => $stamp, 'HTTP_X_COMMERCE_SIGNATURE' => hash_hmac('sha256', $stamp.'.'.$raw, $store->webhook_secret)], $raw);
}

it('creates safe tracked links, ignores preview requests and appends opaque attribution without losing fragments', function () {
    $link = app(MarketingAttribution::class)->link($this->company->id, 'https://shop.example.com/products?a=1#size', $this->campaign->id);
    $this->withHeaders(['User-Agent' => 'facebookexternalhit/1.1'])->get('/api/r/'.$link->token)->assertRedirect();
    expect(DB::table('marketing_clicks')->count())->toBe(0);
    $r = $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get('/api/r/'.$link->token)->assertRedirect();
    parse_str(parse_url($r->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['utm_source'])->toBe('whatsapp')->and($query['utm_campaign'])->toBe($this->campaign->uuid)->and($query['cc_click'])->toBe(DB::table('marketing_clicks')->value('token'));
    expect(parse_url($r->headers->get('Location'), PHP_URL_FRAGMENT))->toBe('size');
    $this->actingAs($this->admin)->postJson('/api/v1/commerce/tracked-links', ['campaign_uuid' => $this->campaign->uuid, 'destination' => 'https://evil.example/path'])->assertUnprocessable();
    $link->update(['expires_at' => now()->subSecond()]);
    $this->get('/api/r/'.$link->token)->assertNotFound();
});

it('attributes paid orders once, applies refunds and calculates period ROI only with entered costs', function () {
    $link = app(MarketingAttribution::class)->link($this->company->id, 'https://shop.example.com/checkout', $this->campaign->id);
    $this->get('/api/r/'.$link->token);
    $click = DB::table('marketing_clicks')->value('token');
    attributionEvent($this, ['click_id' => $click])->assertOk();
    attributionEvent($this, ['click_id' => $click])->assertOk();
    expect(DB::table('commerce_attributions')->count())->toBe(1);
    $this->actingAs($this->admin)->getJson('/api/v1/commerce/attribution')->assertOk()->assertJsonPath('data.campaigns.0.currencies.0.revenue', 20000)->assertJsonPath('data.campaigns.0.currencies.0.roi', null);
    $this->putJson('/api/v1/commerce/campaigns/'.$this->campaign->uuid.'/cost', ['currency' => 'INR', 'amount' => 5000, 'spent_on' => today()->toDateString()])->assertOk();
    $this->travel(1)->minutes();
    attributionEvent($this, ['event_id' => 'refund', 'click_id' => $click, 'refunded_total' => 5000])->assertOk();
    $this->getJson('/api/v1/commerce/attribution')->assertJsonPath('data.campaigns.0.currencies.0.revenue', 15000)->assertJsonPath('data.campaigns.0.currencies.0.roi', 200);
    expect(DB::table('commerce_attributions')->count())->toBe(1);
});

it('rejects cross-company management and never attributes an order to another company or store domain', function () {
    $foreign = Company::factory()->create();
    $campaign = Campaign::factory()->create(['company_id' => $foreign->id]);
    $this->actingAs($this->admin)->putJson('/api/v1/commerce/campaigns/'.$campaign->uuid.'/cost', ['currency' => 'INR', 'amount' => 1, 'spent_on' => today()->toDateString()])->assertNotFound();
    $this->postJson('/api/v1/commerce/tracked-links', ['campaign_uuid' => $campaign->uuid, 'destination' => 'https://shop.example.com/'])->assertNotFound();
    $link = MarketingLink::create(['company_id' => $foreign->id, 'campaign_id' => $campaign->id, 'token' => str_repeat('a', 48), 'destination' => 'https://shop.example.com/', 'expires_at' => now()->addDays(5)]);
    $this->get('/api/r/'.$link->token);
    attributionEvent($this, ['click_id' => DB::table('marketing_clicks')->value('token')])->assertOk();
    expect(DB::table('commerce_attributions')->value('marketing_click_id'))->toBeNull();
    $this->getJson('/api/v1/commerce/attribution')->assertJsonCount(1, 'data.campaigns')->assertJsonCount(0, 'data.campaigns.0.currencies');
});

it('does not attribute expired clicks or count unpaid checkout completions as revenue', function () {
    $link = app(MarketingAttribution::class)->link($this->company->id, 'https://shop.example.com/', $this->campaign->id);
    $this->get('/api/r/'.$link->token);
    $click = DB::table('marketing_clicks')->value('token');
    DB::table('marketing_clicks')->update(['created_at' => now()->subDays(31)]);
    attributionEvent($this, ['type' => 'checkout.completed', 'click_id' => $click])->assertOk();
    expect(DB::table('commerce_attributions')->count())->toBe(0);
    attributionEvent($this, ['event_id' => 'actual-paid', 'click_id' => $click])->assertOk();
    expect(DB::table('commerce_attributions')->value('marketing_click_id'))->toBeNull();
});

it('tracks complete URL body variables only for the company enabled stores', function () {
    $v = app(MarketingAttribution::class)->trackVariables($this->campaign, ['1' => 'https://shop.example.com/a', '2' => 'A sentence', '3' => 'https://other.example/a']);
    expect($v['1'])->toStartWith(url('/api/r/'))->and($v['2'])->toBe('A sentence')->and($v['3'])->toBe('https://other.example/a');
});

it('does not retroactively attribute an order to a click made after its payment', function () {
    attributionEvent($this)->assertOk();
    $this->travel(1)->hours();
    $link = app(MarketingAttribution::class)->link($this->company->id, 'https://shop.example.com/', $this->campaign->id);
    $this->get('/api/r/'.$link->token);
    attributionEvent($this, ['event_id' => 'later-refund', 'click_id' => DB::table('marketing_clicks')->value('token'), 'refunded_total' => 100])->assertOk();
    expect(DB::table('commerce_attributions')->value('marketing_click_id'))->toBeNull();
});
