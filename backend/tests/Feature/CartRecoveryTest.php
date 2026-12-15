<?php

use App\Models\ApiConnection;
use App\Models\CartRecoveryAttempt;
use App\Models\CommerceCart;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MarketingLink;
use App\Models\OrderSession;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\CartRecovery;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::swap(new Factory);
    $this->seed([RolesAndPermissionsSeeder::class, PipelineStagesSeeder::class]);
});

function recoveryStore(): CommerceStore
{
    return CommerceStore::create(['company_id' => Company::factory()->create()->id, 'name' => 'Test shop', 'provider' => 'custom', 'domain' => 'shop.example.com', 'webhook_secret' => 'test-only-secret']);
}
function recoveryEvent(array $extra = []): array
{
    return array_replace(['event_id' => 'event-1', 'type' => 'cart.updated', 'cart_id' => 'cart-1', 'occurred_at' => now()->subHours(2)->toIso8601String(), 'phone' => '+919876543210', 'items' => [['name' => 'Shirt', 'quantity' => 1, 'unit_price' => 10000]], 'total' => 10000, 'currency' => 'INR', 'checkout_url' => 'https://shop.example.com/checkout?cart=private', 'whatsapp_consent' => true], $extra);
}
function deliverRecoveryEvent($test, CommerceStore $store, array $event, ?int $timestamp = null, string $secret = 'test-only-secret')
{
    $raw = json_encode($event);
    $stamp = (string) ($timestamp ?? time());

    return $test->call('POST', '/api/webhooks/commerce/'.$store->uuid, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMMERCE_TIMESTAMP' => $stamp, 'HTTP_X_COMMERCE_SIGNATURE' => hash_hmac('sha256', $stamp.'.'.$raw, $secret)], $raw);
}
function recoveryEnabled(CommerceStore $store): CommerceSetting
{
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $store->company_id, 'channel' => 'whatsapp', 'phone_number_id' => '1234']);
    $template = WhatsappTemplate::factory()->create(['company_id' => $store->company_id, 'api_connection_id' => $connection->id, 'body' => 'Your cart is waiting. {{1}} Reply STOP to opt out.', 'category' => 'marketing', 'components' => []]);

    return CommerceSetting::factory()->create(['company_id' => $store->company_id, 'api_connection_id' => $connection->id, 'settings' => ['recovery' => ['enabled' => true, 'delay_minutes' => 60, 'timezone' => 'UTC', 'start_hour' => 0, 'end_hour' => 23, 'template_uuid' => $template->uuid]]]);
}

it('authenticates signed events, deduplicates them and never exposes the signing secret', function () {
    $s = recoveryStore();
    $event = recoveryEvent();
    deliverRecoveryEvent($this, $s, $event, null, 'wrong')->assertUnauthorized();
    deliverRecoveryEvent($this, $s, $event, time() - 301)->assertUnauthorized();
    deliverRecoveryEvent($this, $s, $event)->assertOk();
    deliverRecoveryEvent($this, $s, $event)->assertOk();
    expect(CommerceCart::count())->toBe(1)->and(DB::table('commerce_store_events')->count())->toBe(1)->and($s->toArray())->not->toHaveKey('webhook_secret');
    deliverRecoveryEvent($this, $s, recoveryEvent(['total' => 20000]))->assertStatus(409);
});

it('blocks off-domain links and malformed phone, amount, currency and line items', function (array $changes) {
    deliverRecoveryEvent($this, recoveryStore(), recoveryEvent($changes))->assertUnprocessable();
    expect(CommerceCart::count())->toBe(0);
})->with([
    [['checkout_url' => 'https://evil.example/checkout']], [['checkout_url' => 'http://shop.example.com/checkout']],
    [['phone' => '9876543210']], [['total' => -1]], [['currency' => '???']], [['items' => [['name' => 'Item', 'quantity' => 0, 'unit_price' => 1]]]],
]);

it('does not reopen a completed checkout after a delayed cart update', function () {
    $s = recoveryStore();
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    deliverRecoveryEvent($this, $s, recoveryEvent(['event_id' => 'complete', 'type' => 'checkout.completed']))->assertOk();
    deliverRecoveryEvent($this, $s, recoveryEvent(['event_id' => 'late', 'occurred_at' => now()->subMinute()->toIso8601String()]))->assertOk();
    expect(CommerceCart::first()->status)->toBe('converted');
});

it('ignores stale updates but honors a delayed consent withdrawal', function () {
    $s = recoveryStore();
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    deliverRecoveryEvent($this, $s, recoveryEvent(['event_id' => 'old', 'occurred_at' => now()->subHours(3)->toIso8601String(), 'total' => 500]))->assertOk();
    expect(CommerceCart::first()->total)->toBe(10000);
    deliverRecoveryEvent($this, $s, recoveryEvent(['event_id' => 'withdrawn', 'type' => 'consent.revoked', 'occurred_at' => now()->subHours(4)->toIso8601String()]))->assertOk();
    expect(CommerceCart::first()->opted_out_at)->not->toBeNull();
});

it('scopes management and store credentials to the authorized company', function () {
    $s = recoveryStore();
    $u = User::factory()->create(['company_id' => $s->company_id]);
    $u->assignRole('admin');
    $foreign = recoveryStore();
    $this->actingAs($u)->getJson('/api/v1/commerce/recovery')->assertOk()->assertJsonCount(1, 'data.stores')->assertJsonMissing(['uuid' => $foreign->uuid]);
    $this->patchJson('/api/v1/commerce/stores/'.$foreign->uuid, ['enabled' => false])->assertNotFound();
    $this->deleteJson('/api/v1/commerce/stores/'.$foreign->uuid)->assertNotFound();
    $this->postJson('/api/v1/commerce/stores', ['name' => 'New', 'provider' => 'custom', 'domain' => 'new.example.com'])->assertCreated()->assertJsonStructure(['data' => ['secret', 'store' => ['uuid']]])->assertJsonMissingPath('data.store.webhook_secret');
});

it('rejects a disabled store and invalid templates', function () {
    $s = recoveryStore();
    $s->update(['enabled' => false]);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertNotFound();
    $settings = recoveryEnabled($s);
    $u = User::factory()->create(['company_id' => $s->company_id]);
    $u->assignRole('admin');
    $this->actingAs($u)->patchJson('/api/v1/commerce/recovery', ['enabled' => true, 'delay_minutes' => 60, 'timezone' => 'UTC', 'start_hour' => 9, 'end_hour' => 20, 'template_uuid' => fake()->uuid()])->assertUnprocessable();
});

it('sends one real template request and deduplicates subsequent jobs', function () {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    recoveryEnabled($s);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]])]);
    app(CartRecovery::class)->send(CommerceCart::first()->id);
    app(CartRecovery::class)->send(CommerceCart::first()->id);
    expect(CartRecoveryAttempt::count())->toBe(1)->and(CartRecoveryAttempt::first()->status)->toBe('sent');
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['type'] === 'template' && str_starts_with($r['template']['components'][0]['parameters'][0]['text'], url('/api/r/')));
    expect(MarketingLink::first()->destination)->toBe('https://shop.example.com/checkout?cart=private');
});

it('never retries an ambiguous provider send', function () {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    recoveryEnabled($s);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    Http::fake(fn () => throw new ConnectionException('timeout'));
    app(CartRecovery::class)->send(CommerceCart::first()->id);
    app(CartRecovery::class)->send(CommerceCart::first()->id);
    expect(CartRecoveryAttempt::count())->toBe(1)->and(CartRecoveryAttempt::first()->status)->toBe('unknown');
});

it('sends an approved dynamic checkout CTA and tracks its destination', function () {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    $settings = recoveryEnabled($s);
    $template = WhatsappTemplate::where('uuid', $settings->settings['recovery']['template_uuid'])->first();
    $template->update(['body' => 'Your cart is waiting. Reply STOP to opt out.', 'components' => [
        ['type' => 'BODY', 'text' => 'Your cart is waiting. Reply STOP to opt out.'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Complete order', 'url' => url('/api/r/').'{{1}}']]],
    ]]);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.cta']]])]);
    app(CartRecovery::class)->send(CommerceCart::first()->id);
    Http::assertSent(fn ($r) => $r['template']['components'][0]['sub_type'] === 'url' && $r['template']['components'][0]['parameters'][0]['text'] === MarketingLink::first()->token);
});

it('suppresses ineligible carts without sending', function (array $changes) {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    recoveryEnabled($s);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    $cart = CommerceCart::first();
    $cart->update($changes);
    Http::fake();
    app(CartRecovery::class)->send($cart->id);
    Http::assertNothingSent();
    expect(CartRecoveryAttempt::count())->toBe(0);
})->with([[['consented_at' => null]], [['opted_out_at' => '2026-11-28 12:00:00']], [['status' => 'converted']], [['status' => 'cancelled']], [['items' => []]], [['total' => 0]]]);

it('applies sending hours and a per-phone daily cap across stores', function () {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    $settings = recoveryEnabled($s);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    $cart = CommerceCart::first();
    $rules = $settings->settings;
    $rules['recovery']['start_hour'] = 13;
    $settings->update(['settings' => $rules]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]])]);
    app(CartRecovery::class)->send($cart->id);
    Http::assertNothingSent();
    $rules['recovery']['start_hour'] = 0;
    $settings->update(['settings' => $rules]);
    CartRecoveryAttempt::create(['commerce_cart_id' => $cart->id, 'status' => 'sent']);
    deliverRecoveryEvent($this, $s, recoveryEvent(['event_id' => 'another', 'cart_id' => 'cart-2']))->assertOk();
    app(CartRecovery::class)->send(CommerceCart::latest('id')->first()->id);
    Http::assertNothingSent();
});

it('captures native consent and applies STOP to later website carts too', function () {
    $this->travelTo(now()->setTime(12, 0));
    $s = recoveryStore();
    $settings = recoveryEnabled($s);
    $contact = Contact::factory()->create(['company_id' => $s->company_id, 'channel' => 'whatsapp', 'handle' => '919876543210', 'phone' => '919876543210']);
    $conversation = Conversation::factory()->create(['company_id' => $s->company_id, 'contact_id' => $contact->id, 'api_connection_id' => $settings->api_connection_id, 'channel' => 'whatsapp']);
    $session = OrderSession::factory()->create(['company_id' => $s->company_id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'api_connection_id' => $settings->api_connection_id, 'context' => ['cart' => [['name' => 'Shirt', 'quantity' => 1, 'unit_price' => 10000]], 'cart_total' => 10000, 'recovery_consented_at' => now()->subHours(2)->toIso8601String()]]);
    $service = app(CartRecovery::class);
    $service->capture($session);
    expect(CommerceCart::first()->phone)->toBe('+919876543210')->and(CommerceCart::first()->consented_at)->not->toBeNull();
    $service->optOut($conversation);
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    Http::fake();
    $service->send(CommerceCart::latest('id')->first()->id);
    Http::assertNothingSent();
    expect($contact->fresh()->recovery_opted_out_at)->not->toBeNull();
});

it('requires fresh consent when a cart changes its recipient phone', function () {
    $s = recoveryStore();
    deliverRecoveryEvent($this, $s, recoveryEvent())->assertOk();
    $next = recoveryEvent(['event_id' => 'new-phone', 'phone' => '+919999999999', 'occurred_at' => now()->subHour()->toIso8601String()]);
    unset($next['whatsapp_consent']);
    deliverRecoveryEvent($this, $s, $next)->assertOk();
    expect(CommerceCart::first()->consented_at)->toBeNull();
});
