<?php

use App\Jobs\ProcessInboundInstagramMessage;
use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config(['services.meta.app_secret' => 'platform-secret']);
    $this->connection = ApiConnection::factory()->create([
        'company_id' => Company::factory()->create()->id,
        'channel' => 'instagram', 'instagram_account_id' => 'company-ig', 'app_secret' => 'company-secret',
    ]);
});

function instagramSignaturePayload(string $accountId = 'company-ig', string $kind = 'dm'): array
{
    $entry = ['id' => $accountId];
    if ($kind === 'comment') {
        $entry['changes'] = [['field' => 'comments', 'value' => ['id' => 'comment-1', 'text' => 'Hello']]];
    } else {
        $entry['messaging'] = [['recipient' => ['id' => $accountId], 'sender' => ['id' => 'customer'], 'message' => ['mid' => 'mid-1', 'text' => 'Hello']]];
    }

    return ['object' => 'instagram', 'entry' => [$entry]];
}

function signedInstagramRequest($testCase, array $payload, string $secret)
{
    $body = json_encode($payload);

    return $testCase->call('POST', '/api/webhooks/instagram', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

it('accepts a company app signature for its own instagram account', function (string $kind) {
    signedInstagramRequest($this, instagramSignaturePayload('company-ig', $kind), 'company-secret')->assertNoContent();
    expect(WebhookEvent::count())->toBe(1);
    Queue::assertPushed(ProcessInboundInstagramMessage::class);
})->with(['dm', 'comment']);

it('rejects another company secret for the target instagram account', function () {
    ApiConnection::factory()->create(['channel' => 'instagram', 'company_id' => Company::factory()->create()->id, 'instagram_account_id' => 'other-ig', 'app_secret' => 'other-secret']);
    signedInstagramRequest($this, instagramSignaturePayload(), 'other-secret')->assertUnauthorized();
    expect(WebhookEvent::count())->toBe(0);
    Queue::assertNotPushed(ProcessInboundInstagramMessage::class);
});

it('does not let the global secret bypass a company app secret', function () {
    signedInstagramRequest($this, instagramSignaturePayload(), 'platform-secret')->assertUnauthorized();
    expect(WebhookEvent::count())->toBe(0);
});

it('uses the global secret for a connection without a company secret', function () {
    $this->connection->update(['app_secret' => null]);
    signedInstagramRequest($this, instagramSignaturePayload(), 'platform-secret')->assertNoContent();
});

it('still validates a company secret when no global secret is configured', function () {
    config(['services.meta.app_secret' => null]);
    signedInstagramRequest($this, instagramSignaturePayload(), 'company-secret')->assertNoContent();
    $this->postJson('/api/webhooks/instagram', instagramSignaturePayload())->assertUnauthorized();
});

it('rejects a company signature for an unknown account', function () {
    config(['services.meta.app_secret' => null]);
    signedInstagramRequest($this, instagramSignaturePayload('unknown-ig'), 'company-secret')->assertUnauthorized();
});

it('rejects a signed batch containing another company account', function () {
    ApiConnection::factory()->create(['channel' => 'instagram', 'company_id' => Company::factory()->create()->id, 'instagram_account_id' => 'other-ig', 'app_secret' => 'other-secret']);
    $payload = instagramSignaturePayload();
    $payload['entry'][] = instagramSignaturePayload('other-ig')['entry'][0];
    signedInstagramRequest($this, $payload, 'company-secret')->assertUnauthorized();
    expect(WebhookEvent::count())->toBe(0);
});
