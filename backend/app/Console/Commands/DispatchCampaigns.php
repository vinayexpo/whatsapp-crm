<?php

namespace App\Console\Commands;

use App\Jobs\InitiateOutboundVoiceCall;
use App\Jobs\InitiateOutboundWhatsappCall;
use App\Jobs\SendCampaignMessage;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\User;
use App\Services\Campaigns\CampaignPreflight;
use App\Services\Notifications\NotificationDispatchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

#[Signature('campaigns:dispatch')]
#[Description('Resolves audiences and queues sends for due campaigns.')]
class DispatchCampaigns extends Command
{
    public function handle(): void
    {
        Campaign::where('status', 'active')->whereNotNull('dispatched_at')
            ->whereDoesntHave('recipients', fn ($query) => $query->where('status', 'pending'))
            ->each(function ($campaign) {
                $campaign->update(['status' => 'completed']);
                $this->notifyCampaignCompleted($campaign);
            });
        $dueCampaigns = Campaign::query()
            ->whereIn('status', ['scheduled', 'active'])
            ->where('scheduled_at', '<=', now())
            ->whereNull('dispatched_at')
            ->get();

        foreach ($dueCampaigns as $campaign) {
            $this->dispatchCampaign($campaign);
        }

        $this->info("Dispatched {$dueCampaigns->count()} campaign(s).");
    }

    private function dispatchCampaign(Campaign $campaign): void
    {
        $planner = app(CampaignPreflight::class);
        $audience = $planner->audience($campaign);
        if (! $audience) {
            $campaign->update(['status' => 'failed']);

            return;
        }

        $contacts = $audience->orderBy('contacts.id')->lazy(500);
        $decisions = $campaign->audience_checks !== null
            ? $planner->decisions($campaign, $contacts)
            : $contacts->map(fn ($contact) => [$contact, null, null]);
        $recipientCount = 0;
        $campaign->update(['status' => 'active']);
        foreach ($decisions as [$contact, $reason, $template]) {
            $recipientCount++;
            $recipient = CampaignRecipient::firstOrCreate(
                ['campaign_id' => $campaign->id, 'contact_id' => $contact->id],
                [
                    'idempotency_key' => "campaign:{$campaign->id}:contact:{$contact->id}:".Str::uuid(),
                    'status' => $reason ? 'failed' : 'pending',
                    'failure_reason' => $reason ? 'Preflight: '.str_replace('_', ' ', $reason).'.' : null,
                ],
            );
            if ($recipient->status !== 'pending') {
                continue;
            }
            if ($reason) {
                $recipient->update(['status' => 'failed', 'failure_reason' => 'Preflight: '.str_replace('_', ' ', $reason).'.']);

                continue;
            }
            if ($template) {
                $recipient->forceFill(['selected_template_id' => $template->id])->save();
            }
            if ($campaign->voice_agent_id) {
                InitiateOutboundVoiceCall::dispatch($recipient->id, $campaign->voice_agent_id);
            } elseif ($campaign->whatsapp_call_flow_id) {
                InitiateOutboundWhatsappCall::dispatch($recipient->id, $campaign->whatsapp_call_flow_id);
            } else {
                SendCampaignMessage::dispatch($recipient->id);
            }
        }
        $campaign->update(['status' => 'active', 'recipient_count' => $recipientCount, 'dispatched_at' => now()]);

        // Completion is reconciled after recipients leave pending, not when queued.
    }

    private function notifyCampaignCompleted(Campaign $campaign): void
    {
        if (! Permission::where('name', 'campaigns.manage')->exists()) {
            return;
        }

        $dispatchService = app(NotificationDispatchService::class);
        $recipientCount = $campaign->recipient_count;
        $failedCount = CampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', 'failed')
            ->count();

        $allFailed = $recipientCount > 0 && $failedCount === $recipientCount;

        [$type, $title, $body] = $allFailed
            ? [
                'campaign_failed',
                'Campaign failed',
                "\"{$campaign->name}\" failed to send to all {$recipientCount} recipient(s).",
            ]
            : [
                'campaign_completed',
                'Campaign completed',
                "\"{$campaign->name}\" has finished sending to {$recipientCount} recipient(s).",
            ];

        $activityLog = new ActivityLog([
            'type' => 'campaign',
            'description' => $body,
            'channel' => in_array($campaign->channel, ['whatsapp', 'instagram'], true) ? $campaign->channel : null,
            'occurred_at' => now(),
        ]);
        $activityLog->company_id = $campaign->company_id;
        $activityLog->save();

        User::query()
            ->where('company_id', $campaign->company_id)
            ->permission('campaigns.manage')
            ->each(fn (User $user) => $dispatchService->notify(
                $user,
                $type,
                $title,
                $body,
                ['campaignId' => $campaign->uuid],
            ));
    }
}
