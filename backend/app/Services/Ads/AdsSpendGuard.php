<?php

namespace App\Services\Ads;

use App\Models\ActivityLog;
use App\Models\PaidAdCampaign;
use Illuminate\Support\Facades\Cache;

class AdsSpendGuard
{
    public function __construct(private MetaAdsClient $client) {}

    public function check(PaidAdCampaign $c): void
    {
        Cache::lock('ads-campaign:'.$c->id, 180)->block(1, function () use ($c) {
            $c->refresh();
            $rule = $c->automation;
            if (empty($rule['enabled']) || ! $c->remote_id || in_array($c->state, ['QUEUED', 'PUBLISHING', 'NEEDS_REVIEW'])) {
                return;
            }
            $rows = $this->client->pages($c->account, $c->remote_id.'/insights', ['date_preset' => 'maximum', 'fields' => 'spend']);
            // Missing provider data never counts as zero or as permission to mutate delivery.
            if (! isset($rows[0]['spend']) || ! is_numeric($rows[0]['spend'])) {
                return;
            }
            $spend = (int) round((float) $rows[0]['spend'] * 100);
            $rule['checkedAt'] = now()->toIso8601String();
            $rule['observedSpend'] = $spend;
            $rule['error'] = null;
            if ($spend >= $rule['limitMinor']) {
                $remote = $this->client->request($c->account, 'GET', $c->remote_id, ['fields' => 'id,status']);
                if (($remote['status'] ?? '') === 'ACTIVE') {
                    $this->client->mutation($c->account, $c->remote_id, ['status' => 'PAUSED']);
                    $c->remote_status = 'PAUSED';
                    ActivityLog::create(['company_id' => $c->company_id, 'type' => 'campaign', 'description' => mb_substr('Meta Ads spend rule paused '.$c->name, 0, 255), 'occurred_at' => now()]);
                } elseif (($remote['status'] ?? '') !== 'PAUSED') {
                    $c->update(['automation' => $rule]);

                    return;
                }
                $rule['enabled'] = false;
                $rule['triggeredAt'] = now()->toIso8601String();
            }
            $c->automation = $rule;
            $c->save();
        });
    }
}
