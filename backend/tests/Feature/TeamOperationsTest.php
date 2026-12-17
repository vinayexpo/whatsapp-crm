<?php

use App\Jobs\SendCampaignMessage;
use App\Models\ApiConnection;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DripSequence;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\Flows\NativeFlowForms;
use App\Services\Messaging\DripEngine;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\MessagingDriverResolver;
use App\Services\Messaging\TeamOperations;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, PipelineStagesSeeder::class]);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->admin->assignRole('admin');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone' => '919876543210', 'handle' => '919876543210']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'assigned_to' => null]);
});

it('suppresses queued marketing for STOP and only resubscribes on an explicit START', function () {
    $other = Contact::factory()->create(['company_id' => Company::factory()->create()->id, 'phone' => $this->contact->phone]);
    app(MarketingConsent::class)->receive($this->conversation, ' STOP! ');
    expect($this->contact->fresh()->marketing_opted_out_at)->not->toBeNull()->and($other->fresh()->marketing_opted_out_at)->toBeNull();
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'category' => 'marketing', 'status' => 'approved']);
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'active', 'whatsapp_template_id' => $template->id]);
    $recipient = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'status' => 'pending', 'idempotency_key' => 'stop-test']);
    (new SendCampaignMessage($recipient->id))->handle(app(MessagingDriverResolver::class));
    expect($recipient->fresh()->status)->toBe('failed')->and(Message::count())->toBe(0);
    app(MarketingConsent::class)->receive($this->conversation->fresh(), 'hello');
    expect($this->contact->fresh()->marketing_opted_out_at)->not->toBeNull();
    app(MarketingConsent::class)->receive($this->conversation->fresh(), 'START');
    expect($this->contact->fresh()->marketing_opted_out_at)->toBeNull()->and($this->contact->fresh()->marketing_consented_at)->not->toBeNull();
});

it('round robins eligible company agents and preserves an existing assignment', function () {
    $agents = User::factory()->count(2)->create(['company_id' => $this->company->id, 'status' => 'active']);
    $agents->each(fn ($a) => $a->assignRole('agent'));
    $this->company->support_settings = ['routing' => 'round-robin', 'agents' => $agents->pluck('uuid')->all()];
    $this->company->save();
    $operations = app(TeamOperations::class);
    $operations->route($this->conversation);
    $next = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'assigned_to' => null]);
    $operations->route($next);
    expect($this->conversation->fresh()->assigned_to)->toBe($agents[0]->id)->and($next->fresh()->assigned_to)->toBe($agents[1]->id);
    $operations->route($this->conversation);
    expect($this->conversation->fresh()->assigned_to)->toBe($agents[0]->id);
});

it('preserves a marketing opt-out when a deleted contact is imported again', function () {
    app(MarketingConsent::class)->receive($this->conversation, 'STOP');
    $this->contact->delete();
    $replacement = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'phone' => $this->contact->phone, 'handle' => $this->contact->handle]);
    expect(app(MarketingConsent::class)->suppressed($replacement))->toBeTrue();
    $this->contact->restore();
    app(MarketingConsent::class)->receive($this->conversation->fresh(), 'START');
    expect(app(MarketingConsent::class)->suppressed($replacement->fresh()))->toBeFalse();
});

it('uses company business hours and holidays', function () {
    $this->travelTo(now()->parse('2026-12-17 06:00:00', 'UTC'));
    $settings = app(TeamOperations::class)->settings($this->company->id);
    $settings['hours'] = ['4' => ['open' => '09:00', 'close' => '18:00']];
    expect(app(TeamOperations::class)->isOpen($settings))->toBeTrue();
    $settings['holidays'] = ['2026-12-17'];
    expect(app(TeamOperations::class)->isOpen($settings))->toBeFalse();
});

it('validates and saves routing pools, business hours and pacing through the API', function () {
    $settings = app(TeamOperations::class)->settings($this->company->id);
    $settings['hours'] = ['1' => ['open' => '09:00', 'close' => '18:00']];
    $this->actingAs($this->admin)->putJson('/api/v1/team-operations', $settings)->assertOk();
    $this->getJson('/api/v1/team-operations')->assertOk()->assertJsonPath('data.settings.hours.1.open', '09:00');
    $settings['messagesPerMinute'] = 0;
    $this->putJson('/api/v1/team-operations', $settings)->assertUnprocessable();
});

it('uses least-busy routing and a matching city rule without selecting another company', function () {
    $busy = User::factory()->create(['company_id' => $this->company->id]);
    $free = User::factory()->create(['company_id' => $this->company->id]);
    $busy->assignRole('agent');
    $free->assignRole('agent');
    Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'assigned_to' => $busy->id, 'status' => 'open']);
    $this->contact->update(['location' => 'Chennai']);
    $this->company->support_settings = ['routing' => 'least-busy', 'agents' => [$busy->uuid], 'rules' => [['field' => 'location', 'value' => 'Chennai', 'agents' => [$busy->uuid, $free->uuid]]]];
    $this->company->save();
    app(TeamOperations::class)->route($this->conversation);
    expect($this->conversation->fresh()->assigned_to)->toBe($free->id);
});

it('keeps notes private and blocks cross-company collaboration and mentions', function () {
    $this->actingAs($this->admin)->postJson('/api/v1/conversations/'.$this->conversation->uuid.'/notes', ['body' => 'Private follow-up'])->assertCreated();
    expect(DB::table('conversation_notes')->count())->toBe(1)->and(Message::count())->toBe(0);
    $this->getJson('/api/v1/conversations/'.$this->conversation->uuid.'/collaboration')->assertOk()->assertJsonPath('data.notes.0.body', 'Private follow-up');
    $other = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $other->assignRole('admin');
    $this->postJson('/api/v1/conversations/'.$this->conversation->uuid.'/notes', ['body' => 'Mention', 'mentions' => [$other->uuid]])->assertUnprocessable();
    $this->actingAs($other)->getJson('/api/v1/conversations/'.$this->conversation->uuid.'/collaboration')->assertNotFound();
});

it('expires colleague activity and never returns the current user as a collaborator', function () {
    $path = '/api/v1/conversations/'.$this->conversation->uuid;
    $this->actingAs($this->admin)->postJson($path.'/presence', ['typing' => true])->assertNoContent();
    $this->getJson($path.'/collaboration')->assertJsonCount(0, 'data.presence');
    expect((bool) DB::table('conversation_presence')->value('typing'))->toBeTrue();
    $colleague = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $colleague->assignRole('admin');
    $this->actingAs($colleague)->getJson($path.'/collaboration')->assertJsonCount(1, 'data.presence');
    $this->travel(20)->seconds();
    $this->getJson($path.'/collaboration')->assertJsonCount(0, 'data.presence');
});

it('requires marketing consent and stops a queued drip step on reply', function () {
    Queue::fake();
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $this->conversation->update(['api_connection_id' => $connection->id]);
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'api_connection_id' => $connection->id, 'status' => 'approved']);
    $sequence = DripSequence::create(['company_id' => $this->company->id, 'name' => 'Welcome', 'status' => 'active', 'steps' => [['delayMinutes' => 1, 'templateId' => $template->uuid]]]);
    $path = '/api/v1/drip-sequences/'.$sequence->uuid.'/enrollments';
    $this->actingAs($this->admin)->postJson($path, ['conversationId' => $this->conversation->uuid, 'consentConfirmed' => false])->assertUnprocessable();
    $this->postJson($path, ['conversationId' => $this->conversation->uuid, 'consentConfirmed' => true])->assertCreated();
    $this->postJson($path, ['conversationId' => $this->conversation->uuid, 'consentConfirmed' => true])->assertCreated();
    expect(DB::table('drip_enrollments')->count())->toBe(1);
    $this->travel(2)->minutes();
    app(DripEngine::class)->tick();
    $row = DB::table('drip_enrollments')->first();
    expect($row->campaign_recipient_id)->not->toBeNull();
    $message = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sent_at' => now()]);
    app(DripEngine::class)->inbound($this->conversation, $message, false);
    (new SendCampaignMessage($row->campaign_recipient_id))->handle(app(MessagingDriverResolver::class));
    expect(CampaignRecipient::find($row->campaign_recipient_id)->status)->toBe('failed')->and(DB::table('drip_enrollments')->value('stop_reason'))->toBe('customer-replied');
});

it('compiles multi-screen native forms carrying earlier answers to completion', function () {
    $json = app(NativeFlowForms::class)->compile([
        ['title' => 'Contact', 'fields' => [['name' => 'email', 'label' => 'Email', 'type' => 'TextInput', 'required' => true]]],
        ['title' => 'Appointment', 'fields' => [['name' => 'date', 'label' => 'Date', 'type' => 'DatePicker', 'required' => true]]],
    ]);
    expect($json['screens'][0]['layout']['children'][0]['children'][1]['on-click-action']['next']['name'])->toBe('SCREEN_1');
    $last = $json['screens'][1]['layout']['children'][0]['children'][1]['on-click-action'];
    expect($last['name'])->toBe('complete')->and($last['payload']['email'])->toBe('${data.email}')->and($last['payload']['date'])->toBe('${form.date}');
});
