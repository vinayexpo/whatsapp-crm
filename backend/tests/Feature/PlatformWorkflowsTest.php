<?php

use App\Jobs\EvaluateAutomationFlows;
use App\Jobs\GenerateAutomationReply;
use App\Jobs\SendCampaignMessage;
use App\Models\AiAssistantSetting;
use App\Models\ApiConnection;
use App\Models\AutomationFlow;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\CommerceCart;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DripSequence;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappFlow;
use App\Models\WhatsappTemplate;
use App\Services\Ai\OpenAiCompletionClient;
use App\Services\ChatFlow\ChatMenuFlowEngine;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Messaging\DripEngine;
use App\Services\Messaging\MessagingDriverResolver;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, PipelineStagesSeeder::class]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Queue::fake();
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id]);
    $this->admin->assignRole('admin');
    $this->connection = ApiConnection::factory()->connected()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'access_token' => 'test-token', 'phone_number_id' => '12345', 'waba_id' => '67890']);
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone' => '919876543210', 'handle' => '919876543210']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'api_connection_id' => $this->connection->id, 'channel' => 'whatsapp']);
    $this->inbound = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'text' => 'pricing please', 'sent_at' => now()]);
});

it('evaluates conditions, isolates companies and really submits an automated reply', function () {
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => 'wamid.automation']]])]);
    $own = AutomationFlow::factory()->create(['company_id' => $this->company->id, 'status' => 'active', 'trigger' => ['type' => 'new-message'],
        'conditions' => [['field' => 'messageContains', 'operator' => 'contains', 'value' => 'pricing']], 'actions' => [['type' => 'send-message', 'value' => 'Our pricing']]]);
    $wrong = AutomationFlow::factory()->create(['company_id' => Company::factory()->create()->id, 'status' => 'active', 'trigger' => ['type' => 'new-message'], 'actions' => [['type' => 'send-message', 'value' => 'Wrong company']]]);
    $blocked = AutomationFlow::factory()->create(['company_id' => $this->company->id, 'status' => 'active', 'trigger' => ['type' => 'new-message'], 'conditions' => [['field' => 'tag', 'value' => 'VIP']], 'actions' => [['type' => 'send-message', 'value' => 'VIP only']]]);
    (new EvaluateAutomationFlows($this->conversation->id, $this->inbound->id, false))->handle();
    Http::assertSentCount(1);
    expect($own->fresh()->triggered_count)->toBe(1)->and($wrong->fresh()->triggered_count)->toBe(0)->and($blocked->fresh()->triggered_count)->toBe(0)
        ->and(Message::where('external_message_id', 'wamid.automation')->value('text'))->toBe('Our pricing');
});

it('sends a published native Flow as a real interactive message', function () {
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => 'wamid.form']]])]);
    $flow = WhatsappFlow::factory()->create(['company_id' => $this->company->id, 'api_connection_id' => $this->connection->id, 'status' => 'published', 'definition' => [['title' => 'Lead']]]);
    AutomationFlow::factory()->create(['company_id' => $this->company->id, 'status' => 'active', 'trigger' => ['type' => 'new-message'], 'conditions' => [], 'actions' => [['type' => 'send-whatsapp-flow', 'value' => $flow->uuid]]]);
    (new EvaluateAutomationFlows($this->conversation->id, $this->inbound->id, false))->handle();
    Http::assertSent(fn ($r) => $r['type'] === 'interactive' && $r['interactive']['action']['parameters']['flow_action_payload']['screen'] === 'SCREEN_0');
    expect(Message::where('external_message_id', 'wamid.form')->exists())->toBeTrue();
});

it('retries an explicit rate rejection and reports a successful retry honestly', function () {
    Http::fake(['*/messages' => Http::sequence()->push(['error' => ['code' => 130429, 'message' => 'Rate limit']], 429)->push(['messages' => [['id' => 'wamid.retried']]])]);
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'status' => 'active']);
    $recipient = CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'pending']);
    $job = new SendCampaignMessage($recipient->id);
    expect(fn () => $job->handle(app(MessagingDriverResolver::class)))->toThrow(RequestException::class);
    expect($recipient->fresh()->status)->toBe('pending');
    $job->handle(app(MessagingDriverResolver::class));
    expect($recipient->fresh()->status)->toBe('sent')->and($recipient->fresh()->failure_reason)->toBeNull();
});

it('does not retry ambiguous transport failures', function () {
    Http::fake(['*/messages' => Http::failedConnection()]);
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'status' => 'active']);
    $recipient = CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'pending']);
    $job = new SendCampaignMessage($recipient->id);
    $job->handle(app(MessagingDriverResolver::class));
    $job->handle(app(MessagingDriverResolver::class));
    expect($recipient->fresh()->status)->toBe('failed')->and(Message::where('direction', 'outbound')->count())->toBe(1);
});

it('stops a delayed step after a converted external cart', function () {
    $this->contact->forceFill(['marketing_consented_at' => now()])->save();
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'api_connection_id' => $this->connection->id, 'status' => 'approved']);
    $sequence = DripSequence::create(['company_id' => $this->company->id, 'name' => 'Sequence', 'status' => 'active', 'steps' => [['delayMinutes' => 1, 'templateId' => $template->uuid]]]);
    app(DripEngine::class)->enroll($sequence, $this->conversation);
    $this->travel(2)->minutes();
    CommerceCart::create(['company_id' => $this->company->id, 'external_id' => 'converted-1', 'phone' => '+'.ltrim($this->contact->phone ?: $this->contact->handle, '+'), 'source' => 'custom', 'items' => [], 'total' => 100, 'currency' => 'INR', 'status' => 'converted', 'activity_at' => now(), 'converted_at' => now()]);
    app(DripEngine::class)->tick();
    expect(DB::table('drip_enrollments')->value('stop_reason'))->toBe('purchased')->and(CampaignRecipient::count())->toBe(0);
});

it('creates and validates a native form draft and refuses cross-company access', function () {
    Http::fake(['*/67890/flows' => Http::response(['id' => '999']), '*/999' => Http::response(['success' => true]), '*/999/assets' => Http::response(['success' => true, 'validation_errors' => []])]);
    $payload = ['name' => 'Lead capture', 'screens' => [['title' => 'Contact', 'fields' => [['name' => 'full_name', 'label' => 'Name', 'type' => 'TextInput', 'required' => true]]]]];
    $this->actingAs($this->admin)->postJson('/api/v1/api-connections/'.$this->connection->uuid.'/native-forms', $payload)->assertCreated()->assertJsonPath('data.status', 'draft');
    $other = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $other->assignRole('admin');
    $this->actingAs($other)->postJson('/api/v1/api-connections/'.$this->connection->uuid.'/native-forms', $payload)->assertNotFound();
});

it('completes embedded signup only after account verification and webhook subscription', function () {
    config(['services.meta.app_id' => 'app', 'services.meta.app_secret' => 'test-only-app-secret']);
    Http::fake(['*/oauth/access_token*' => Http::response(['access_token' => 'test-signup-token']), '*/67890/phone_numbers*' => Http::response(['data' => [['id' => '54321', 'verified_name' => 'New number']]]), '*/67890/subscribed_apps' => Http::response(['success' => true])]);
    $this->actingAs($this->admin)->postJson('/api/v1/api-connections/embedded-signup', ['code' => 'test-code', 'wabaId' => '67890', 'phoneNumberId' => '54321', 'coexistence' => true])->assertCreated();
    $connection = ApiConnection::where('phone_number_id', '54321')->firstOrFail();
    expect($connection->company_id)->toBe($this->company->id)->and($connection->app_secret)->toBe('test-only-app-secret');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/subscribed_apps'));
});

it('generates an AI automation reply using only the current company provider and really sends it', function () {
    $settings = new AiAssistantSetting(['base_url' => 'https://ai.example.test/v1', 'api_key' => 'test-ai-token', 'model' => 'test-model']);
    $settings->company_id = $this->company->id;
    $settings->save();
    Http::fake(['ai.example.test/*' => Http::response(['choices' => [['message' => ['content' => 'Our team can help with pricing.']]]]), '*/messages' => Http::response(['messages' => [['id' => 'wamid.ai-automation']]])]);
    $flow = AutomationFlow::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $job = new GenerateAutomationReply($this->conversation->id, $this->inbound->id, $flow->id, 'Offer help with pricing.');
    $job->handle(app(OpenAiCompletionClient::class), app(CommerceMessageSender::class));
    expect(Message::where('external_message_id', 'wamid.ai-automation')->value('text'))->toBe('Our team can help with pricing.');
    $job->handle(app(OpenAiCompletionClient::class), app(CommerceMessageSender::class));
    Http::assertSentCount(2);
});

it('routes an if-else node to a real message and rejects automatic condition cycles', function () {
    $nodes = [
        ['id' => 'check', 'type' => 'condition', 'message' => 'Condition', 'condition' => ['field' => 'location', 'value' => 'Chennai'], 'buttons' => [['id' => 'yes', 'label' => 'Yes', 'nextNodeId' => 'yes-message'], ['id' => 'no', 'label' => 'No', 'nextNodeId' => 'no-message']]],
        ['id' => 'yes-message', 'type' => 'content', 'message' => 'Welcome to Chennai', 'buttons' => []],
        ['id' => 'no-message', 'type' => 'content', 'message' => 'Welcome', 'buttons' => []],
    ];
    $payload = ['name' => 'City routing', 'channel' => 'whatsapp', 'status' => 'active', 'triggerKeyword' => 'city', 'entryNodeId' => 'check', 'nodes' => $nodes];
    $this->actingAs($this->admin)->postJson('/api/v1/chat-menu-flows', $payload)->assertCreated();
    $this->contact->update(['location' => 'Chennai']);
    $this->inbound->update(['text' => 'city']);
    Http::fake(['*/messages' => Http::response(['messages' => [['id' => 'wamid.branch']]])]);
    app(ChatMenuFlowEngine::class)->handle($this->conversation->fresh(), $this->inbound);
    expect(Message::where('external_message_id', 'wamid.branch')->value('text'))->toBe('Welcome to Chennai');
    $payload['nodes'][0]['buttons'][0]['nextNodeId'] = 'check';
    $this->postJson('/api/v1/chat-menu-flows', $payload)->assertUnprocessable();
});
