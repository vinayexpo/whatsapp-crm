<?php

namespace App\Jobs;

use App\Models\PaidAdCampaign;
use App\Services\Ads\AdsConfiguration;
use App\Services\Ads\MetaAdsClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

// One provider mutation per job keeps large hierarchies inside the worker timeout.
class PublishAdHierarchy implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $campaignId, public int $companyId) {}

    public function handle(MetaAdsClient $client): void
    {
        $again = Cache::lock('ads-campaign:'.$this->campaignId, 180)->block(1, function () use ($client) {
            $c = PaidAdCampaign::with('account')->where('company_id', $this->companyId)->find($this->campaignId);
            if (! $c || $c->state !== 'PUBLISHING') {
                return false;
            }
            $a = $c->account;
            $s = $c->specification;
            if (! $a->verified_at || (! empty($s['_accountIdentity']) && ! hash_equals($s['_accountIdentity'], AdsConfiguration::identityFingerprint($a)))) {
                throw ValidationException::withMessages(['account' => 'The connection changed during publication. Review the created hierarchy and verify the account before creating another campaign.']);
            }
            $create = function (string $edge, array $payload) use ($client, $a): string {
                $r = $client->request($a, 'POST', 'act_'.$a->meta_account_id.'/'.$edge, $payload);
                if (! preg_match('/^\d+$/', (string) ($r['id'] ?? ''))) {
                    throw ValidationException::withMessages(['meta' => 'Meta returned no object ID. Inspect Ads Manager before creating another copy.']);
                }

                return (string) $r['id'];
            };
            if (! $c->remote_id) {
                $c->remote_id = $create('campaigns', AdsConfiguration::campaignPayload($c->name, $s));
                $c->save();

                return true;
            }
            $specs = array_merge([$s], array_map(fn ($child) => array_replace($s, $child), $s['additionalAdSets']));
            $objects = $c->published_objects ?? [];
            foreach ($specs as $i => $spec) {
                $o = $objects[$i] ?? [];
                if (empty($o['adset_id'])) {
                    $payload = ['name' => $spec['name'].' · Audience', 'campaign_id' => $c->remote_id, 'daily_budget' => $spec['dailyBudget'], 'billing_event' => 'IMPRESSIONS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'targeting' => AdsConfiguration::targeting($spec), 'end_time' => $spec['endAt'], 'status' => 'PAUSED'];
                    if (! empty($spec['startAt'])) {
                        $payload['start_time'] = $spec['startAt'];
                    }
                    $o['adset_id'] = $create('adsets', array_replace($payload, AdsConfiguration::delivery($a, $spec)));
                } elseif (empty($o['creative_id'])) {
                    $o['creative_id'] = $create('adcreatives', AdsConfiguration::creative($a, $spec));
                } elseif (empty($o['ad_id'])) {
                    $payload = ['name' => $spec['name'].' · Ad', 'adset_id' => $o['adset_id'], 'creative' => ['creative_id' => $o['creative_id']], 'status' => 'PAUSED'];
                    if ($spec['destination'] === 'app') {
                        $payload['tracking_specs'] = [['action.type' => ['mobile_app_install'], 'application' => [$spec['appId']]], ['action.type' => ['app_custom_event'], 'application' => [$spec['appId']]]];
                    }
                    $o['ad_id'] = $create('ads', $payload);
                } else {
                    continue;
                }
                $objects[$i] = $o;
                $c->published_objects = $objects;
                if ($i === 0) {
                    $c->adset_id = $o['adset_id'] ?? null;
                    $c->creative_id = $o['creative_id'] ?? null;
                    $c->ad_id = $o['ad_id'] ?? null;
                }
                $c->save();

                return true;
            }
            $c->update(['state' => 'PUBLISHED', 'remote_status' => 'PAUSED', 'last_error' => null]);

            return false;
        });
        if ($again) {
            self::dispatch($this->campaignId, $this->companyId);
        }
    }

    public function failed(?\Throwable $e): void
    {
        PaidAdCampaign::where('company_id', $this->companyId)->whereKey($this->campaignId)->update(['state' => 'NEEDS_REVIEW', 'last_error' => 'Publishing stopped. Created object IDs were retained. Sync and inspect Ads Manager before creating another copy.']);
    }
}
