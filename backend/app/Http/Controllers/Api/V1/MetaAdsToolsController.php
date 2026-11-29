<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaidAdCampaignResource;
use App\Models\ActivityLog;
use App\Models\PaidAdAccount;
use App\Models\PaidAdCampaign;
use App\Services\Ads\AdsConfiguration;
use App\Services\Ads\MetaAdsClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MetaAdsToolsController extends Controller
{
    private function access(Request $r, bool $manage = true): void
    {
        abort_unless($r->user()->company_id && $r->user()->can($manage ? 'ads.manage' : 'ads.view'), 403);
    }

    private function campaign(Request $r, string $id): PaidAdCampaign
    {
        return PaidAdCampaign::with('account')->where('company_id', $r->user()->company_id)->where('uuid', $id)->firstOrFail();
    }

    public function assets(Request $r, string $id, AdsConfiguration $config)
    {
        $this->access($r);
        $v = $r->validate(['kind' => 'required|in:videos,pixels,audiences,forms,apps,catalogs,images']);
        $a = PaidAdAccount::where('company_id', $r->user()->company_id)->where('uuid', $id)->firstOrFail();
        abort_unless($a->verified_at, 422, 'Verify this ad account first.');

        return response()->json(['data' => $config->assets($a, $v['kind'])]);
    }

    public function report(Request $r, string $id, MetaAdsClient $client)
    {
        $this->access($r, false);
        $v = $r->validate(['period' => 'sometimes|in:last_7d,last_30d,maximum']);
        $c = $this->campaign($r, $id);
        abort_unless($c->remote_id, 422, 'Publish or import a campaign before loading delivery reports.');
        $adsets = $client->pages($c->account, $c->remote_id.'/adsets', ['fields' => 'id,name,targeting{publisher_platforms,facebook_positions,instagram_positions,whatsapp_positions,effective_publisher_platforms,effective_whatsapp_positions,effective_instagram_positions}']);
        $insights = $client->pages($c->account, $c->remote_id.'/insights', ['date_preset' => $v['period'] ?? 'last_7d', 'breakdowns' => 'publisher_platform,platform_position', 'fields' => 'spend,impressions,clicks,actions,date_start,date_stop']);

        return response()->json(['data' => ['adsets' => $adsets, 'rows' => $insights, 'period' => $v['period'] ?? 'last_7d', 'fetchedAt' => now()->toIso8601String()]]);
    }

    public function automation(Request $r, string $id)
    {
        $this->access($r);
        $v = $r->validate(['enabled' => 'required|boolean', 'limitMinor' => 'required|integer|min:100|max:10000000000', 'confirm' => 'accepted']);
        $c = $this->campaign($r, $id);
        abort_unless($c->remote_id && ! in_array($c->state, ['QUEUED', 'PUBLISHING', 'NEEDS_REVIEW']), 422, 'Finish publishing before enabling campaign automation.');
        Cache::lock('ads-campaign:'.$c->id, 180)->block(1, function () use ($c, $v) {
            $c->refresh();
            $c->update(['automation' => ['enabled' => $v['enabled'], 'limitMinor' => $v['limitMinor'], 'error' => null]]);
        });
        ActivityLog::create(['company_id' => $c->company_id, 'type' => 'campaign', 'description' => mb_substr('Meta Ads '.$r->user()->name.' '.($v['enabled'] ? 'enabled' : 'disabled').' spend-pause rule for '.$c->name, 0, 255), 'occurred_at' => now()]);

        return new PaidAdCampaignResource($c);
    }
}
