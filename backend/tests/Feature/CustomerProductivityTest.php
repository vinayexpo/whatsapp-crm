<?php

use App\Jobs\SendCampaignMessage;
use App\Models\AiAssistantSetting;
use App\Models\ApiConnection;
use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerSegment;
use App\Models\CustomerSurvey;
use App\Models\FollowUpTask;
use App\Models\Message;
use App\Models\SavedReply;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Operations\BookingEngine;
use App\Services\Productivity\AppointmentCare;
use App\Services\Productivity\CustomerFeedback;
use App\Services\Productivity\FollowUps;
use App\Services\Productivity\SegmentAudience;
use Carbon\Carbon;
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
    $this->agent = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->agent->assignRole('agent');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'name' => 'Arun Kumar', 'phone' => '919876543210', 'handle' => '919876543210', 'channel' => 'whatsapp']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'assigned_to' => $this->agent->id, 'channel' => 'whatsapp', 'status' => 'open']);
});
function productivityService(int $companyId): BookingService
{
    return BookingService::create(['company_id' => $companyId, 'name' => 'Consultation', 'timezone' => 'Asia/Kolkata', 'duration_minutes' => 30, 'notice_minutes' => 0, 'hours' => array_fill(1, 7, ['open' => '09:00', 'close' => '18:00']), 'holidays' => [], 'active' => true]);
}
function productivityBooking($test, BookingService $s, string $key = 'first'): Appointment
{
    $slot = app(BookingEngine::class)->slots($s, now()->addDay()->timezone($s->timezone)->toDateString())[0];

    return app(BookingEngine::class)->reserve($s, ['customerName' => 'Arun Kumar', 'phone' => $test->contact->phone, 'startsAt' => $slot['startsAt'], 'idempotencyKey' => $key], 'dashboard', $test->contact);
}

it('creates reusable replies, personalizes only allowed variables and inserts no message', function () {
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/replies', ['title' => 'Greeting', 'shortcut' => 'hello', 'body' => 'Hi {{first_name}}, {{agent_name}} from {{company_name}} here.'])->assertOk();
    $reply = SavedReply::first();
    $this->actingAs($this->agent)->postJson('/api/v1/productivity/replies/'.$reply->uuid.'/render', ['contactId' => $this->contact->uuid])->assertOk()->assertSee('Hi Arun');
    expect(Message::count())->toBe(0);
    $this->postJson('/api/v1/productivity/replies', ['title' => 'Unauthorized', 'shortcut' => 'other', 'body' => 'No'])->assertForbidden();
    $this->actingAs($this->admin)->putJson('/api/v1/productivity/replies/'.$reply->uuid, ['title' => 'Bad', 'shortcut' => 'hello', 'body' => '{{api_key}}'])->assertUnprocessable();
});
it('isolates replies and contacts by company', function () {
    $other = Company::factory()->create();
    $reply = SavedReply::create(['company_id' => $other->id, 'title' => 'Other', 'shortcut' => 'other', 'body' => 'Secret']);
    $this->actingAs($this->admin)->getJson('/api/v1/productivity/replies')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/productivity/replies/'.$reply->uuid.'/render', ['contactId' => $this->contact->uuid])->assertNotFound();
});
it('assigns follow-ups, protects ownership and reminds once after the due time', function () {
    Queue::fake();
    $data = ['title' => 'Call about the quote', 'notes' => 'Customer requested tomorrow', 'dueAt' => now()->subMinute()->toIso8601String(), 'ownerId' => $this->agent->uuid, 'contactId' => $this->contact->uuid, 'status' => 'open'];
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/tasks', $data)->assertOk();
    $task = FollowUpTask::first();
    app(FollowUps::class)->overdue();
    app(FollowUps::class)->overdue();
    expect(DB::table('notifications')->where('user_id', $this->agent->id)->where('title', 'Follow-up overdue')->count())->toBe(1);
    $otherAgent = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $otherAgent->assignRole('agent');
    $this->actingAs($otherAgent)->getJson('/api/v1/productivity/tasks')->assertOk()->assertJsonCount(0, 'data.tasks.data');
    $this->putJson('/api/v1/productivity/tasks/'.$task->uuid, [...$data, 'ownerId' => $otherAgent->uuid])->assertForbidden();
    $this->actingAs($this->agent)->putJson('/api/v1/productivity/tasks/'.$task->uuid, [...$data, 'status' => 'done'])->assertOk();
    expect($task->fresh()->status)->toBe('done');
});
it('rejects foreign and inactive follow-up owners', function () {
    $other = User::factory()->create(['company_id' => Company::factory()->create()->id, 'status' => 'active']);
    $other->assignRole('agent');
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/tasks', ['title' => 'Bad assignment', 'dueAt' => now()->toIso8601String(), 'ownerId' => $other->uuid, 'status' => 'open'])->assertNotFound();
});
it('summarizes internally through company AI governance and detects new messages', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => "Customer request: quote.\nConfirmed commitments: not stated.\nNext action: confirm scope."]]], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 30]])]);
    $settings = new AiAssistantSetting(['base_url' => 'https://example.test/v1', 'api_key' => 'private', 'model' => 'test']);
    $settings->company_id = $this->company->id;
    $settings->save();
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'text' => 'Please send a quote']);
    $this->actingAs($this->agent)->postJson('/api/v1/productivity/conversations/'.$this->conversation->uuid.'/summary')->assertOk()->assertSee('not stated');
    expect(Message::where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->count())->toBe(0);
    expect(DB::table('ai_usage_records')->where('company_id', $this->company->id)->count())->toBe(1);
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'text' => 'Updated request']);
    $this->getJson('/api/v1/productivity/conversations/'.$this->conversation->uuid)->assertOk()->assertJsonPath('data.summary.stale', true);
});
it('returns a clear error when summary AI is not configured', function () {
    Http::fake();
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'text' => 'Question']);
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/conversations/'.$this->conversation->uuid.'/summary')->assertUnprocessable();
    Http::assertNothingSent();
});
it('requests a rating only when enabled and attributes it to the resolution agent', function () {
    Queue::fake();
    $this->conversation->update(['status' => 'resolved']);
    expect(CustomerSurvey::count())->toBe(0);
    $this->conversation->update(['status' => 'open']);
    $this->company->productivity_settings = ['csatEnabled' => true];
    $this->company->save();
    $this->conversation->update(['status' => 'resolved']);
    $s = CustomerSurvey::first();
    expect($s->agent_id)->toBe($this->agent->id);
    $this->conversation->update(['status' => 'open']);
    $this->conversation->update(['status' => 'resolved']);
    expect(CustomerSurvey::count())->toBe(1);
    $sent = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound']);
    $s->update(['status' => 'sent', 'message_id' => $sent->id]);
    $in = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'text' => '5', 'interactive_reply_id' => 'csat:'.$s->uuid.':5']);
    expect(app(CustomerFeedback::class)->receive($this->conversation, $in))->toBeTrue()->and($s->fresh()->score)->toBe(5);
    $this->actingAs($this->admin)->getJson('/api/v1/productivity/feedback')->assertOk()->assertJsonPath('data.metrics.0.responses', 1);
});
it('skips feedback requests outside the WhatsApp window', function () {
    Queue::fake();
    $this->company->productivity_settings = ['csatEnabled' => true];
    $this->company->save();
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sent_at' => now()->subHours(25)]);
    $this->conversation->update(['status' => 'resolved']);
    $s = CustomerSurvey::first();
    app(CustomerFeedback::class)->send($s->id);
    expect($s->fresh()->status)->toBe('skipped');
});
it('does not accept another conversations rating token', function () {
    $other = Conversation::factory()->create(['company_id' => $this->company->id]);
    $s = CustomerSurvey::create(['company_id' => $this->company->id, 'conversation_id' => $other->id, 'status' => 'sent']);
    $m = Message::factory()->create(['conversation_id' => $this->conversation->id, 'interactive_reply_id' => 'csat:'.$s->uuid.':1']);
    expect(app(CustomerFeedback::class)->receive($this->conversation, $m))->toBeFalse();
});
it('re-evaluates dynamic segments when contacts change and isolates companies', function () {
    $s = CustomerSegment::create(['company_id' => $this->company->id, 'name' => 'Chennai leads', 'rules' => [['field' => 'location', 'value' => 'Chennai']]]);
    $query = app(SegmentAudience::class);
    $this->contact->update(['location' => 'Bengaluru']);
    expect($query->query($s)->count())->toBe(0);
    $this->contact->update(['location' => 'Chennai']);
    Contact::factory()->create(['company_id' => Company::factory()->create()->id, 'location' => 'Chennai']);
    expect($query->query($s)->count())->toBe(1);
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/segments', ['name' => 'Invalid', 'rules' => [['field' => 'raw_sql', 'value' => '1=1']]])->assertUnprocessable();
});
it('uses the latest segment audience when a scheduled campaign dispatches', function () {
    Queue::fake();
    $segment = CustomerSegment::create(['company_id' => $this->company->id, 'name' => 'Interested', 'rules' => [['field' => 'location', 'value' => 'Chennai']]]);
    $this->contact->update(['location' => 'Delhi']);
    $this->actingAs($this->admin)->postJson('/api/v1/campaigns', ['name' => 'Segment campaign', 'channel' => 'whatsapp', 'message' => 'Hello', 'segmentId' => $segment->uuid, 'scheduledAt' => now()->addHour()->toIso8601String()])->assertCreated();
    $campaign = Campaign::first();
    expect($campaign->recipient_count)->toBe(0);
    $this->contact->update(['location' => 'Chennai']);
    $this->travel(2)->hours();
    $this->artisan('campaigns:dispatch')->assertSuccessful();
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->count())->toBe(1);
    Queue::assertPushed(SendCampaignMessage::class);
});
it('does not replace deleted segment audiences with a broad campaign audience', function () {
    Queue::fake();
    $segment = CustomerSegment::create(['company_id' => $this->company->id, 'name' => 'All WA', 'rules' => [['field' => 'channel', 'value' => 'whatsapp']]]);
    $c = Campaign::factory()->create(['company_id' => $this->company->id, 'customer_segment_id' => $segment->id, 'status' => 'scheduled', 'scheduled_at' => now()->subMinute(), 'dispatched_at' => null]);
    $segment->delete();
    $this->artisan('campaigns:dispatch')->assertSuccessful();
    expect($c->fresh()->status)->toBe('failed');
    expect(CampaignRecipient::where('campaign_id', $c->id)->count())->toBe(0);
});
it('supports private appointment confirmation, cancellation and conflict-safe rescheduling', function () {
    $s = productivityService($this->company->id);
    $a = productivityBooking($this, $s);
    $care = app(AppointmentCare::class);
    $url = $care->link($a);
    $token = basename(parse_url($url, PHP_URL_PATH));
    $this->getJson('/api/appointment/'.$token)->assertOk()->assertDontSee($this->contact->phone);
    $this->getJson('/api/appointment/'.$a->uuid.'.'.str_repeat('x', 64))->assertNotFound();
    $this->postJson('/api/appointment/'.$token, ['action' => 'confirm'])->assertOk();
    expect($a->fresh()->confirmed_at)->not->toBeNull();
    $slots = app(BookingEngine::class)->slots($s, now()->addDays(2)->timezone($s->timezone)->toDateString());
    $this->postJson('/api/appointment/'.$token, ['action' => 'reschedule', 'startsAt' => $slots[0]['startsAt']])->assertOk();
    expect($a->fresh()->starts_at->equalTo(Carbon::parse($slots[0]['startsAt'])))->toBeTrue()->and($a->fresh()->confirmed_at)->toBeNull();
    $this->postJson('/api/appointment/'.$token, ['action' => 'cancel'])->assertOk();
    expect($a->fresh()->status)->toBe('cancelled');
});
it('requires reminder consent and queues only one utility reminder per appointment time', function () {
    Queue::fake();
    $s = productivityService($this->company->id);
    $a = productivityBooking($this, $s);
    $t = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'category' => 'utility', 'status' => 'approved', 'body' => 'Hello {{1}}, {{2}} on {{3}}. Manage {{4}}', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, {{2}} on {{3}}. Manage {{4}}']]]);
    $s->forceFill(['reminders_enabled' => true, 'reminder_hours' => 48, 'reminder_template_id' => $t->id])->save();
    $care = app(AppointmentCare::class);
    $care->queue($a);
    expect(CampaignRecipient::count())->toBe(0);
    $a->reminder_consented_at = now();
    $a->save();
    $care->queue($a);
    $care->queue($a);
    expect(CampaignRecipient::count())->toBe(1)->and($a->fresh()->reminder_recipient_id)->not->toBeNull();
    Queue::assertPushed(SendCampaignMessage::class, 1);
    $care->change($a->fresh(), 'cancel');
    expect(CampaignRecipient::first()->status)->toBe('failed');
});
it('validates reminder template shape and refuses marketing templates', function () {
    $s = productivityService($this->company->id);
    $t = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'category' => 'marketing', 'status' => 'approved']);
    $this->actingAs($this->admin)->putJson('/api/v1/appointment-care/services/'.$s->uuid, ['enabled' => true, 'hours' => 24, 'templateId' => $t->id])->assertUnprocessable();
});

it('sends one rating request with five choices only on an active connected workspace', function () {
    Queue::fake();
    $this->company->forceFill(['status' => 'active', 'productivity_settings' => ['csatEnabled' => true]])->save();
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $this->conversation->update(['api_connection_id' => $connection->id]);
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sent_at' => now()]);
    $this->conversation->update(['status' => 'resolved']);
    $survey = CustomerSurvey::first();
    $outbound = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound']);
    $this->mock(CommerceMessageSender::class, function ($mock) use ($outbound) {
        $mock->shouldReceive('send')->once()->withArgs(fn ($c, $text, $buttons, $origin) => $c->id === $this->conversation->id && count($buttons) === 5 && $origin === 'customer-survey')->andReturn($outbound);
    });
    app(CustomerFeedback::class)->send($survey->id);
    app(CustomerFeedback::class)->send($survey->id);
    expect($survey->fresh()->status)->toBe('sent')->and($survey->fresh()->message_id)->toBe($outbound->id);
});
it('skips rating requests for disconnected or suspended workspaces', function () {
    Queue::fake();
    $this->company->forceFill(['status' => 'active', 'productivity_settings' => ['csatEnabled' => true]])->save();
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sent_at' => now()]);
    $this->conversation->update(['status' => 'resolved']);
    $survey = CustomerSurvey::first();
    $this->mock(CommerceMessageSender::class)->shouldNotReceive('send');
    app(CustomerFeedback::class)->send($survey->id);
    expect($survey->fresh()->status)->toBe('skipped');
    ApiConnection::factory()->connected()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $this->company->update(['status' => 'suspended']);
    $survey->update(['status' => 'queued']);
    app(CustomerFeedback::class)->send($survey->id);
    expect($survey->fresh()->status)->toBe('skipped');
});
it('rejects occupied appointment slots even for a different signed-in company', function () {
    $service = productivityService($this->company->id);
    $appointment = productivityBooking($this, $service);
    $slots = app(BookingEngine::class)->slots($service, now()->addDays(2)->timezone($service->timezone)->toDateString());
    app(BookingEngine::class)->reserve($service, ['customerName' => 'Other customer', 'phone' => '919876543211', 'startsAt' => $slots[0]['startsAt'], 'idempotencyKey' => 'occupied'], 'dashboard');
    $token = basename(parse_url(app(AppointmentCare::class)->link($appointment), PHP_URL_PATH));
    $foreign = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->actingAs($foreign)->postJson('/api/appointment/'.$token, ['action' => 'reschedule', 'startsAt' => $slots[0]['startsAt']])->assertConflict();
    expect($appointment->fresh()->starts_at->equalTo($appointment->starts_at))->toBeTrue();
});

it('previews and dispatches one approved language version per eligible destination', function () {
    Queue::fake();
    $company = $this->company->id;
    $base = WhatsappTemplate::factory()->create(['company_id' => $company, 'category' => 'marketing', 'status' => 'approved', 'language' => 'en_US', 'body' => 'Hello {{1}}', 'variables' => ['1'], 'components' => []]);
    $telugu = WhatsappTemplate::factory()->create(['api_connection_id' => $base->api_connection_id, 'company_id' => $company, 'category' => 'marketing', 'status' => 'approved', 'language' => 'te', 'body' => 'Namaskaram {{1}}', 'variables' => ['1'], 'components' => []]);
    $segment = CustomerSegment::create(['company_id' => $company, 'name' => 'All WhatsApp', 'rules' => [['field' => 'channel', 'value' => 'whatsapp']]]);
    $this->contact->forceFill(['preferred_language' => 'te'])->save();
    $duplicate = Contact::factory()->create(['company_id' => $company, 'channel' => 'whatsapp', 'phone' => $this->contact->phone, 'handle' => '919999999993']);
    $fallback = Contact::factory()->create(['company_id' => $company, 'channel' => 'whatsapp', 'phone' => '919999999994', 'handle' => '919999999994']);
    Contact::factory()->create(['company_id' => $company, 'channel' => 'whatsapp', 'phone' => '919999999995', 'handle' => '919999999995', 'marketing_opted_out_at' => now()]);
    $payload = ['name' => 'Multilingual', 'channel' => 'whatsapp', 'message' => 'Hello', 'segmentId' => $segment->uuid,
        'templateId' => $base->uuid, 'languageTemplates' => ['te' => $telugu->uuid], 'templateVariables' => ['1' => 'Customer']];
    $this->actingAs($this->admin)->postJson('/api/v1/campaigns/preflight', $payload)
        ->assertOk()->assertJsonPath('data.counts.eligible', 1)->assertJsonPath('data.counts.duplicate', 1)
        ->assertJsonPath('data.counts.missing_language', 1)->assertJsonPath('data.counts.opted_out', 1);
    $this->postJson('/api/v1/campaigns/preflight', [...$payload, 'languageFallback' => true, 'templateVariables' => []])
        ->assertOk()->assertJsonPath('data.counts.missing_values', 3);
    $this->postJson('/api/v1/campaigns/preflight', [...$payload, 'languageFallback' => true, 'excludedContacts' => [$fallback->uuid]])
        ->assertOk()->assertJsonPath('data.counts.excluded', 1);
    $this->postJson('/api/v1/campaigns', [...$payload, 'preflightEnabled' => true, 'languageFallback' => true])->assertCreated();
    $this->artisan('campaigns:dispatch')->assertSuccessful();
    expect((int) CampaignRecipient::where('contact_id', $this->contact->id)->value('selected_template_id'))->toBe($telugu->id)
        ->and((int) CampaignRecipient::where('contact_id', $fallback->id)->value('selected_template_id'))->toBe($base->id)
        ->and(CampaignRecipient::where('contact_id', $duplicate->id)->value('status'))->toBe('failed');
    Queue::assertPushed(SendCampaignMessage::class, 2);
});

it('does not send plain text when a reviewed template is deleted before dispatch', function () {
    Queue::fake();
    $base = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'category' => 'utility', 'status' => 'approved']);
    $segment = CustomerSegment::create(['company_id' => $this->company->id, 'name' => 'WhatsApp', 'rules' => [['field' => 'channel', 'value' => 'whatsapp']]]);
    Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sent_at' => now()]);
    $this->actingAs($this->admin)->postJson('/api/v1/campaigns', [
        'name' => 'Reviewed template', 'channel' => 'whatsapp', 'message' => 'Original body',
        'segmentId' => $segment->uuid, 'templateId' => $base->uuid, 'templateVariables' => ['1' => 'Customer', '2' => '123'],
        'preflightEnabled' => true,
    ])->assertCreated();
    $base->delete();
    $this->artisan('campaigns:dispatch')->assertSuccessful();
    expect(CampaignRecipient::firstOrFail()->failure_reason)->toContain('template unavailable');
    Queue::assertNotPushed(SendCampaignMessage::class);
});

it('flags a mismatched WhatsApp sending connection before scheduling', function () {
    $company = $this->company->id;
    $template = WhatsappTemplate::factory()->create(['company_id' => $company, 'category' => 'utility', 'status' => 'approved', 'body' => 'Hello', 'variables' => []]);
    $other = ApiConnection::factory()->create(['company_id' => $company, 'channel' => 'whatsapp']);
    $this->conversation->update(['channel' => 'whatsapp', 'api_connection_id' => $other->id]);
    $segment = CustomerSegment::create(['company_id' => $company, 'name' => 'All WhatsApp', 'rules' => [['field' => 'channel', 'value' => 'whatsapp']]]);
    $this->actingAs($this->admin)->postJson('/api/v1/campaigns/preflight', ['channel' => 'whatsapp', 'segmentId' => $segment->uuid, 'templateId' => $template->uuid])
        ->assertOk()->assertJsonPath('data.counts.sender_mismatch', 1)->assertJsonPath('data.counts.eligible', 0);
});

it('sends the approved template to just the explicitly confirmed test number', function () {
    $company = $this->company->id;
    $connection = ApiConnection::factory()->connected()->create([
        'company_id' => $company, 'channel' => 'whatsapp', 'phone_number_id' => '10001', 'access_token' => 'test-token',
    ]);
    $template = WhatsappTemplate::factory()->create([
        'company_id' => $company, 'api_connection_id' => $connection->id, 'status' => 'approved',
        'body' => 'Hello {{1}}', 'variables' => ['1'], 'components' => [],
    ]);
    \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*/10001/messages' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.test']]])]);
    $before = \App\Models\Campaign::count();
    $this->actingAs($this->admin)->postJson('/api/v1/campaigns/test-send', [
        'templateId' => $template->uuid, 'phone' => '919876543210', 'confirm' => true, 'variables' => ['1' => 'Tester'],
    ])->assertOk()->assertJsonPath('data.accepted', true);
    \Illuminate\Support\Facades\Http::assertSentCount(1);
    \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['to'] === '919876543210' && $request['type'] === 'template');
    expect(\App\Models\Campaign::count())->toBe($before);
});
