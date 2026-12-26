<?php

use App\Models\ApiConnection;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PhonebookFolder;
use App\Models\User;
use App\Models\WhatsappTemplate;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(\Database\Seeders\PipelineStagesSeeder::class);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id]);
    $this->admin->assignRole('admin');
    $this->actingAs($this->admin);
});

it('keeps campaign cohorts, sender filtering and comparison on the same recipient data', function () {
    $sender = ApiConnection::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $other = ApiConnection::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $first = Campaign::factory()->create(['company_id' => $this->company->id, 'created_at' => '2026-12-20 12:00:00', 'channel' => 'whatsapp', 'recipient_count' => 2]);
    $second = Campaign::factory()->create(['company_id' => $this->company->id, 'created_at' => '2026-12-21 12:00:00', 'channel' => 'whatsapp', 'recipient_count' => 3]);
    $foreign = Campaign::factory()->create(['company_id' => Company::factory()->create()->id, 'created_at' => '2026-12-20 12:00:00', 'channel' => 'whatsapp', 'recipient_count' => 20]);
    $contact = Contact::factory()->create(['company_id' => $this->company->id]);
    CampaignRecipient::factory()->create(['campaign_id' => $first->id, 'contact_id' => $contact->id, 'api_connection_id' => $sender->id,
        'status' => 'failed', 'sent_at' => now()]);
    CampaignRecipient::factory()->create(['campaign_id' => $first->id, 'contact_id' => Contact::factory()->create(['company_id' => $this->company->id])->id, 'api_connection_id' => $other->id,
        'status' => 'replied', 'sent_at' => now(), 'delivered_at' => now(), 'read_at' => now(), 'replied_at' => now()]);
    CampaignRecipient::factory()->create(['campaign_id' => $second->id, 'contact_id' => $contact->id, 'api_connection_id' => $other->id, 'status' => 'pending']);
    $route = '/api/v1/campaigns/workspace?from=2026-12-20&to=2026-12-21';

    $this->getJson($route.'&day=2026-12-20&compare[]='.$second->uuid.'&compare[]='.$foreign->uuid)
        ->assertOk()->assertJsonPath('data.totals.campaigns', 2)->assertJsonPath('data.totals.audience', 5)
        ->assertJsonPath('data.totals.sent', 2)->assertJsonPath('data.totals.failed', 1)->assertJsonPath('data.totals.read', 1)
        ->assertJsonPath('data.trend.0.date', '2026-12-20')->assertJsonPath('data.trend.0.replied', 1)
        ->assertJsonCount(1, 'data.campaigns')->assertJsonPath('data.campaigns.0.id', $first->uuid)
        ->assertJsonCount(1, 'data.compared')->assertJsonPath('data.compared.0.id', $second->uuid);
    $this->getJson($route.'&sender='.$sender->uuid)->assertOk()
        ->assertJsonFragment(['id' => $sender->uuid, 'label' => $sender->label, 'identifier' => $sender->identifier])
        ->assertJsonPath('data.totals.campaigns', 1)->assertJsonPath('data.totals.audience', 2)
        ->assertJsonPath('data.totals.delivered', 1);
    $this->getJson($route.'&campaignSearch='.urlencode($second->name).'&campaign='.$first->uuid)
        ->assertOk()->assertJsonCount(2, 'data.choices')
        ->assertJsonPath('data.choices.0.id', $first->uuid)->assertJsonPath('data.choices.1.id', $second->uuid)
        ->assertJsonPath('data.totals.campaigns', 1)->assertJsonPath('data.totals.audience', 2)
        ->assertJsonCount(1, 'data.trend')->assertJsonCount(1, 'data.campaigns')
        ->assertJsonPath('data.campaigns.0.id', $first->uuid);
});

it('scopes failed detail and recovery to the chosen campaign and workspace', function () {
    $first = Campaign::factory()->create(['company_id' => $this->company->id, 'status' => 'completed']);
    $second = Campaign::factory()->create(['company_id' => $this->company->id]);
    $foreign = Campaign::factory()->create(['company_id' => Company::factory()->create()->id]);
    $contact = Contact::factory()->create(['company_id' => $this->company->id, 'marketing_opted_out_at' => null]);
    foreach ([$first, $second] as $campaign) {
        CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id,
            'status' => 'failed', 'failure_kind' => 'transient', 'failure_reason' => 'Meta error 130429']);
    }
    $this->getJson('/api/v1/campaigns/'.$first->uuid.'/workspace-recipients?status=failed')->assertOk()
        ->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.recovery.providerCode', 130429)
        ->assertJsonPath('data.rows.0.recovery.retryable', true);
    $this->getJson('/api/v1/operations/failures?campaign='.$first->uuid)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/campaigns/'.$foreign->uuid.'/workspace-recipients')->assertNotFound();
});

it('runs preflight on a saved audience and exposes approved test settings without sending', function () {
    $folder = PhonebookFolder::create(['name' => 'Birthday list']);
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'status' => 'approved', 'variables' => ['1'], 'body' => 'Hello {{1}}', 'components' => []]);
    $campaign = Campaign::factory()->create(['company_id' => $this->company->id, 'phonebook_folder_id' => $folder->id,
        'channel' => 'whatsapp', 'whatsapp_template_id' => $template->id, 'template_variables' => ['1' => 'Customer']]);
    $contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'handle' => '919876543210', 'marketing_opted_out_at' => null]);
    $folder->contacts()->attach($contact);
    $this->getJson('/api/v1/campaigns/'.$campaign->uuid.'/saved-preflight')->assertOk()->assertJsonPath('data.counts.eligible', 1);
    $this->getJson('/api/v1/campaigns/'.$campaign->uuid.'/workspace-recipients')->assertOk()
        ->assertJsonPath('data.test.templateId', $template->uuid)->assertJsonPath('data.test.variables.1', 'Customer');
    expect($campaign->recipients()->count())->toBe(0);
});
