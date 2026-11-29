<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateAdAssetRequest;
use App\Models\ActivityLog;
use App\Models\PaidAdAccount;
use App\Models\PaidAdCampaign;
use App\Models\PaidAdOperation;
use App\Services\Ads\AdsAssetFactory;
use App\Services\Ads\AdsConfiguration;
use App\Services\Ads\MetaAdsClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MetaAdsWorkspaceController extends Controller
{
    private function account(Request $r, string $id, bool $manage = true): PaidAdAccount
    {
        abort_unless($r->user()->company_id && $r->user()->can($manage ? 'ads.manage' : 'ads.view'), 403);

        return PaidAdAccount::where('company_id', $r->user()->company_id)->where('uuid', $id)->firstOrFail();
    }

    public function operations(Request $r, string $id)
    {
        $a = $this->account($r, $id, false);

        return response()->json(['data' => PaidAdOperation::where('company_id', $a->company_id)->where('paid_ad_account_id', $a->id)->latest()->limit(100)->get()]);
    }

    public function productSets(Request $r, string $id, AdsConfiguration $config, MetaAdsClient $client)
    {
        $a = $this->account($r, $id);
        $v = $r->validate(['catalogId' => ['required', 'regex:/^\d+$/']]);
        abort_unless(collect($config->assets($a, 'catalogs'))->contains(fn ($row) => (string) $row['id'] === $v['catalogId']), 422, 'Select an accessible catalog.');

        return response()->json(['data' => $client->pages($a, $v['catalogId'].'/product_sets', ['fields' => 'id,name'])]);
    }

    public function createAsset(CreateAdAssetRequest $r, string $id, AdsAssetFactory $factory, MetaAdsClient $client)
    {
        $a = $this->account($r, $id);
        abort_unless($a->verified_at, 422, 'Verify this account first.');
        $v = $r->validated();

        return Cache::lock('ads-operation:'.$a->id.':'.$v['requestKey'], 60)->block(1, function () use ($a, $v, $factory, $client, $r) {
            $hash = hash('sha256', json_encode($v));
            $old = PaidAdOperation::where('paid_ad_account_id', $a->id)->where('request_key', $v['requestKey'])->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'This request key belongs to another reviewed asset.');

                return response()->json(['data' => $old]);
            }
            [$target, $path, $payload] = $factory->payload($a, $v);
            $safe = $v;
            unset($safe['bytes'], $safe['confirm']);
            $o = PaidAdOperation::create(['company_id' => $a->company_id, 'paid_ad_account_id' => $a->id, 'kind' => $v['kind'], 'name' => $v['name'], 'state' => 'SUBMITTING', 'request_key' => $v['requestKey'], 'request_hash' => $hash, 'specification' => $safe]);
            try {
                $result = $client->request($target, 'POST', $path, $payload);
                $remote = $v['kind'] === 'image' ? (collect($result['images'] ?? [])->first()['hash'] ?? null) : ($result['id'] ?? null);
                abort_unless($remote && ($v['kind'] === 'image' || preg_match('/^\d+$/', (string) $remote)), 422, 'Meta did not return an asset ID. Inspect the library before creating another copy.');
                $o->update(['state' => 'CREATED', 'remote_id' => (string) $remote, 'result' => $result]);
                $this->audit($r, $a, 'created '.$v['kind'].' asset '.$v['name']);
            } catch (\Throwable $e) {
                $o->update(['state' => 'NEEDS_REVIEW', 'error' => 'Creation was not confirmed. Inspect the Meta asset library before submitting another request.']);
                throw $e;
            }

            return response()->json(['data' => $o], 201);
        });
    }

    public function saveExperiment(Request $r, string $id, ?string $experimentId = null)
    {
        $a = $this->account($r, $id);
        abort_unless($a->verified_at, 422, 'Verify this account first.');
        $v = $r->validate(['requestKey' => 'required|uuid', 'name' => 'required|string|max:150', 'campaignId' => 'required|uuid', 'variable' => 'required|in:audience,creative,placement,optimization', 'startAt' => 'required|date|after:now', 'endAt' => 'required|date|after:startAt', 'cells' => 'required|array|min:2|max:5', 'cells.*' => 'array:name,adsetId,percentage', 'cells.*.name' => 'required|string|max:100', 'cells.*.adsetId' => ['required', 'regex:/^\d+$/', 'distinct'], 'cells.*.percentage' => 'required|integer|min:1|max:99']);
        abort_unless(array_sum(array_column($v['cells'], 'percentage')) === 100, 422, 'Cell percentages must total 100.');
        $c = PaidAdCampaign::where('company_id', $a->company_id)->where('paid_ad_account_id', $a->id)->where('uuid', $v['campaignId'])->firstOrFail();
        abort_unless($c->remote_id && ! in_array($c->state, ['QUEUED', 'PUBLISHING', 'NEEDS_REVIEW']), 422, 'Choose a fully published or imported campaign.');
        $hash = hash('sha256', json_encode($v));
        if ($experimentId) {
            $o = PaidAdOperation::where('company_id', $a->company_id)->where('paid_ad_account_id', $a->id)->where('kind', 'experiment')->where('uuid', $experimentId)->firstOrFail();

            return Cache::lock('ads-study:'.$o->id, 90)->block(1, function () use ($o, $v, $hash) {
                $o->refresh();
                abort_unless($o->state === 'DRAFT', 422, 'Only unpublished experiment drafts can be edited.');
                $o->update(['name' => $v['name'], 'request_hash' => $hash, 'specification' => $v]);

                return response()->json(['data' => $o]);
            });
        }
        $o = PaidAdOperation::firstOrCreate(['paid_ad_account_id' => $a->id, 'request_key' => $v['requestKey']], ['company_id' => $a->company_id, 'kind' => 'experiment', 'name' => $v['name'], 'state' => 'DRAFT', 'request_hash' => $hash, 'specification' => $v]);
        abort_unless($o->kind === 'experiment' && hash_equals($o->request_hash, $hash), 409, 'This request key belongs to a different draft.');

        return response()->json(['data' => $o], 201);
    }

    public function syncExperiments(Request $r, string $id, MetaAdsClient $client)
    {
        $a = $this->account($r, $id);
        abort_unless($a->verified_at, 422, 'Verify this account first.');
        $studies = $client->pages($a, 'act_'.$a->meta_account_id.'/impacting_ad_studies', ['fields' => 'id,name,type,start_time,end_time']);
        foreach ($studies as $study) {
            if (! preg_match('/^\d+$/', (string) ($study['id'] ?? ''))) {
                continue;
            }
            PaidAdOperation::firstOrCreate(['company_id' => $a->company_id, 'paid_ad_account_id' => $a->id, 'kind' => 'experiment', 'remote_id' => (string) $study['id']], ['name' => mb_substr($study['name'] ?? 'Meta study', 0, 150), 'state' => 'CREATED', 'request_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', $study['id']), 'specification' => ['source' => 'Meta'], 'result' => ['study' => $study]]);
        }

        return response()->json(['data' => ['imported' => count($studies)]]);
    }

    private function operation(Request $r, string $id): PaidAdOperation
    {
        abort_unless($r->user()->company_id && $r->user()->can('ads.manage'), 403);

        return PaidAdOperation::with('account')->where('company_id', $r->user()->company_id)->where('uuid', $id)->where('kind', 'experiment')->firstOrFail();
    }

    public function deleteExperiment(Request $r, string $id)
    {
        $o = $this->operation($r, $id);

        return Cache::lock('ads-study:'.$o->id, 90)->block(1, function () use ($o) {
            $o->refresh();
            abort_unless($o->state === 'DRAFT', 422, 'Only unpublished experiment drafts can be deleted.');
            $o->delete();

            return response()->json(['data' => ['deleted' => true]]);
        });
    }

    public function publishExperiment(Request $r, string $id, MetaAdsClient $client)
    {
        $r->validate(['confirm' => 'required|accepted']);
        $o = $this->operation($r, $id);

        return Cache::lock('ads-study:'.$o->id, 90)->block(1, function () use ($o, $client, $r) {
            $o->refresh();
            abort_unless($o->state === 'DRAFT', 422, 'This study was already submitted. Refresh its results before creating another.');
            $s = $o->specification;
            $a = $o->account;
            abort_unless($a->verified_at && strtotime($s['startAt']) > time(), 422, 'Verify the account and use a future study schedule.');
            $c = PaidAdCampaign::where('company_id', $a->company_id)->where('paid_ad_account_id', $a->id)->where('uuid', $s['campaignId'])->firstOrFail();

            return Cache::lock('ads-campaign:'.$c->id, 180)->block(1, function () use ($c, $s, $a, $o, $client, $r) {
                $c->refresh();
                abort_unless($c->remote_id && ! in_array($c->state, ['QUEUED', 'PUBLISHING', 'NEEDS_REVIEW']), 422, 'Resolve campaign publishing before registering a study.');
                $parent = $client->request($a, 'GET', $c->remote_id, ['fields' => 'id,status']);
                abort_unless(($parent['status'] ?? '') === 'PAUSED', 422, 'Pause the campaign before registering an experiment. Activation is a separate reviewed action.');
                $sets = $client->pages($a, $c->remote_id.'/adsets', ['fields' => 'id,targeting']);
                foreach ($s['cells'] as $cell) {
                    $set = collect($sets)->first(fn ($row) => (string) $row['id'] === $cell['adsetId']);
                    abort_unless($set, 422, 'A selected ad set no longer belongs to this campaign.');
                    abort_if(in_array('whatsapp', data_get($set, 'targeting.publisher_platforms', [])) || data_get($set, 'targeting.whatsapp_positions'), 422, 'Meta does not support A/B experiments with WhatsApp Status placements.');
                }
                $account = $client->request($a, 'GET', 'act_'.$a->meta_account_id, ['fields' => 'business']);
                $business = data_get($account, 'business.id');
                abort_unless(preg_match('/^\d+$/', (string) $business), 422, 'This ad account needs an accessible owning Meta business for experiments.');
                $payload = ['name' => $o->name, 'description' => 'Compare '.$s['variable'].'; keep other variables equal.', 'type' => 'SPLIT_TEST', 'start_time' => strtotime($s['startAt']), 'end_time' => strtotime($s['endAt']), 'cells' => array_map(fn ($cell) => ['name' => $cell['name'], 'treatment_percentage' => $cell['percentage'], 'adsets' => [$cell['adsetId']]], $s['cells'])];
                $o->update(['state' => 'SUBMITTING']);
                try {
                    $result = $client->request($a, 'POST', $business.'/ad_studies', $payload);
                    abort_unless(preg_match('/^\d+$/', (string) ($result['id'] ?? '')), 422, 'Meta returned no study ID. Inspect Experiments before creating another copy.');
                    $o->update(['state' => 'CREATED', 'remote_id' => (string) $result['id'], 'result' => $result]);
                    $this->audit($r, $a, 'registered experiment '.$o->name.'; campaign remains paused');
                } catch (\Throwable $e) {
                    $o->update(['state' => 'NEEDS_REVIEW', 'error' => 'Study creation was not confirmed. Inspect Meta Experiments before submitting another.']);
                    throw $e;
                }

                return response()->json(['data' => $o]);
            });
        });
    }

    public function experimentResults(Request $r, string $id, MetaAdsClient $client)
    {
        $o = $this->operation($r, $id);
        abort_unless($o->remote_id, 422, 'Register this study in Meta first.');
        $study = $client->request($o->account, 'GET', $o->remote_id, ['fields' => 'id,name,type,start_time,end_time,cells{id,name,treatment_percentage}']);
        $objectives = $client->pages($o->account, $o->remote_id.'/objectives', ['fields' => 'id,name,type']);
        foreach ($objectives as &$objective) {
            $objective['report'] = $client->request($o->account, 'GET', $objective['id'], ['fields' => 'results', 'breakdowns' => json_encode(['cell_id'])]);
        }
        $o->update(['result' => ['study' => $study, 'objectives' => $objectives, 'fetchedAt' => now()->toIso8601String()], 'error' => null]);

        return response()->json(['data' => $o]);
    }

    private function audit(Request $r, PaidAdAccount $a, string $description): void
    {
        ActivityLog::create(['company_id' => $a->company_id, 'type' => 'campaign', 'description' => mb_substr('Meta Ads '.$r->user()->name.' '.$description, 0, 255), 'occurred_at' => now()]);
    }
}
