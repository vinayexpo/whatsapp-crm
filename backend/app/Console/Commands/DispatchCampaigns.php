<?php

namespace App\Console\Commands;

use App\Jobs\InitiateOutboundVoiceCall;
use App\Jobs\InitiateOutboundWhatsappCall;
use App\Jobs\SendCampaignMessage;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\CustomerSegment;
use App\Models\User;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Productivity\SegmentAudience;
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
        $isCallCampaign = $campaign->voice_agent_id || $campaign->whatsapp_call_flow_id;

        $contacts = $campaign->phonebook_folder_id
            ? $campaign->phonebookFolder->contacts()->where('contacts.company_id', $campaign->company_id)
                ->when(! $isCallCampaign && $campaign->channel !== 'both', fn ($q) => $q->where('channel', $campaign->channel))

            : Contact::query()->where('company_id', $campaign->company_id)
                ->whereHas('tags', fn ($q) => $q->where('name', $campaign->audience_tag))
                ->when(! $isCallCampaign && $campaign->channel !== 'both', fn ($q) => $q->where('channel', $campaign->channel));

        if ($campaign->customer_segment_id) {
            $segment = CustomerSegment::where('company_id', $campaign->company_id)->find($campaign->customer_segment_id);
            if (! $segment) {
                $campaign->update(['status' => 'failed']);

                return;
            }
            $contacts = app(SegmentAudience::class)->query($segment)->when(! $isCallCampaign && $campaign->channel !== 'both', fn ($q) => $q->where('channel', $campaign->channel));
        }
        $recipientCount = $contacts->count();
        $contacts->chunkById(500, function ($batch) use ($campaign) {
            $recipientIds = [];

            foreach ($batch as $contact) {
                $recipient = CampaignRecipient::query()->firstOrCreate(
                    ['campaign_id' => $campaign->id, 'contact_id' => $contact->id],
                    [
                        'idempotency_key' => "campaign:{$campaign->id}:contact:{$contact->id}:".Str::uuid(),
                        'status' => 'pending',
                    ]
                );

                if ($recipient->status === 'pending') {
                    $recipientIds[] = $recipient->id;
                }
            }

            $campaign->update(['status' => 'active']);

            foreach ($recipientIds as $recipientId) {
                if ($campaign->voice_agent_id) {
                    InitiateOutboundVoiceCall::dispatch($recipientId, $campaign->voice_agent_id);
                } elseif ($campaign->whatsapp_call_flow_id) {
                    InitiateOutboundWhatsappCall::dispatch($recipientId, $campaign->whatsapp_call_flow_id);
                } else {
                    SendCampaignMessage::dispatch($recipientId);
                }
            }

        }, 'contacts.id', 'id');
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
