<?php

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\FollowUpTask;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\OpenAiCompletionClient;
use App\Services\Ai\WorkspaceAgents;
use App\Services\Commerce\CommerceMessageSender;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PipelineStagesSeeder::class);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->admin->assignRole('admin');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone' => '919876543210']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp']);
});

function workspaceAgentMessage(Conversation $conversation, string $text): Message
{
    return Message::factory()->create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'text' => $text]);
}

it('configures only workspace members and releases a handed-off conversation', function () {
    $foreign = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $otherChat = Conversation::factory()->create(['company_id' => $foreign->company_id]);
    $this->actingAs($this->admin)->patchJson('/api/v1/workspace-agents', [
        'roles' => ['sales'], 'channels' => ['whatsapp'], 'owner' => $foreign->uuid,
    ])->assertNotFound();
    $this->patchJson('/api/v1/workspace-agents', [
        'roles' => ['sales'], 'channels' => ['whatsapp'], 'owner' => $this->admin->uuid,
    ])->assertOk()->assertJsonPath('data.settings.roles.0', 'sales');
    $this->conversation->forceFill(['agent_paused_at' => now()])->save();
    $this->postJson('/api/v1/conversations/'.$otherChat->uuid.'/resume-ai-agent')->assertNotFound();
    $this->postJson('/api/v1/conversations/'.$this->conversation->uuid.'/resume-ai-agent')->assertOk();
    expect($this->conversation->fresh()->agent_paused_at)->toBeNull();
});

it('offers real availability and only reserves after an explicit choice', function () {
    $this->travelTo(now()->startOfDay());
    $this->company->forceFill(['agent_settings' => ['roles' => ['booking'], 'channels' => ['whatsapp'], 'owner_id' => $this->admin->id]])->save();
    $date = now()->addDay();
    BookingService::create([
        'company_id' => $this->company->id, 'name' => 'Consultation', 'active' => true,
        'duration_minutes' => 30, 'notice_minutes' => 0, 'timezone' => 'UTC',
        'hours' => [(string) $date->dayOfWeekIso => ['open' => '10:00', 'close' => '11:00']],
    ]);
    $this->mock(OpenAiCompletionClient::class)->shouldReceive('complete')->once()
        ->andReturn(json_encode(['action' => 'availability', 'date' => $date->toDateString(), 'service' => 'Consultation']));
    $this->mock(CommerceMessageSender::class)->shouldReceive('send')->twice()->andReturn(new Message);
    $agents = app(WorkspaceAgents::class);
    expect($agents->handle($this->conversation, workspaceAgentMessage($this->conversation, 'Book tomorrow')))->toBeTrue();
    expect(Appointment::count())->toBe(0);
    $confirmation = workspaceAgentMessage($this->conversation, 'BOOK 1');
    expect($agents->handle($this->conversation, $confirmation))->toBeTrue();
    expect(Appointment::where('contact_id', $this->contact->id)->sole()->starts_at->format('H:i'))->toBe('10:00');
});

it('pauses and creates a follow-up on human handoff', function () {
    $this->company->forceFill(['agent_settings' => ['roles' => ['support'], 'channels' => ['whatsapp'], 'owner_id' => $this->admin->id]])->save();
    $this->mock(OpenAiCompletionClient::class)->shouldNotReceive('complete');
    $this->mock(CommerceMessageSender::class)->shouldReceive('send')->once()->andReturn(new Message);
    $agents = app(WorkspaceAgents::class);
    expect($agents->handle($this->conversation, workspaceAgentMessage($this->conversation, 'human')))->toBeTrue();
    expect(FollowUpTask::where('contact_id', $this->contact->id)->value('owner_id'))->toBe($this->admin->id);
    expect($this->conversation->fresh()->agent_paused_at)->not->toBeNull();
    expect($agents->handle($this->conversation, workspaceAgentMessage($this->conversation, 'Another question')))->toBeTrue();
});

it('restricts the marketing suggestion to existing workspace segments', function () {
    $segment = \App\Models\CustomerSegment::create([
        'company_id' => $this->company->id, 'name' => 'Recent buyers',
        'rules' => [['field' => 'hasPurchased', 'value' => 'yes']],
    ]);
    $foreign = \App\Models\CustomerSegment::create([
        'company_id' => Company::factory()->create()->id, 'name' => 'Other workspace',
        'rules' => [['field' => 'channel', 'value' => 'whatsapp']],
    ]);
    $this->mock(OpenAiCompletionClient::class)->shouldReceive('complete')->twice()
        ->andReturn(
            json_encode(['id' => $segment->uuid, 'reason' => 'Fits the campaign.']),
            json_encode(['id' => $foreign->uuid, 'reason' => 'Invalid selection.']),
        );
    $payload = ['brief' => 'Show a new item to recent buyers.'];
    $this->actingAs($this->admin)->postJson('/api/v1/workspace-agents/suggest-audience', $payload)
        ->assertOk()->assertJsonPath('data.id', $segment->uuid);
    $this->postJson('/api/v1/workspace-agents/suggest-audience', $payload)->assertOk()->assertJsonPath('data.id', null);
});

it('runs read-only agent scenarios and restores an earlier workspace settings version', function () {
    $this->actingAs($this->admin)->patchJson('/api/v1/workspace-agents', [
        'roles' => ['support'], 'channels' => ['whatsapp'], 'owner' => $this->admin->uuid,
    ])->assertOk();
    $settings = '/api/v1/workspace-agents';
    $version = $this->getJson($settings.'/releases')->assertOk()->json('data.releases.0.id');
    $this->patchJson($settings, ['roles' => [], 'channels' => [], 'owner' => null])->assertOk();
    $case = ['message' => 'human', 'expected' => 'handoff'];
    $this->postJson($settings.'/scenarios', ['name' => 'Ask for a person', 'role' => 'support', 'steps' => [$case]])
        ->assertOk()->assertJsonPath('data.scenarios.0.steps.0.message', 'human');
    $this->postJson($settings.'/scenarios/step', [...$case, 'role' => 'support'])
        ->assertOk()->assertJsonPath('data.passed', true);
    expect($this->conversation->fresh()->agent_paused_at)->toBeNull();
    $this->postJson($settings.'/releases/'.$version.'/restore')->assertOk();
    $this->getJson($settings)->assertOk()->assertJsonPath('data.settings.roles.0', 'support');
});
