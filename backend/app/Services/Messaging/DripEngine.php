<?php

namespace App\Services\Messaging;

use App\Jobs\SendCampaignMessage;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\CommerceCart;
use App\Models\Conversation;
use App\Models\DripSequence;
use App\Models\Message;
use App\Models\Order;
use App\Models\WhatsappTemplate;
use Illuminate\Support\Facades\DB;

class DripEngine
{
    public function inbound(Conversation $conversation, Message $message, bool $optedOut): void
    {
        CampaignRecipient::where('status', 'pending')->whereIn('id', DB::table('drip_enrollments')->where('conversation_id', $conversation->id)->where('status', 'active')->select('campaign_recipient_id'))
            ->update(['status' => 'failed', 'failure_reason' => $optedOut ? 'Sequence stopped: opt-out' : 'Sequence stopped: customer-replied']);
        DB::table('drip_enrollments')->where('conversation_id', $conversation->id)->where('status', 'active')
            ->update(['status' => 'stopped', 'stop_reason' => $optedOut ? 'opt-out' : 'customer-replied', 'updated_at' => now()]);
        if ($optedOut || $conversation->channel !== 'whatsapp' || ! $conversation->contact->fresh()->marketing_consented_at) {
            return;
        }
        DripSequence::where('company_id', $conversation->company_id)->where('status', 'active')->whereNotNull('keyword')
            ->get()->filter(fn ($s) => strcasecmp(trim($s->keyword), trim($message->text ?? '')) === 0)
            ->each(fn ($s) => $this->enroll($s, $conversation));
    }

    public function enroll(DripSequence $sequence, Conversation $conversation): void
    {
        abort_unless($sequence->company_id === $conversation->company_id && $conversation->channel === 'whatsapp', 422, 'Choose a WhatsApp conversation in this company.');
        $contact = $conversation->contact->fresh();
        abort_if(app(MarketingConsent::class)->suppressed($contact) || ! $contact->marketing_consented_at, 422, 'Record WhatsApp marketing consent before enrollment.');
        abort_unless($sequence->status === 'active', 422, 'Activate this sequence before enrolling contacts.');
        DB::table('drip_enrollments')->insertOrIgnore([
            'drip_sequence_id' => $sequence->id, 'conversation_id' => $conversation->id,
            'step' => 0, 'status' => 'active', 'started_at' => now(),
            'due_at' => now()->addMinutes($sequence->steps[0]['delayMinutes']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function tick(): void
    {
        DB::table('drip_enrollments')->where('status', 'active')->where('due_at', '<=', now())->orderBy('id')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    DB::transaction(fn () => $this->advance($row->id));
                }
            });
    }

    public function advance(int $id): void
    {
        $row = DB::table('drip_enrollments')->where('id', $id)->lockForUpdate()->first();
        if (! $row || $row->status !== 'active') {
            return;
        }
        $sequence = DripSequence::find($row->drip_sequence_id);
        $conversation = Conversation::with('contact')->find($row->conversation_id);
        $campaignIds = json_decode($row->campaign_ids ?? '[]', true);
        $attributedPurchase = $campaignIds && DB::table('commerce_attributions as orders')->join('marketing_clicks as clicks', 'clicks.id', '=', 'orders.marketing_click_id')->join('marketing_links as links', 'links.id', '=', 'clicks.marketing_link_id')->whereIn('links.campaign_id', $campaignIds)->where('links.company_id', $sequence?->company_id)->where('orders.paid_at', '>=', $row->started_at)->exists();
        $reason = null;
        if (! $sequence || ! $conversation || $sequence->company_id !== $conversation->company_id) {
            $reason = 'conversation-unavailable';
        } elseif (app(MarketingConsent::class)->suppressed($conversation->contact) || ! $conversation->contact->marketing_consented_at) {
            $reason = 'opt-out';
        } elseif ($campaignIds && CampaignRecipient::whereIn('campaign_id', $campaignIds)->where('status', 'failed')->exists()) {
            $reason = 'delivery-failed';
        } elseif ($conversation->messages()->where('direction', 'inbound')->where('sent_at', '>', $row->started_at)->exists()) {
            $reason = 'customer-replied';
        } elseif ($attributedPurchase || Order::where('company_id', $sequence->company_id)->where('contact_id', $conversation->contact_id)->where('payment_status', 'paid')->where('updated_at', '>=', $row->started_at)->exists()
            || CommerceCart::where('company_id', $sequence->company_id)->where('phone', '+'.ltrim($conversation->contact->phone ?: $conversation->contact->handle, '+'))->where('converted_at', '>=', $row->started_at)->exists()) {
            $reason = 'purchased';
        }
        if ($reason) {
            // A queued step must also be suppressed before it reaches Meta.
            if ($row->campaign_recipient_id) {
                CampaignRecipient::whereKey($row->campaign_recipient_id)->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => 'Sequence stopped: '.$reason]);
            }
            DB::table('drip_enrollments')->where('id', $id)->update(['status' => 'stopped', 'stop_reason' => $reason, 'updated_at' => now()]);

            return;
        }
        if ($sequence->status !== 'active') {
            return;
        }
        $step = $row->step;
        if ($row->campaign_recipient_id) {
            $recipient = CampaignRecipient::find($row->campaign_recipient_id);
            if ($recipient?->status === 'pending') {
                SendCampaignMessage::dispatch($recipient->id)->afterCommit();

                return;
            }
            if (! $recipient || $recipient->status === 'failed') {
                DB::table('drip_enrollments')->where('id', $id)->update(['status' => 'stopped', 'stop_reason' => 'delivery-failed', 'updated_at' => now()]);

                return;
            }
            $step++;
            if (! isset($sequence->steps[$step])) {
                DB::table('drip_enrollments')->where('id', $id)->update(['status' => 'completed', 'updated_at' => now()]);

                return;
            }
            DB::table('drip_enrollments')->where('id', $id)->update(['step' => $step, 'campaign_recipient_id' => null,
                'due_at' => now()->addMinutes($sequence->steps[$step]['delayMinutes']), 'updated_at' => now()]);

            return;
        }
        $definition = $sequence->steps[$step] ?? null;
        $template = $definition ? WhatsappTemplate::where('company_id', $sequence->company_id)->where('uuid', $definition['templateId'])->where('status', 'approved')->first() : null;
        if (! $template || ($conversation->api_connection_id && $template->api_connection_id !== $conversation->api_connection_id)) {
            DB::table('drip_enrollments')->where('id', $id)->update(['status' => 'stopped', 'stop_reason' => 'template-unavailable', 'updated_at' => now()]);

            return;
        }
        $campaign = new Campaign(['name' => $sequence->name.' · Step '.($step + 1), 'channel' => 'whatsapp', 'status' => 'active',
            'whatsapp_template_id' => $template->id, 'template_variables' => $definition['variables'] ?? [], 'message' => $template->body,
            'attachment_url' => $definition['attachmentUrl'] ?? null, 'attachment_type' => $definition['attachmentType'] ?? null,
            'recipient_count' => 1, 'scheduled_at' => now(), 'dispatched_at' => now()]);
        $campaign->company_id = $sequence->company_id;
        $campaign->save();
        $recipient = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $conversation->contact_id,
            'status' => 'pending', 'idempotency_key' => 'drip:'.$id.':'.$step]);
        DB::table('drip_enrollments')->where('id', $id)->update(['campaign_recipient_id' => $recipient->id, 'campaign_ids' => json_encode([...$campaignIds, $campaign->id]), 'updated_at' => now()]);
        SendCampaignMessage::dispatch($recipient->id)->afterCommit();
    }
}
