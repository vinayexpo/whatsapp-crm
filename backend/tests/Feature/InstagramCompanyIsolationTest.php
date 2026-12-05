<?php

use App\Jobs\ProcessInboundInstagramMessage;
use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramComment;
use App\Models\InstagramStoryMention;
use App\Models\WebhookEvent;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed([PipelineStagesSeeder::class, RolesAndPermissionsSeeder::class]);
    Queue::fake();
});

function companyInstagramPayload(string $kind, string $accountId): array
{
    $entry = ['id' => $accountId];
    if ($kind === 'comment') {
        $entry['changes'] = [['field' => 'comments', 'value' => [
            'id' => 'company-comment', 'from' => ['id' => 'customer'],
            'text' => 'Hello', 'media' => ['id' => 'media-1'],
        ]]];
    } else {
        $message = $kind === 'story'
            ? ['mid' => 'company-story', 'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://instagram.com/story/1']]]]
            : ['mid' => 'company-dm', 'text' => 'Hello'];
        $entry['messaging'] = [['sender' => ['id' => 'customer'], 'recipient' => ['id' => $accountId], 'message' => $message]];
    }

    return ['entry' => [$entry]];
}

it('routes instagram events to the matching company instead of the first connection', function (string $kind) {
    $other = Company::factory()->create();
    ApiConnection::factory()->connected()->create(['company_id' => $other->id, 'channel' => 'instagram', 'instagram_account_id' => 'other-account']);
    $company = Company::factory()->create();
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $company->id, 'channel' => 'instagram', 'instagram_account_id' => 'target-account']);
    $event = WebhookEvent::create(['provider' => 'instagram', 'payload' => companyInstagramPayload($kind, 'target-account')]);

    (new ProcessInboundInstagramMessage($event->id))->handle();

    expect(Contact::where('company_id', $other->id)->count())->toBe(0);
    expect(Contact::where('company_id', $company->id)->count())->toBe(1);
    $record = match ($kind) {
        'comment' => InstagramComment::first(),
        'story' => InstagramStoryMention::first(),
        default => Conversation::first(),
    };
    expect($record->company_id)->toBe($company->id);
    if ($kind === 'dm') {
        expect($record->api_connection_id)->toBe($connection->id);
    }
})->with(['dm', 'comment', 'story']);

it('does not import an unknown instagram account into another company', function (string $kind) {
    ApiConnection::factory()->connected()->create(['company_id' => Company::factory()->create()->id, 'channel' => 'instagram', 'instagram_account_id' => 'known-account']);
    $event = WebhookEvent::create(['provider' => 'instagram', 'payload' => companyInstagramPayload($kind, 'unknown-account')]);

    (new ProcessInboundInstagramMessage($event->id))->handle();

    expect(Contact::count())->toBe(0);
    expect(Conversation::count())->toBe(0);
    expect(InstagramComment::count())->toBe(0);
    expect(InstagramStoryMention::count())->toBe(0);
})->with(['dm', 'comment', 'story']);

it('does not guess ownership when two companies saved the same instagram account', function () {
    foreach (range(1, 2) as $unused) {
        ApiConnection::factory()->connected()->create(['company_id' => Company::factory()->create()->id, 'channel' => 'instagram', 'instagram_account_id' => 'shared-account']);
    }
    $event = WebhookEvent::create(['provider' => 'instagram', 'payload' => companyInstagramPayload('dm', 'shared-account')]);

    (new ProcessInboundInstagramMessage($event->id))->handle();

    expect(Contact::count())->toBe(0);
});
