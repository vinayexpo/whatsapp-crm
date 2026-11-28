<?php

use App\Models\AiAssistantSetting;
use App\Models\Company;
use App\Models\PaidAdAccount;
use App\Models\PaidAdCampaign;
use App\Models\User;
use App\Services\Ads\AdsConfiguration;
use App\Services\Ads\AdsSpendGuard;
use App\Services\Ads\MetaAdsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create(['company_id' => $this->company->id]);
    $this->user->assignRole('admin');
    $this->actingAs($this->user);
    $this->account = PaidAdAccount::create(['company_id' => $this->company->id, 'name' => 'Test account', 'meta_account_id' => '12345', 'page_id' => '23456', 'instagram_id' => '34567', 'whatsapp_number' => '919876543210', 'access_token' => str_repeat('private-', 6), 'currency' => 'INR', 'verified_at' => now()]);
    $this->spec = ['accountId' => $this->account->uuid, 'name' => 'Status campaign', 'destination' => 'website', 'dailyBudget' => 50000, 'countries' => ['IN'], 'ageMin' => 18, 'ageMax' => 65, 'placements' => ['instagram', 'whatsapp'], 'positions' => ['instagram_story', 'whatsapp_status'], 'statusPolicyConfirmed' => true, 'startAt' => null, 'endAt' => now()->addDays(7)->toIso8601String(), 'headline' => 'Explore the collection', 'message' => 'Ask our team about the collection.', 'imageUrl' => 'https://example.com/image.jpg', 'websiteUrl' => 'https://example.com/shop', 'cta' => 'LEARN_MORE', 'specialCategories' => []];
    Http::swap(new Factory);
    Http::preventStrayRequests();
});

function expandedAdsFake(): void
{
    Http::fake(function ($r) {
        if ($r->method() === 'POST') {
            return Http::response(['id' => (string) random_int(100000, 999999)]);
        }
        if (str_contains($r->url(), '/advideos')) {
            return Http::response(['data' => [['id' => '999', 'title' => 'Vertical video', 'status' => ['video_status' => 'ready']]]]);
        }
        if (str_contains($r->url(), '/adspixels')) {
            return Http::response(['data' => [['id' => '888', 'name' => 'Store pixel']]]);
        }
        if (str_contains($r->url(), '/customaudiences')) {
            return Http::response(['data' => [['id' => '777', 'name' => 'Existing customers', 'subtype' => 'CUSTOM'], ['id' => '776', 'name' => 'Lookalike', 'subtype' => 'LOOKALIKE']]]);
        }
        if (str_contains($r->url(), '/leadgen_forms')) {
            return Http::response(['data' => [['id' => '666', 'name' => 'Enquiries', 'status' => 'ACTIVE', 'is_optimized_for_quality' => false]]]);
        }
        if (str_contains($r->url(), '/23456')) {
            return Http::response(['id' => '23456', 'instagram_business_account' => ['id' => '34567'], 'whatsapp_number' => '+919876543210']);
        }
        if (str_contains($r->url(), '/act_12345')) {
            return Http::response(['id' => 'act_12345', 'currency' => 'INR', 'account_status' => 1, 'user_tasks' => ['ADVERTISE']]);
        }

        return Http::response(['error' => ['code' => 100]], 400);
    });
}

it('publishes Status alongside Instagram Stories with explicit identity and adult targeting', function () {
    expandedAdsFake();
    $saved = $this->postJson('/api/v1/ads/campaigns', $this->spec)->assertOk();
    Http::assertNothingSent();
    $c = PaidAdCampaign::where('uuid', $saved->json('data.id'))->firstOrFail();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adsets') && json_decode($r['targeting'], true)['instagram_positions'] === ['story'] && json_decode($r['targeting'], true)['whatsapp_positions'] === ['status'] && json_decode($r['targeting'], true)['user_age_unknown'] === false && $r['status'] === 'PAUSED');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adcreatives') && json_decode($r['wamo_whatsapp_identity_spec'], true)['whatsapp_phone_number'] === '+919876543210');
    expect($c->fresh()->remote_status)->toBe('PAUSED');
});

it('rejects invalid Status configurations without a provider write', function (string $failure) {
    $s = $this->spec;
    match ($failure) {
        'standalone' => [$s['positions'] = ['whatsapp_status'], $s['placements'] = ['whatsapp']],'country' => $s['countries'] = ['GB'],'category' => $s['specialCategories'] = ['HOUSING'],'policy' => $s['statusPolicyConfirmed'] = false,'mismatch' => $s['placements'] = ['facebook']
    };
    $this->postJson('/api/v1/ads/campaigns', $s)->assertUnprocessable();
    Http::assertNothingSent();
    expect(PaidAdCampaign::count())->toBe(0);
})->with(['standalone', 'country', 'category', 'policy', 'mismatch']);

it('validates account-owned video assets and builds video creatives', function () {
    expandedAdsFake();
    $s = $this->spec + ['format' => 'video', 'videoId' => '999'];
    $saved = $this->postJson('/api/v1/ads/campaigns', $s)->assertOk();
    $c = PaidAdCampaign::where('uuid', $saved->json('data.id'))->firstOrFail();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adcreatives') && json_decode($r['object_story_spec'], true)['video_data']['video_id'] === '999');
    $this->postJson('/api/v1/ads/campaigns', array_replace($s, ['videoId' => '111111']))->assertUnprocessable();
});

it('builds ordered carousel cards without silently optimizing their order', function () {
    $s = $this->spec + ['format' => 'carousel', 'cards' => [['headline' => 'First', 'imageUrl' => 'https://example.com/one.jpg'], ['headline' => 'Second', 'imageUrl' => 'https://example.com/two.jpg']]];
    $this->postJson('/api/v1/ads/campaigns', $s)->assertOk();
    $payload = AdsConfiguration::creative($this->account, $s);
    expect($payload['object_story_spec']['link_data']['child_attachments'][1]['name'])->toBe('Second')->and($payload['object_story_spec']['link_data']['multi_share_optimized'])->toBeFalse();
    Http::assertNothingSent();
});

it('supports website purchase lead conversion and instant form goals with owned assets', function (string $goal) {
    expandedAdsFake();
    $s = $this->spec;
    $s['goal'] = $goal === 'form' ? 'leads' : $goal;
    $s['pixelId'] = '888';
    $s['conversionEvent'] = $goal === 'sales' ? 'PURCHASE' : 'LEAD';
    if ($goal === 'form') {
        $s['destination'] = 'leadform';
        $s['leadFormId'] = '666';
    }
    $response = $this->postJson('/api/v1/ads/campaigns', $s)->assertOk()->assertJsonPath('data.objective', $goal === 'sales' ? 'OUTCOME_SALES' : 'OUTCOME_LEADS');
    $c = PaidAdCampaign::where('uuid', $response->json('data.id'))->firstOrFail();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adsets') && $r['optimization_goal'] === ($goal === 'form' ? 'LEAD_GENERATION' : 'OFFSITE_CONVERSIONS'));
    if ($goal === 'form') {
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adcreatives') && json_decode($r['object_story_spec'], true)['link_data']['call_to_action']['value']['lead_gen_form_id'] === '666');
    }
})->with(['sales', 'leads', 'form']);

it('preserves included and excluded account audiences and rejects foreign IDs', function () {
    expandedAdsFake();
    $s = $this->spec + ['customAudienceIds' => ['777'], 'excludedAudienceIds' => ['776']];
    $this->postJson('/api/v1/ads/campaigns', $s)->assertOk();
    expect(AdsConfiguration::targeting($s)['custom_audiences'])->toBe([['id' => '777']]);
    $this->postJson('/api/v1/ads/campaigns', array_replace($s, ['customAudienceIds' => ['999999']]))->assertUnprocessable();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('protects assets reports and automation by tenant and permission', function () {
    $other = PaidAdAccount::create(['company_id' => Company::factory()->create()->id, 'name' => 'Other', 'meta_account_id' => '98765', 'page_id' => '87654', 'access_token' => str_repeat('other-', 6)]);
    $this->getJson('/api/v1/ads/accounts/'.$other->uuid.'/assets?kind=videos')->assertNotFound();
    $this->user->syncRoles(['agent']);
    $this->getJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets?kind=videos')->assertForbidden();
    Http::assertNothingSent();
});

it('requires explicit automation approval and pauses only once using provider spend', function () {
    $c = PaidAdCampaign::create(['company_id' => $this->company->id, 'paid_ad_account_id' => $this->account->id, 'name' => 'Live campaign', 'state' => 'IMPORTED', 'objective' => 'OUTCOME_TRAFFIC', 'remote_id' => '111']);
    $url = '/api/v1/ads/campaigns/'.$c->uuid.'/automation';
    $this->patchJson($url, ['enabled' => true, 'limitMinor' => 10000])->assertUnprocessable();
    $this->patchJson($url, ['enabled' => true, 'limitMinor' => 10000, 'confirm' => true])->assertOk();
    Http::assertNothingSent();
    Http::fake(function ($r) {
        if ($r->method() === 'POST') {
            return Http::response(['success' => true]);
        }if (str_contains($r->url(), '/insights')) {
            return Http::response(['data' => [['spend' => '100.01']]]);
        }

        return Http::response(['id' => '111', 'status' => 'ACTIVE']);
    });
    app(AdsSpendGuard::class)->check($c);
    app(AdsSpendGuard::class)->check($c);
    expect($c->fresh()->remote_status)->toBe('PAUSED')->and($c->fresh()->automation['enabled'])->toBeFalse();
    expect(Http::recorded(fn ($r) => $r->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['status'] === 'PAUSED');
});

it('does not pause when spend data is absent or below threshold', function () {
    $c = PaidAdCampaign::create(['company_id' => $this->company->id, 'paid_ad_account_id' => $this->account->id, 'name' => 'Campaign', 'state' => 'IMPORTED', 'objective' => 'OUTCOME_TRAFFIC', 'remote_id' => '111', 'automation' => ['enabled' => true, 'limitMinor' => 10000]]);
    Http::fake(['*' => Http::response(['data' => []])]);
    app(AdsSpendGuard::class)->check($c);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('reports configured and effective Status placements separately from performance', function () {
    $c = PaidAdCampaign::create(['company_id' => $this->company->id, 'paid_ad_account_id' => $this->account->id, 'name' => 'Campaign', 'state' => 'IMPORTED', 'objective' => 'OUTCOME_TRAFFIC', 'remote_id' => '111']);
    Http::fake(fn ($r) => Http::response(['data' => str_contains($r->url(), '/adsets') ? [['id' => '222', 'name' => 'Audience', 'targeting' => ['whatsapp_positions' => ['status'], 'effective_whatsapp_positions' => []]]] : [['publisher_platform' => 'instagram', 'platform_position' => 'story', 'spend' => '12.50', 'impressions' => '500', 'clicks' => '20']]]));
    $this->getJson('/api/v1/ads/campaigns/'.$c->uuid.'/delivery-report?period=last_30d')->assertOk()->assertJsonPath('data.adsets.0.targeting.effective_whatsapp_positions', [])->assertJsonPath('data.rows.0.publisher_platform', 'instagram');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('rejects unready videos and incompatible Status lead forms before creating provider objects', function (string $failure) {
    $s = $this->spec;
    if ($failure === 'video') {
        $s['format'] = 'video';
        $s['videoId'] = '999';
        $row = ['id' => '999', 'status' => ['video_status' => 'processing']];
    } else {
        $s['destination'] = 'leadform';
        $s['goal'] = 'leads';
        $s['leadFormId'] = '666';
        $row = ['id' => '666', 'status' => $failure === 'inactive' ? 'ARCHIVED' : 'ACTIVE', 'is_optimized_for_quality' => true];
    }
    Http::fake(['*' => Http::response(['data' => [$row]])]);
    $this->postJson('/api/v1/ads/campaigns', $s)->assertUnprocessable();
    expect(PaidAdCampaign::count())->toBe(0);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
})->with(['video', 'inactive', 'higher-intent']);

it('keeps approved Status and budget choices authoritative in AI drafts', function () {
    AiAssistantSetting::forceCreate(['company_id' => $this->company->id, 'base_url' => 'https://ai.example.test/v1', 'api_key' => 'ai-private-key', 'model' => 'configured-model']);
    $copy = ['name' => 'ai_status', 'headline' => 'Explore the collection', 'message' => 'Ask our team about the collection.', 'cta' => 'LEARN_MORE', 'ageMin' => 18, 'ageMax' => 65, 'specialCategories' => [], 'rationale' => 'Introduce the collection.', 'placements' => ['facebook'], 'dailyBudget' => 999999999];
    Http::fake(['ai.example.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($copy)]]]])]);
    $input = array_intersect_key($this->spec, array_flip(['accountId', 'destination', 'dailyBudget', 'countries', 'placements', 'positions', 'statusPolicyConfirmed', 'websiteUrl', 'imageUrl']));
    $this->postJson('/api/v1/ads/ai/draft', $input + ['brief' => 'Invite shoppers to explore our collection of cotton tote bags.', 'durationDays' => 7])->assertOk()->assertJsonPath('data.proposal.positions', ['instagram_story', 'whatsapp_status'])->assertJsonPath('data.proposal.dailyBudget', 50000);
    expect(PaidAdCampaign::count())->toBe(0);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com'));
});
