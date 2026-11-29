<?php

use App\Jobs\PublishAdHierarchy;
use App\Models\AiAssistantSetting;
use App\Models\Company;
use App\Models\PaidAdAccount;
use App\Models\PaidAdCampaign;
use App\Models\PaidAdOperation;
use App\Models\User;
use App\Services\Ads\AdsConfiguration;
use App\Services\Ads\MetaAdsClient;
use App\Services\Ads\MetaAdsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create(['company_id' => $this->company->id]);
    $this->user->assignRole('admin');
    $this->actingAs($this->user);
    $this->account = PaidAdAccount::create(['company_id' => $this->company->id, 'name' => 'Test', 'meta_account_id' => '12345', 'page_id' => '23456', 'instagram_id' => '34567', 'access_token' => str_repeat('private', 8), 'currency' => 'INR', 'verified_at' => now()]);
    $this->spec = ['accountId' => $this->account->uuid, 'name' => 'Campaign', 'destination' => 'website', 'dailyBudget' => 50000, 'countries' => ['IN'], 'ageMin' => 18, 'ageMax' => 65, 'placements' => ['facebook'], 'startAt' => null, 'endAt' => now()->addDays(7)->toIso8601String(), 'headline' => 'Explore', 'message' => 'Explore our products', 'imageUrl' => 'https://example.com/image.jpg', 'websiteUrl' => 'https://example.com', 'cta' => 'LEARN_MORE', 'specialCategories' => []];
    Http::swap(new Factory);
    Http::preventStrayRequests();
});

function parityFake(bool $status = false): void
{
    Http::fake(function ($r) use ($status) {
        if ($r->method() === 'POST') {
            return Http::response(['id' => (string) random_int(100000, 999999)]);
        }
        $p = parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($p, '/advertisable_applications')) {
            return Http::response(['data' => [['id' => '777', 'name' => 'App']]]);
        }
        if (str_ends_with($p, '/owned_product_catalogs')) {
            return Http::response(['data' => [['id' => '555', 'name' => 'Catalog']]]);
        }
        if (str_ends_with($p, '/client_product_catalogs')) {
            return Http::response(['data' => []]);
        }
        if (str_ends_with($p, '/product_sets')) {
            return Http::response(['data' => [['id' => '444', 'name' => 'Set']]]);
        }
        if (str_ends_with($p, '/adspixels')) {
            return Http::response(['data' => [['id' => '888', 'name' => 'Pixel']]]);
        }
        if (str_ends_with($p, '/customaudiences')) {
            return Http::response(['data' => [['id' => '999', 'name' => 'Audience']]]);
        }
        if (str_ends_with($p, '/adsets')) {
            return Http::response(['data' => [['id' => '101', 'targeting' => ['publisher_platforms' => $status ? ['whatsapp', 'instagram'] : ['facebook']]], ['id' => '102', 'targeting' => ['publisher_platforms' => ['facebook']]]]]);
        }
        if (str_ends_with($p, '/act_12345')) {
            return Http::response(['id' => 'act_12345', 'account_status' => 1, 'currency' => 'INR', 'user_tasks' => ['ADVERTISE'], 'business' => ['id' => '333']]);
        }
        if (str_ends_with($p, '/23456')) {
            return Http::response(['id' => '23456', 'instagram_business_account' => ['id' => '34567'], 'access_token' => 'private-page-token']);
        }

        return Http::response(['id' => basename($p), 'status' => 'PAUSED']);
    });
}

function parityCampaign($test): PaidAdCampaign
{
    return PaidAdCampaign::create(['company_id' => $test->company->id, 'paid_ad_account_id' => $test->account->id, 'name' => 'Paused campaign', 'objective' => 'OUTCOME_TRAFFIC', 'state' => 'PUBLISHED', 'remote_id' => '700', 'specification' => $test->spec]);
}

function parityStudy($test): array
{
    $c = parityCampaign($test);

    return ['requestKey' => (string) Str::uuid(), 'name' => 'Audience test', 'campaignId' => $c->uuid, 'variable' => 'audience', 'startAt' => now()->addDay()->toIso8601String(), 'endAt' => now()->addDays(8)->toIso8601String(), 'cells' => [['name' => 'A', 'adsetId' => '101', 'percentage' => 50], ['name' => 'B', 'adsetId' => '102', 'percentage' => 50]]];
}

it('creates multiple paused ad sets in separate durable steps and never repeats successful work', function () {
    parityFake();
    Queue::fake();
    $child = array_intersect_key($this->spec, array_flip(['name', 'dailyBudget', 'countries', 'ageMin', 'ageMax', 'placements', 'headline', 'message', 'imageUrl']));
    $child['dailyBudget'] = 25000;
    $s = $this->spec + ['additionalAdSets' => [$child]];
    $id = $this->postJson('/api/v1/ads/campaigns', $s)->assertOk()->json('data.id');
    $c = PaidAdCampaign::where('uuid', $id)->firstOrFail();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Queue::assertPushed(PublishAdHierarchy::class);
    $job = new PublishAdHierarchy($c->id, $this->company->id);
    for ($i = 0; $i < 9; $i++) {
        $job->handle(app(MetaAdsClient::class));
    }
    expect($c->fresh()->state)->toBe('PUBLISHED')->and($c->fresh()->published_objects)->toHaveCount(2);
    Http::assertSentCount(9); // 2 verify reads plus exactly 7 creates.
    $job->handle(app(MetaAdsClient::class));
    Http::assertSentCount(9);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && ($r['status'] ?? null) === 'ACTIVE');
    $copy = $this->postJson('/api/v1/ads/campaigns/'.$c->uuid.'/duplicate')->assertOk();
    expect(PaidAdCampaign::where('uuid', $copy->json('data.id'))->first()->published_objects)->toBeNull();
});

it('validates every child and prevents campaign goal overrides', function (string $failure) {
    $child = array_intersect_key($this->spec, array_flip(['name', 'dailyBudget', 'countries', 'ageMin', 'ageMax', 'placements', 'headline', 'message', 'imageUrl']));
    match ($failure) {
        'budget' => $child['dailyBudget'] = 0,'ages' => [$child['ageMin'] = 40, $child['ageMax'] = 20],'override' => $child['destination'] = 'app'
    };
    $this->postJson('/api/v1/ads/campaigns', $this->spec + ['additionalAdSets' => [$child]])->assertUnprocessable();
    Http::assertNothingSent();
})->with(['budget', 'ages', 'override']);

it('publishes app promotion with platform targeting store destination and install tracking', function (string $platform) {
    parityFake();
    $s = array_replace($this->spec, ['destination' => 'app', 'goal' => 'app_promotion', 'appId' => '777', 'appPlatform' => $platform, 'storeUrl' => $platform === 'IOS' ? 'https://apps.apple.com/in/app/example/id123' : 'https://play.google.com/store/apps/details?id=com.example']);
    $id = $this->postJson('/api/v1/ads/campaigns', $s)->assertOk()->assertJsonPath('data.objective', 'OUTCOME_APP_PROMOTION')->json('data.id');
    $c = PaidAdCampaign::where('uuid', $id)->first();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adsets') && $r['destination_type'] === 'APP' && json_decode($r['targeting'], true)['user_os'] === [$platform]);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/ads') && json_decode($r['tracking_specs'], true)[0]['application'] === ['777']);
    if ($platform === 'IOS') {
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/campaigns') && $r['is_skadnetwork_attribution']);
    }
})->with(['ANDROID', 'IOS']);

it('rejects an inaccessible app and unofficial store host', function () {
    parityFake();
    $s = array_replace($this->spec, ['destination' => 'app', 'goal' => 'app_promotion', 'appId' => '111', 'appPlatform' => 'ANDROID', 'storeUrl' => 'https://play.google.com/store/apps/details?id=x']);
    $this->postJson('/api/v1/ads/campaigns', $s)->assertUnprocessable();
    $s['appId'] = '777';
    $s['storeUrl'] = 'https://play.google.com.evil.example/x';
    $this->postJson('/api/v1/ads/campaigns', $s)->assertUnprocessable();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('builds catalog campaigns with account business catalogs product set ownership and dynamic templates', function () {
    parityFake();
    $s = array_replace($this->spec, ['destination' => 'catalog', 'goal' => 'sales', 'catalogId' => '555', 'productSetId' => '444', 'pixelId' => '888']);
    $id = $this->postJson('/api/v1/ads/campaigns', $s)->assertOk()->json('data.id');
    $c = PaidAdCampaign::where('uuid', $id)->first();
    $c->update(['state' => 'QUEUED']);
    app(MetaAdsService::class)->publish($c);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/campaigns') && json_decode($r['promoted_object'], true)['product_catalog_id'] === '555');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adcreatives') && $r['product_set_id'] === '444' && json_decode($r['object_story_spec'], true)['template_data']['name'] === '{{product.name}}');
    $s['productSetId'] = '111';
    $this->postJson('/api/v1/ads/campaigns', $s)->assertUnprocessable();
});

it('requires asset confirmation and tenant ownership', function () {
    $v = ['requestKey' => (string) Str::uuid(), 'kind' => 'pixel', 'name' => 'Store pixel'];
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', $v)->assertUnprocessable();
    $other = Company::factory()->create();
    $this->account->update(['company_id' => $other->id]);
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', $v + ['confirm' => true])->assertNotFound();
    Http::assertNothingSent();
});

it('makes confirmed asset creation idempotent and audits without tokens', function () {
    parityFake();
    $v = ['requestKey' => (string) Str::uuid(), 'kind' => 'pixel', 'name' => 'Store pixel', 'confirm' => true];
    $path = '/api/v1/ads/accounts/'.$this->account->uuid.'/assets';
    $r = $this->postJson($path, $v)->assertCreated()->assertJsonPath('data.state', 'CREATED');
    $this->postJson($path, $v)->assertOk()->assertJsonPath('data.uuid', $r->json('data.uuid'));
    $this->postJson($path, array_replace($v, ['name' => 'Changed']))->assertConflict();
    Http::assertSentCount(1);
    expect(json_encode(PaidAdOperation::first()->toArray()))->not->toContain($this->account->access_token);
});

it('retains ambiguous asset failures and does not retry provider writes', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $v = ['requestKey' => (string) Str::uuid(), 'kind' => 'video', 'name' => 'Video', 'url' => 'https://example.com/video.mp4', 'confirm' => true];
    $path = '/api/v1/ads/accounts/'.$this->account->uuid.'/assets';
    $this->postJson($path, $v)->assertUnprocessable();
    expect(PaidAdOperation::first()->state)->toBe('NEEDS_REVIEW');
    $this->postJson($path, $v)->assertOk()->assertJsonPath('data.state', 'NEEDS_REVIEW');
});

it('validates image bytes without trusting file extensions', function () {
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', ['requestKey' => (string) Str::uuid(), 'kind' => 'image', 'name' => 'Image', 'bytes' => base64_encode('<svg></svg>'), 'confirm' => true])->assertUnprocessable();
    Http::assertNothingSent();
    expect(PaidAdOperation::count())->toBe(0);
});

it('creates a Page lead form with an ephemeral Page token and More volume intent', function () {
    parityFake();
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', ['requestKey' => (string) Str::uuid(), 'kind' => 'form', 'name' => 'Lead form', 'privacyUrl' => 'https://example.com/privacy', 'locale' => 'en_US', 'questions' => ['FULL_NAME', 'EMAIL'], 'confirm' => true])->assertCreated();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/23456/leadgen_forms') && $r->hasHeader('Authorization', 'Bearer private-page-token') && $r['is_optimized_for_quality'] === false);
    expect($this->account->fresh()->access_token)->toBe(str_repeat('private', 8));
    expect(json_encode(PaidAdOperation::first()->toArray()))->not->toContain('private-page-token');
});

it('creates account-owned audience and product set assets', function (string $kind, array $extra, string $edge) {
    parityFake();
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', ['requestKey' => (string) Str::uuid(), 'kind' => $kind, 'name' => 'Asset', 'confirm' => true] + $extra)->assertCreated();
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), $edge));
})->with([['website_audience', ['pixelId' => '888', 'retentionDays' => 30], '/customaudiences'], ['lookalike', ['audienceId' => '999', 'country' => 'IN', 'ratio' => 0.01], '/customaudiences'], ['product_set', ['catalogId' => '555', 'retailerIds' => ['SKU-1']], '/555/product_sets']]);

it('saves experiment drafts without provider writes and rejects invalid allocation', function () {
    $v = parityStudy($this);
    $path = '/api/v1/ads/accounts/'.$this->account->uuid.'/experiments';
    $id = $this->postJson($path, $v)->assertCreated()->assertJsonPath('data.state', 'DRAFT')->json('data.uuid');
    $v['cells'][1]['percentage'] = 40;
    $this->postJson($path, $v)->assertUnprocessable();
    $this->deleteJson('/api/v1/ads/experiments/'.$id)->assertOk();
    Http::assertNothingSent();
});

it('registers a reviewed split test without activating any delivery', function () {
    parityFake();
    $v = parityStudy($this);
    $id = $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/experiments', $v)->assertCreated()->json('data.uuid');
    $this->postJson('/api/v1/ads/experiments/'.$id.'/publish', [])->assertUnprocessable();
    $this->postJson('/api/v1/ads/experiments/'.$id.'/publish', ['confirm' => true])->assertOk()->assertJsonPath('data.state', 'CREATED');
    $this->postJson('/api/v1/ads/experiments/'.$id.'/publish', ['confirm' => true])->assertUnprocessable();
    $this->deleteJson('/api/v1/ads/experiments/'.$id)->assertUnprocessable();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/333/ad_studies') && $r['type'] === 'SPLIT_TEST' && json_decode($r['cells'], true)[1]['adsets'] === ['102']);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && ! str_ends_with($r->url(), '/ad_studies'));
});

it('blocks Status and foreign ad sets before registering a study', function (string $reason) {
    parityFake($reason === 'status');
    $v = parityStudy($this);
    if ($reason === 'foreign') {
        $v['cells'][1]['adsetId'] = '9999';
    }
    $id = $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/experiments', $v)->assertCreated()->json('data.uuid');
    $this->postJson('/api/v1/ads/experiments/'.$id.'/publish', ['confirm' => true])->assertUnprocessable();
    expect(PaidAdOperation::first()->state)->toBe('DRAFT');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
})->with(['status', 'foreign']);

it('edits only tenant-owned unpublished experiment drafts', function () {
    $v = parityStudy($this);
    $path = '/api/v1/ads/accounts/'.$this->account->uuid.'/experiments';
    $id = $this->postJson($path, $v)->assertCreated()->json('data.uuid');
    $v['name'] = 'Revised audience test';
    $this->patchJson($path.'/'.$id, $v)->assertOk()->assertJsonPath('data.name', 'Revised audience test');
    PaidAdOperation::where('uuid', $id)->update(['state' => 'CREATED']);
    $this->patchJson($path.'/'.$id, $v)->assertUnprocessable();
    Http::assertNothingSent();
});

it('imports Meta studies and reads objective results without provider mutations', function () {
    Http::fake(function ($r) {
        if (str_contains($r->url(), '/impacting_ad_studies')) {
            return Http::response(['data' => [['id' => '333', 'name' => 'Existing experiment', 'type' => 'SPLIT_TEST']]]);
        }
        if (str_contains($r->url(), '/objectives')) {
            return Http::response(['data' => [['id' => '444', 'name' => 'Conversions', 'type' => 'CONVERSIONS']]]);
        }
        if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/444')) {
            return Http::response(['results' => [['cell_id' => '555', 'conversions' => 12]]]);
        }

        return Http::response(['id' => '333', 'name' => 'Existing experiment', 'cells' => []]);
    });
    $path = '/api/v1/ads/accounts/'.$this->account->uuid.'/experiments/sync';
    $this->postJson($path)->assertOk();
    $this->postJson($path)->assertOk();
    expect(PaidAdOperation::count())->toBe(1);
    $o = PaidAdOperation::first();
    $this->getJson('/api/v1/ads/experiments/'.$o->uuid.'/results')->assertOk()->assertJsonPath('data.result.objectives.0.report.results.0.conversions', 12);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('does not activate the parent after a partially rejected multi-ad-set activation batch', function (bool $success) {
    $c = parityCampaign($this);
    $c->published_objects = [['adset_id' => '101', 'creative_id' => '201', 'ad_id' => '301'], ['adset_id' => '102', 'creative_id' => '202', 'ad_id' => '302']];
    $c->save();
    Http::fake(function ($r) use ($success) {
        if ($r->method() === 'GET') {
            return Http::response(['status' => 'PAUSED']);
        }
        if (isset($r['batch'])) {
            return Http::response(array_map(fn ($i) => ['code' => ! $success && $i === 2 ? 400 : 200, 'body' => json_encode(['success' => true])], range(0, 3)));
        }

        return Http::response(['success' => true]);
    });
    $response = $this->patchJson('/api/v1/ads/campaigns/'.$c->uuid.'/status', ['status' => 'ACTIVE', 'confirm' => true]);
    if ($success) {
        $response->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/700'));
    } else {
        $response->assertUnprocessable();
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/700'));
    }
})->with([true, false]);

it('keeps user app choices authoritative in AI proposals', function () {
    AiAssistantSetting::forceCreate(['company_id' => $this->company->id, 'base_url' => 'https://ai.example.test/v1', 'api_key' => 'ai-private-key', 'model' => 'configured-model']);
    $copy = ['name' => 'App launch', 'headline' => 'Explore our app', 'message' => 'Install our app to explore our products.', 'cta' => 'LEARN_MORE', 'ageMin' => 18, 'ageMax' => 65, 'specialCategories' => [], 'rationale' => 'Introduce the app.', 'appId' => '111'];
    Http::fake(['ai.example.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($copy)]]]])]);
    $v = array_intersect_key($this->spec, array_flip(['accountId', 'dailyBudget', 'countries', 'placements', 'imageUrl']));
    $this->postJson('/api/v1/ads/ai/draft', $v + ['destination' => 'app', 'goal' => 'app_promotion', 'appId' => '777', 'appPlatform' => 'ANDROID', 'storeUrl' => 'https://play.google.com/store/apps/details?id=com.example', 'durationDays' => 7, 'brief' => 'Invite shoppers to install our store app and explore the collection.'])->assertOk()->assertJsonPath('data.proposal.appId', '777')->assertJsonPath('data.proposal.destination', 'app');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com'));
});

it('uploads validated image bytes and never stores the source bytes in operation history', function () {
    Http::fake(['*' => Http::response(['images' => ['cover.png' => ['hash' => 'image-hash', 'url' => 'https://example.com/cover.png']]])]);
    $bytes = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+X8AAAAASUVORK5CYII=';
    $this->postJson('/api/v1/ads/accounts/'.$this->account->uuid.'/assets', ['requestKey' => (string) Str::uuid(), 'kind' => 'image', 'name' => 'Cover', 'bytes' => $bytes, 'confirm' => true])->assertCreated()->assertJsonPath('data.remote_id', 'image-hash');
    expect(json_encode(PaidAdOperation::first()->toArray()))->not->toContain($bytes);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/adimages') && $r['bytes'] === $bytes);
});

it('stops a queued hierarchy when advertiser verification or approved identities change', function (string $change) {
    Queue::fake();
    $c = parityCampaign($this);
    $c->specification = $this->spec + ['additionalAdSets' => [], '_accountIdentity' => AdsConfiguration::identityFingerprint($this->account)];
    $c->state = 'PUBLISHING';
    $c->save();
    $this->account->update($change === 'verification' ? ['verified_at' => null] : ['page_id' => '99999']);
    expect(fn () => (new PublishAdHierarchy($c->id, $this->company->id))->handle(app(MetaAdsClient::class)))->toThrow(ValidationException::class);
    Http::assertNothingSent();
})->with(['verification', 'identity']);

it('retains successful hierarchy IDs after an ambiguous next step and refuses to replay the failed publication', function () {
    Queue::fake();
    $c = parityCampaign($this);
    $c->update(['state' => 'PUBLISHING']);
    $c->specification = $this->spec + ['additionalAdSets' => []];
    $c->save();
    Http::fake(['*' => Http::response(['id' => '101'])]);
    $job = new PublishAdHierarchy($c->id, $this->company->id);
    $job->handle(app(MetaAdsClient::class));
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::failedConnection()]);
    try {
        $job->handle(app(MetaAdsClient::class));
    } catch (Throwable $e) {
        $job->failed($e);
    }
    expect($c->fresh()->state)->toBe('NEEDS_REVIEW')->and($c->fresh()->published_objects[0]['adset_id'])->toBe('101');
    $job->handle(app(MetaAdsClient::class));
    expect($job->tries)->toBe(1);
});
