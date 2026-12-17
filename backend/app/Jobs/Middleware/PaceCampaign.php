<?php

namespace App\Jobs\Middleware;

use App\Models\CampaignRecipient;
use App\Services\Messaging\TeamOperations;
use Illuminate\Support\Facades\RateLimiter;

class PaceCampaign
{
    public function handle(object $job, callable $next): void
    {
        $recipient = CampaignRecipient::with('campaign')->find($job->campaignRecipientId);
        if (! $recipient?->campaign || $recipient->status !== 'pending') {
            return;
        }
        $companyId = $recipient->campaign->company_id;
        $limit = $companyId ? app(TeamOperations::class)->settings($companyId)['messagesPerMinute'] : 60;
        if (! RateLimiter::attempt('campaign-company:'.$companyId, $limit, fn () => true, 60)) {
            $job->release(60);

            return;
        }
        $next($job);
    }
}
