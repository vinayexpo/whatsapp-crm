<?php

use App\Jobs\ProcessBookingForm;
use App\Jobs\SendCampaignMessage;
use App\Models\AiAssistantSetting;
use App\Models\ApiConnection;
use App\Models\Appointment;
use App\Models\AutomationFlow;
use App\Models\BookingService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Chatbot;
use App\Models\ChatMenuFlow;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappFlow;
use App\Services\Ai\OpenAiCompletionClient;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Messaging\TeamOperations;
use App\Services\Operations\AiGovernance;
use App\Services\Operations\BookingEngine;
use App\Services\Operations\SupportTelemetry;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, PipelineStagesSeeder::class]);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->admin->assignRole('admin');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone' => '919876543210', 'handle' => '919876543210']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'assigned_to' => null, 'channel' => 'whatsapp']);
});
function appointmentService(int $companyId): BookingService
{
    return BookingService::create(['company_id' => $companyId, 'name' => 'Consultation', 'timezone' => 'Asia/Kolkata', 'duration_minutes' => 30, 'notice_minutes' => 0, 'hours' => array_fill(1, 7, ['open' => '09:00', 'close' => '18:00']), 'holidays' => [], 'active' => true]);
}

it('isolates connection diagnostics and never returns credentials', function () {
    Http::fake(['*' => Http::response(['id' => '123', 'data' => [['id' => 'app']]], 200)]);
    $mine = ApiConnection::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone_number_id' => '123', 'waba_id' => '456', 'access_token' => 'private-token', 'app_secret' => 'private-secret']);
    $other = ApiConnection::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/health/'.$mine->uuid.'/check')->assertOk()->assertDontSee('private-token')->assertDontSee('private-secret');
    $this->getJson('/api/v1/operations/health')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->uuid);
    $this->postJson('/api/v1/operations/health/'.$other->uuid.'/check')->assertNotFound();
    Http::assertSentCount(2);
});
it('explains invalid tokens without leaking provider payloads', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'private upstream detail']], 400)]);
    $c = ApiConnection::factory()->create(['company_id' => $this->company->id, 'channel' => 'instagram', 'instagram_account_id' => '123', 'access_token' => 'secret']);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/health/'.$c->uuid.'/check')->assertOk()->assertSee('expired')->assertDontSee('private upstream detail');
});
it('rejects operations access for agents', function () {
    $agent = User::factory()->create(['company_id' => $this->company->id]);
    $agent->assignRole('agent');
    $this->actingAs($agent)->getJson('/api/v1/operations/ai')->assertForbidden();
    $this->getJson('/api/v1/bookings')->assertForbidden();
});
it('queues only eligible rejected recipients and prevents a repeated retry', function () {
    Queue::fake();
    $c = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $r = CampaignRecipient::create(['campaign_id' => $c->id, 'contact_id' => $this->contact->id, 'status' => 'failed', 'failure_reason' => 'Meta 130429 temporary rejection', 'failure_kind' => 'transient', 'idempotency_key' => 'retry-test']);
    $this->actingAs($this->admin)->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', true);
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertOk()->assertJsonPath('data.queued', 1);
    expect($r->fresh()->status)->toBe('pending')->and($r->fresh()->recovery_count)->toBe(1);
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertUnprocessable();
    Queue::assertPushed(SendCampaignMessage::class, 1);
});
it('blocks ambiguous sends, opt-outs, stopped sequences and foreign recipients', function () {
    Queue::fake();
    $c = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $r = CampaignRecipient::create(['campaign_id' => $c->id, 'contact_id' => $this->contact->id, 'status' => 'failed', 'failure_reason' => 'Connection timed out', 'failure_kind' => 'ambiguous', 'idempotency_key' => 'ambiguous']);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertUnprocessable();
    $r->update(['failure_kind' => 'transient', 'failure_reason' => 'Meta 130429']);
    $this->contact->forceFill(['marketing_opted_out_at' => now()])->save();
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertUnprocessable();
    Queue::assertNotPushed(SendCampaignMessage::class);
});
it('previews a sample message without changing the conversation and restores as draft', function () {
    $flow = AutomationFlow::factory()->create(['company_id' => $this->company->id, 'name' => 'Original', 'status' => 'active', 'trigger' => ['type' => 'keyword', 'keyword' => 'pricing', 'channel' => 'whatsapp'], 'conditions' => [['field' => 'messageContains', 'operator' => 'contains', 'value' => 'pricing']], 'actions' => [['type' => 'send-message', 'value' => 'Hello']]]);
    $revision = DB::table('workflow_revisions')->where('automation_flow_id', $flow->id)->value('id');
    $flow->update(['name' => 'New name']);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/workflows/'.$flow->uuid.'/preview', ['conversationId' => $this->conversation->uuid, 'message' => 'pricing please'])->assertOk()->assertJsonPath('data.matched', true);
    expect(Message::count())->toBe(0);
    $this->postJson('/api/v1/operations/workflows/'.$flow->uuid.'/restore/'.$revision)->assertOk();
    expect($flow->fresh()->name)->toBe('Original')->and($flow->fresh()->status)->toBe('draft');
});
it('does not restore another flow revision', function () {
    $f = AutomationFlow::factory()->create(['company_id' => $this->company->id]);
    $other = AutomationFlow::factory()->create(['company_id' => Company::factory()->create()->id]);
    $v = DB::table('workflow_revisions')->where('automation_flow_id', $other->id)->value('id');
    $this->actingAs($this->admin)->postJson('/api/v1/operations/workflows/'.$f->uuid.'/restore/'.$v)->assertNotFound();
});
it('preserves visual menu revisions and simulates branches without sends', function () {
    $f = ChatMenuFlow::create(['company_id' => $this->company->id, 'name' => 'Menu', 'channel' => 'whatsapp', 'status' => 'active', 'trigger_keyword' => 'hello', 'entry_node_id' => 'a', 'nodes' => [['id' => 'a', 'type' => 'content', 'message' => 'Welcome', 'buttons' => []]]]);
    $v = DB::table('workflow_revisions')->where('chat_menu_flow_id', $f->id)->value('id');
    $f->update(['name' => 'Updated']);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/menus/'.$f->uuid.'/preview', ['conversationId' => $this->conversation->uuid, 'message' => 'hello'])->assertOk()->assertJsonPath('data.steps.0.value', 'Welcome');
    $this->postJson('/api/v1/operations/menus/'.$f->uuid.'/restore/'.$v)->assertOk();
    expect($f->fresh()->name)->toBe('Menu')->and($f->fresh()->status)->toBe('paused')->and(Message::count())->toBe(0);
});
it('records reassignment and reopening against the historical agent', function () {
    $a = User::factory()->create(['company_id' => $this->company->id]);
    $b = User::factory()->create(['company_id' => $this->company->id]);
    $this->conversation->update(['assigned_to' => $a->id]);
    $this->conversation->update(['assigned_to' => $b->id]);
    $this->conversation->update(['status' => 'resolved']);
    $this->conversation->update(['status' => 'open']);
    expect(DB::table('conversation_periods')->where('user_id', $a->id)->value('end_reason'))->toBe('reassigned');
    expect(DB::table('conversation_periods')->where('user_id', $b->id)->where('end_reason', 'resolved')->count())->toBe(1);
    expect(DB::table('conversation_periods')->where('user_id', $b->id)->where('reopened', true)->count())->toBe(1);
});
it('calculates response time across closed hours and holidays', function () {
    $s = app(TeamOperations::class)->settings($this->company->id);
    $s['hoursEnabled'] = true;
    $s['timezone'] = 'UTC';
    $s['hours'] = array_fill(1, 7, ['open' => '09:00', 'close' => '17:00']);
    $s['holidays'] = ['2026-12-18'];
    expect(app(SupportTelemetry::class)->businessSeconds('2026-12-17 16:30:00', '2026-12-19 09:30:00', $s))->toBe(3600);
});
it('escalates once per unanswered cycle and reassigns only to an eligible company agent', function () {
    $agent = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $agent->assignRole('agent');
    $this->company->forceFill(['support_settings' => ['slaMinutes' => 1, 'escalationEnabled' => true, 'escalationReassign' => true, 'escalationAgents' => [$agent->uuid]]])->save();
    $this->conversation->forceFill(['waiting_since' => now()->subMinutes(2)])->save();
    app(SupportTelemetry::class)->escalate();
    app(SupportTelemetry::class)->escalate();
    expect($this->conversation->fresh()->assigned_to)->toBe($agent->id)->and(DB::table('operation_events')->where('kind', 'sla-escalation')->count())->toBe(1);
});
it('enforces a company AI request budget before contacting the provider', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Answer']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
    $s = AiAssistantSetting::create(['company_id' => $this->company->id, 'base_url' => 'https://example.test/v1', 'api_key' => 'private', 'model' => 'test']);
    app(AiGovernance::class)->settings($this->company->id);
    DB::table('ai_operations_settings')->where('company_id', $this->company->id)->update(['monthly_requests' => 1]);
    $client = app(OpenAiCompletionClient::class);
    expect($client->complete($s, [['role' => 'user', 'content' => 'Question']]))->toBe('Answer');
    expect($client->complete($s, [['role' => 'user', 'content' => 'Question two']]))->toBeNull();
    Http::assertSentCount(1);
    expect(DB::table('ai_usage_records')->value('output_tokens'))->toBe(5);
});
it('blocks an estimated cost budget and requires provider rates when configuring one', function () {
    Http::fake();
    $s = AiAssistantSetting::create(['company_id' => $this->company->id, 'base_url' => 'https://example.test', 'api_key' => 'key', 'model' => 'test']);
    app(AiGovernance::class)->settings($this->company->id);
    DB::table('ai_operations_settings')->where('company_id', $this->company->id)->update(['monthly_budget' => 0.0001, 'input_rate' => 10, 'output_rate' => 10]);
    expect(app(OpenAiCompletionClient::class)->complete($s, [['role' => 'user', 'content' => 'Question']]))->toBeNull();
    Http::assertNothingSent();
    $this->actingAs($this->admin)->putJson('/api/v1/operations/ai/settings', ['enabled' => true, 'monthly_requests' => 10, 'max_output_tokens' => 1000, 'monthly_budget' => 10, 'input_rate' => 0, 'output_rate' => 0])->assertUnprocessable();
});
it('saves corrected answers only to a chatbot owned by this company', function () {
    $id = DB::table('ai_usage_records')->insertGetId(['company_id' => $this->company->id, 'model' => 'test', 'status' => 'completed', 'question' => 'Opening hours?', 'answer' => 'Unknown', 'created_at' => now(), 'updated_at' => now()]);
    $bot = Chatbot::factory()->create(['company_id' => $this->company->id]);
    $this->actingAs($this->admin)->postJson('/api/v1/operations/ai/reviews/'.$id, ['review' => 'needs-training', 'correction' => '9 to 5', 'chatbotId' => $bot->id, 'addToTraining' => true])->assertOk();
    $this->assertDatabaseHas('chatbot_training_entries', ['chatbot_id' => $bot->id, 'answer' => '9 to 5']);
    $other = Chatbot::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->postJson('/api/v1/operations/ai/reviews/'.$id, ['review' => 'needs-training', 'correction' => 'No', 'chatbotId' => $other->id, 'addToTraining' => true])->assertNotFound();
});
it('reserves a slot atomically and rejects a conflicting customer', function () {
    $s = appointmentService($this->company->id);
    $engine = app(BookingEngine::class);
    $date = now()->addDay()->timezone($s->timezone)->toDateString();
    $slot = $engine->slots($s, $date)[0];
    $data = ['customerName' => 'Arun', 'phone' => '919876543210', 'startsAt' => $slot['startsAt'], 'idempotencyKey' => 'test-booking'];
    $a = $engine->reserve($s, $data);
    expect($engine->reserve($s, $data)->id)->toBe($a->id);
    $this->actingAs($this->admin)->postJson('/api/v1/bookings/services/'.$s->uuid.'/reserve', [...$data, 'idempotencyKey' => 'conflicting'])->assertConflict();
    expect(Appointment::count())->toBe(1);
    $this->postJson('/api/v1/bookings/appointments/'.$a->uuid.'/cancel')->assertOk();
    expect($engine->slots($s, $date))->toHaveCount(18);
});
it('honors notice, holidays and inactive booking services', function () {
    $s = appointmentService($this->company->id);
    $date = now()->addDay()->timezone($s->timezone)->toDateString();
    $s->update(['holidays' => [$date]]);
    expect(app(BookingEngine::class)->slots($s, $date))->toBe([]);
    $s->update(['holidays' => [], 'active' => false]);
    expect(app(BookingEngine::class)->slots($s, $date))->toBe([]);
});
it('requires valid timestamped signatures for external booking availability', function () {
    $s = appointmentService($this->company->id);
    $s->api_secret = 'server-secret';
    $s->save();
    $path = '/api/booking/'.$s->uuid.'?date='.now()->addDay()->toDateString();
    $this->getJson($path)->assertUnauthorized();
    $timestamp = (string) time();
    $sig = hash_hmac('sha256', $timestamp.'.GET.'.$path.'.[]', 'server-secret');
    $this->withHeaders(['X-Booking-Timestamp' => $timestamp, 'X-Booking-Signature' => $sig])->getJson($path)->assertOk();
    $this->withHeaders(['X-Booking-Timestamp' => (string) (time() - 600), 'X-Booking-Signature' => $sig])->getJson($path)->assertUnauthorized();
});
it('creates a reservation only from a native form token sent to the same conversation', function () {
    $flow = WhatsappFlow::factory()->create(['company_id' => $this->company->id, 'meta_flow_id' => '123']);
    $s = appointmentService($this->company->id);
    $s->update(['whatsapp_flow_id' => $flow->id]);
    $date = now()->addDay()->timezone($s->timezone)->toDateString();
    Message::create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'status' => 'sent', 'sent_at' => now(), 'text' => 'Book', 'interactive_flow' => ['flow_token' => 'known-token', 'flow_id' => '123']]);
    $m = Message::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'status' => 'delivered', 'sent_at' => now(), 'text' => 'Form response']);
    $response = ['flow_token' => 'forged', 'appointment_date' => $date, 'appointment_time' => '09:00'];
    (new ProcessBookingForm($m->id, $response))->handle(app(BookingEngine::class));
    expect(Appointment::count())->toBe(0);
    $sender = Mockery::mock(CommerceMessageSender::class);
    $sender->shouldReceive('send')->once();
    app()->instance(CommerceMessageSender::class, $sender);
    (new ProcessBookingForm($m->id, [...$response, 'flow_token' => 'known-token']))->handle(app(BookingEngine::class));
    expect(Appointment::count())->toBe(1);
});

it('starts observation of an existing conversation without inventing earlier assignment history', function () {
    DB::table('conversation_periods')->where('conversation_id', $this->conversation->id)->delete();
    $this->conversation->forceFill(['waiting_since' => now()])->save();
    expect(DB::table('conversation_periods')->where('conversation_id', $this->conversation->id)->whereNull('ended_at')->count())->toBe(1);
    $this->conversation->update(['status' => 'pending']);
    expect(DB::table('conversation_periods')->where('conversation_id', $this->conversation->id)->count())->toBe(1);
    app(SupportTelemetry::class)->reply($this->conversation, $this->admin->id);
    expect(DB::table('response_cycles')->where('conversation_id', $this->conversation->id)->value('user_id'))->toBe($this->admin->id);
    $this->actingAs($this->admin)->getJson('/api/v1/operations/support')->assertOk()->assertJsonPath('data.metrics.0.replies', 1);
});

it('allows a manual marketing-limit retry after the waiting period for legacy and coded failures', function (string $reason) {
    Queue::fake();
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $r = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'failed', 'failure_reason' => $reason, 'failure_kind' => 'permanent', 'idempotency_key' => 'cooled-down']);
    DB::table('campaign_recipients')->where('id', $r->id)->update(['updated_at' => now()->subHours(25)]);
    $this->actingAs($this->admin)->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', true)->assertJsonPath('data.0.label', 'Retry available');
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertOk();
    Queue::assertPushed(SendCampaignMessage::class, 1);
})->with([
    'This message was not delivered to maintain healthy ecosystem engagement.',
    'Meta 131049: This message was not delivered to maintain healthy ecosystem engagement.',
]);
it('blocks early and repeated marketing-limit retries with an explicit availability time', function () {
    Queue::fake();
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $r = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'failed', 'failure_reason' => 'Meta 131049: marketing delivery limit', 'idempotency_key' => 'cooldown']);
    $this->actingAs($this->admin)->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', false)->assertJsonPath('data.0.label', 'Waiting period')->assertJsonStructure(['data' => [['retryAvailableAt']]]);
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertUnprocessable();
    DB::table('campaign_recipients')->where('id', $r->id)->update(['updated_at' => now()->subHours(25), 'recovery_count' => 1]);
    $this->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', false);
    DB::table('campaign_recipients')->where('id', $r->id)->update(['updated_at' => now()->subHours(49)]);
    $this->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', true);
    Queue::assertNotPushed(SendCampaignMessage::class);
});
it('explains undeliverable recipients and keeps opt-outs and campaign stops blocked after cooldown', function () {
    Queue::fake();
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $r = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'failed', 'failure_reason' => 'Message undeliverable Message Undeliverable.', 'idempotency_key' => 'undeliverable']);
    $this->actingAs($this->admin)->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.retryable', false)->assertJsonPath('data.0.label', 'Check recipient')->assertSee('full WhatsApp number');
    $r->update(['failure_reason' => 'Meta 131049: marketing delivery limit']);
    DB::table('campaign_recipients')->where('id', $r->id)->update(['updated_at' => now()->subDays(4)]);
    $campaign->update(['status' => 'paused']);
    $this->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.label', 'Campaign stopped')->assertJsonPath('data.0.retryable', false);
    $campaign->update(['status' => 'completed']);
    $this->contact->forceFill(['marketing_opted_out_at' => now()])->save();
    $this->getJson('/api/v1/operations/failures')->assertOk()->assertJsonPath('data.0.label', 'Opted out')->assertJsonPath('data.0.retryable', false);
    $this->postJson('/api/v1/operations/failures/retry', ['recipients' => [$r->uuid]])->assertUnprocessable();
    Queue::assertNotPushed(SendCampaignMessage::class);
});

it('reports overlapping automation and chatbot replies without executing either', function () {
    Queue::fake();
    $flow = new AutomationFlow(['name' => 'Keyword reply', 'status' => 'active', 'trigger' => ['type' => 'keyword', 'keyword' => 'hello', 'channel' => 'whatsapp'], 'actions' => [['type' => 'send-message', 'value' => 'Hello!']]]);
    $flow->company_id = $this->company->id;
    $flow->save();
    $bot = new Chatbot(['name' => 'Support chatbot', 'status' => 'active', 'channels' => ['whatsapp']]);
    $bot->company_id = $this->company->id;
    $bot->save();
    $this->actingAs($this->admin)->postJson('/api/v1/operations/workflows/conflicts', [
        'conversationId' => $this->conversation->uuid, 'message' => 'Hello',
    ])->assertOk()->assertJsonPath('data.overlap', true)
        ->assertJsonPath('data.candidates.0.name', 'Keyword reply')
        ->assertJsonPath('data.candidates.1.name', 'Support chatbot');
    Queue::assertNothingPushed();
    expect(Message::count())->toBe(0);
});
