<?php

use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Models\CampaignRecipient;
use App\Models\Message;
use App\Models\WebhookEvent;
use Database\Seeders\PipelineStagesSeeder;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->seed(PipelineStagesSeeder::class);
});

function failureDetailsEvent(Message $message, string $state = 'failed'): WebhookEvent
{
    return WebhookEvent::create(['provider' => 'whatsapp', 'payload' => ['entry' => [['changes' => [['value' => ['statuses' => [[
        'id' => $message->external_message_id, 'status' => $state, 'errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue', 'error_data' => ['details' => str_repeat('Review the business payment settings. ', 20)]]],
    ]]]]]]]]]);
}

it('stores full provider errors and updates message and campaign recipient together', function () {
    expect(Schema::getColumnType('campaign_recipients', 'failure_reason'))->toBe('text');
    $message = Message::factory()->create(['external_message_id' => 'wamid.FAILURE', 'status' => 'sent']);
    $recipient = CampaignRecipient::factory()->create(['message_id' => $message->id, 'status' => 'sent']);
    $event = failureDetailsEvent($message);
    (new ProcessInboundWhatsAppMessage($event->id))->handle();
    expect($message->fresh()->status)->toBe('failed')->and($recipient->fresh()->status)->toBe('failed')
        ->and($recipient->fresh()->failure_reason)->toStartWith('Meta 131042:')->toContain(trim(str_repeat('Review the business payment settings. ', 20)))
        ->and($event->fresh()->status)->toBe('processed');
    (new ProcessInboundWhatsAppMessage(failureDetailsEvent($message, 'sent')->id))->handle();
    expect($message->fresh()->status)->toBe('failed')->and($recipient->fresh()->status)->toBe('failed');
});

it('previews and repairs saved failures without dispatching messages and is idempotent', function () {
    $message = Message::factory()->create(['external_message_id' => 'wamid.REPAIR', 'status' => 'failed']);
    $recipient = CampaignRecipient::factory()->create(['message_id' => $message->id, 'status' => 'sent']);
    failureDetailsEvent($message);
    $count = Message::count();
    $this->artisan('campaigns:repair-failures')->expectsOutputToContain('Would repair 1')->assertSuccessful();
    expect($recipient->fresh()->status)->toBe('sent');
    $this->artisan('campaigns:repair-failures --apply')->expectsOutputToContain('Repaired 1')->assertSuccessful();
    expect($recipient->fresh()->status)->toBe('failed')->and($recipient->fresh()->failure_reason)->toContain('131042')->and(Message::count())->toBe($count);
    $this->artisan('campaigns:repair-failures --apply')->expectsOutputToContain('Repaired 0')->assertSuccessful();
});

it('does not overwrite confirmed deliveries or unrelated recipient records during repair', function () {
    $message = Message::factory()->create(['external_message_id' => 'wamid.DELIVERED', 'status' => 'read']);
    $recipient = CampaignRecipient::factory()->create(['message_id' => $message->id, 'status' => 'read']);
    $event = failureDetailsEvent($message);
    (new ProcessInboundWhatsAppMessage($event->id))->handle();
    $this->artisan('campaigns:repair-failures --apply')->expectsOutputToContain('Repaired 0')->assertSuccessful();
    expect($message->fresh()->status)->toBe('read')->and($recipient->fresh()->status)->toBe('read');
});
