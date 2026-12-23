<?php

use App\Jobs\ImportMetaLead;
use App\Models\Company;
use App\Models\Contact;
use App\Models\FollowUpTask;
use App\Models\MetaLeadReceipt;
use App\Models\PaidAdAccount;
use App\Models\PipelineStage;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->company = Company::factory()->create();
    $this->owner = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->owner->assignRole('admin');
    PipelineStage::create(['id' => 'new-'.$this->company->id, 'company_id' => $this->company->id, 'name' => 'New', 'position' => 0, 'color' => '#000000']);
    $this->account = PaidAdAccount::create([
        'company_id' => $this->company->id, 'page_id' => '12345', 'meta_account_id' => '67890',
        'name' => 'Lead Ads', 'access_token' => str_repeat('a', 30),
    ]);
    $this->account->forceFill(['lead_settings' => [
        'enabled' => true, 'owner_id' => $this->owner->id, 'app_secret' => 'test-lead-app-secret',
        'page_token' => str_repeat('b', 30), 'verify_token' => 'test-lead-verify-token',
    ]])->save();
    $this->callback = '/api/webhooks/meta-leads/'.$this->account->uuid;
});

function leadIntakePayload(string $page): string
{
    return json_encode(['object' => 'page', 'entry' => [['id' => $page, 'changes' => [[
        'field' => 'leadgen', 'value' => ['page_id' => $page, 'form_id' => '15001', 'leadgen_id' => '19001'],
    ]]]]], JSON_THROW_ON_ERROR);
}

it('validates the Meta verification token and rejects forged or unrelated Page deliveries', function () {
    Queue::fake();
    $query = '?hub.mode=subscribe&hub.challenge=123&hub.verify_token=';
    $this->get($this->callback.$query.'wrong')->assertForbidden();
    $this->get($this->callback.$query.'test-lead-verify-token')->assertOk()->assertSeeText('123');
    $body = leadIntakePayload('12345');
    $this->call('POST', $this->callback, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertUnauthorized();
    $body = leadIntakePayload('76543');
    $this->call('POST', $this->callback, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-lead-app-secret'),
    ], $body)->assertNoContent();
    Queue::assertNothingPushed();
    expect(MetaLeadReceipt::count())->toBe(0);
});

it('imports a signed lead once without granting marketing consent', function () {
    Queue::fake();
    Http::fake(['graph.facebook.com/*/19001?*' => Http::response([
        'id' => '19001', 'form_id' => '15001',
        'field_data' => [['name' => 'full_name', 'values' => ['Test Lead']], ['name' => 'phone_number', 'values' => ['+91 98765 43212']]],
    ])]);
    $body = leadIntakePayload('12345');
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-lead-app-secret')];
    $this->call('POST', $this->callback, [], [], [], $headers, $body)->assertNoContent();
    $receipt = MetaLeadReceipt::sole();
    Queue::assertPushed(ImportMetaLead::class);
    $job = new ImportMetaLead($receipt->id);
    app()->call($job->handle(...));
    $this->call('POST', $this->callback, [], [], [], $headers, $body)->assertNoContent();
    app()->call($job->handle(...));
    $contact = Contact::where('company_id', $this->company->id)->where('handle', '919876543212')->sole();
    expect($contact->marketing_consented_at)->toBeNull();
    expect($receipt->fresh()->status)->toBe('imported');
    expect(FollowUpTask::where('contact_id', $contact->id)->sole()->owner_id)->toBe($this->owner->id);
    expect(MetaLeadReceipt::count())->toBe(1);
    Http::assertSentCount(1);
});

it('keeps Page credentials out of responses and rejects cross-company settings access', function () {
    $url = '/api/v1/ads/accounts/'.$this->account->uuid.'/lead-intake';
    $response = $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.enabled', true);
    expect($response->getContent())->not->toContain('test-lead-app-secret')->not->toContain(str_repeat('b', 30));
    $other = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $other->assignRole('admin');
    $this->actingAs($other)->getJson($url)->assertNotFound();
});

it('groups lead outcomes under their Meta source', function () {
    MetaLeadReceipt::create([
        'company_id' => $this->company->id, 'paid_ad_account_id' => $this->account->id,
        'page_id' => '12345', 'form_id' => '15001', 'lead_id' => '19001',
        'meta_ad_id' => '10000', 'meta_campaign_id' => '20000', 'status' => 'imported', 'assigned_at' => now(),
    ]);
    $this->actingAs($this->owner)->getJson('/api/v1/ads/accounts/'.$this->account->uuid.'/lead-intake')
        ->assertOk()->assertJsonPath('data.attribution.0.campaign', '20000')
        ->assertJsonPath('data.attribution.0.received', 1)->assertJsonPath('data.attribution.0.assigned', 1);
});
