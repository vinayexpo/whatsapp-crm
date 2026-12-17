<?php

namespace App\Services\Operations;

use App\Jobs\SendCampaignMessage;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Services\Messaging\MarketingConsent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MessageRecovery
{
    public function explain(CampaignRecipient $recipient): array
    {
        $reason = $recipient->failure_reason ?? '';
        $text = mb_strtolower($reason);
        $kind = $recipient->failure_kind;
        $hint = 'Review the campaign configuration and failure details before a new send.';
        $retry = false;
        if ($recipient->message?->external_message_id && in_array($recipient->message->status, ['sent', 'delivered', 'read'], true)) {
            return ['category' => 'already-accepted', 'hint' => 'Provider has accepted this message. It cannot be retried here.', 'retryable' => false];
        }
        if (str_contains($text, 'opt') || str_contains($text, 'suppressed')) {
            $hint = 'The customer opted out. Do not retry marketing without a new subscription.';
        } elseif ($kind === 'ambiguous' || str_contains($text, 'timed out') || str_contains($text, 'connection')) {
            $hint = 'Delivery is uncertain. Check provider history; retrying could duplicate the message.';
        } elseif ($kind === 'transient' || preg_match('/\b(130429|131000|131016|131056|429|503)\b/', $text)) {
            $retry = true;
            $hint = 'Temporary provider rejection. Retry uses the normal paced queue and rechecks consent.';
        } elseif (preg_match('/\b(190|10|200)\b/', $text)) {
            $hint = 'Repair the account token or permissions, then create a reviewed new send.';
        } elseif (preg_match('/\b(131009|132000|132001|132012|132015|132016)\b/', $text)) {
            $hint = 'Check template approval, variables, media and the sending WhatsApp account.';
        } elseif (str_contains($text, 'window')) {
            $hint = 'Use an approved template outside the customer service window.';
        }
        if ($recipient->replied_at || $recipient->recovery_count >= 3 || ! $recipient->contact || app(MarketingConsent::class)->suppressed($recipient->contact) || DB::table('drip_enrollments')->where('campaign_recipient_id', $recipient->id)->exists()) {
            $retry = false;
        }
        if (in_array($recipient->campaign?->status, ['cancelled', 'paused', 'failed'], true)) {
            $retry = false;
        }

        return ['category' => $kind ?? ($retry ? 'transient' : 'needs-review'), 'hint' => $hint, 'retryable' => $retry];
    }

    public function retry(int $companyId, array $ids): int
    {
        return Cache::lock('message-recovery:'.$companyId, 15)->block(5, function () use ($companyId, $ids) {
            return DB::transaction(function () use ($companyId, $ids) {
                $rows = CampaignRecipient::whereIn('uuid', $ids)->whereHas('campaign', fn ($q) => $q->where('company_id', $companyId))->with(['campaign', 'contact', 'message'])->lockForUpdate()->get();
                abort_unless($rows->count() === count(array_unique($ids)), 404);
                foreach ($rows as $r) {
                    abort_unless($r->status === 'failed' && $this->explain($r)['retryable'], 422, 'One or more selected messages cannot be safely retried. Refresh and review them.');
                }
                foreach ($rows as $r) {
                    DB::table('operation_events')->insert(['company_id' => $companyId, 'kind' => 'message-retry', 'subject_id' => $r->id, 'details' => json_encode(['reason' => $r->failure_reason, 'previous_message_id' => $r->message_id]), 'created_at' => now()]);
                    $r->forceFill(['status' => 'pending', 'failure_reason' => null, 'failure_kind' => null, 'recovery_count' => $r->recovery_count + 1, 'recovered_at' => now(), 'message_id' => null, 'sent_at' => null, 'delivered_at' => null, 'read_at' => null])->save();
                    Campaign::whereKey($r->campaign_id)->update(['status' => 'active']);
                    // Dispatch after the transaction. The existing unique lock remains authoritative.
                    SendCampaignMessage::dispatch($r->id)->afterCommit();
                }

                return $rows->count();
            });
        });
    }
}
