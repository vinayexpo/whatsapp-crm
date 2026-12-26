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
        $text = mb_strtolower($recipient->failure_reason ?? '');
        $kind = $recipient->failure_kind;
        $category = 'needs-review';
        $label = 'Review required';
        $hint = 'Review the campaign configuration and failure details before a new send.';
        $retry = false;
        $availableAt = null;
        preg_match('/\b(13\d{4}|190|200|10)\b/', $text, $match);
        $code = isset($match[1]) ? (int) $match[1] : null;
        // Legacy records may contain only Meta's description, without a code.
        $marketingLimit = $code === 131049 || ($code === null && str_contains($text, 'healthy ecosystem engagement'));
        $undeliverable = $code === 131026 || ($code === null && (str_contains($text, 'message undeliverable') || str_contains($text, 'message is undeliverable')));
        if ($recipient->message?->external_message_id && in_array($recipient->message->status, ['sent', 'delivered', 'read'], true)) {
            $category = 'already-accepted';
            $hint = 'Provider has accepted this message. It cannot be retried here.';
        } elseif ($code === 131050 || str_contains($text, 'opted out') || str_contains($text, 'suppressed')) {
            $category = 'opted-out';
            $label = 'Opted out';
            $hint = 'The customer opted out. Do not retry marketing without a new subscription.';
        } elseif ($kind === 'ambiguous' || str_contains($text, 'timed out')) {
            $category = 'ambiguous';
            $hint = 'Delivery is uncertain. Check provider history; retrying could duplicate the message.';
        } elseif ($marketingLimit) {
            $category = 'marketing-limit';
            // updated_at is a conservative bound on the latest failure. Unlike
            // sent_at, it includes late asynchronous provider rejections.
            $failedAt = $recipient->updated_at;
            $availableAt = $failedAt?->copy()->addHours(24 * (1 + min(2, $recipient->recovery_count)));
            $retry = $availableAt !== null && now()->gte($availableAt);
            $label = $retry ? 'Retry available' : 'Waiting period';
            $hint = $retry
                ? 'Meta withheld this marketing message. The waiting period has passed; you can select it for a manual retry. Delivery is still subject to Meta limits.'
                : 'Meta withheld this marketing message. Wait at least 24 hours after the last failure before retrying. Repeated failures use a longer waiting period.';
            if (! $availableAt) {
                $hint = 'The failure time is unavailable. Review this message before creating a new send.';
            }
        } elseif ($undeliverable) {
            $category = 'undeliverable';
            $label = 'Check recipient';
            $hint = 'Meta could not deliver to this recipient. Confirm the full WhatsApp number and ask the customer to message your business, accept the latest WhatsApp terms and update their app. This error cannot be retried in bulk here.';
        } elseif ($kind === 'transient' || preg_match('/\b(130429|131000|131016|131056|429|503)\b/', $text)) {
            $category = 'transient';
            $retry = true;
            $label = 'Retry available';
            $hint = 'Temporary provider rejection. Retry uses the normal paced queue and rechecks consent.';
        } elseif (in_array($code, [190, 10, 200], true)) {
            $hint = 'Repair the account token or permissions, then create a reviewed new send.';
        } elseif (in_array($code, [131009, 132000, 132001, 132012, 132015, 132016], true)) {
            $hint = 'Check template approval, variables, media and the sending WhatsApp account.';
        } elseif (str_contains($text, 'window')) {
            $hint = 'Use an approved template outside the customer service window.';
        }
        // Eligibility and the displayed explanation must agree for every guard.
        if (! $recipient->contact || $recipient->contact->company_id !== $recipient->campaign?->company_id) {
            $retry = false;
            $label = 'Contact unavailable';
            $hint = 'A matching contact in this company is required before sending.';
        } elseif (app(MarketingConsent::class)->suppressed($recipient->contact)) {
            $retry = false;
            $label = 'Opted out';
            $hint = 'This recipient is currently opted out. Marketing retries are blocked.';
        } elseif ($recipient->replied_at) {
            $retry = false;
            $label = 'Customer replied';
            $hint = 'This customer has already replied. Continue in the inbox instead of retrying the campaign.';
        } elseif ($recipient->recovery_count >= 3) {
            $retry = false;
            $label = 'Retry limit reached';
            $hint = 'This message has already been recovered three times. Review the recipient and campaign before a new send.';
        } elseif (DB::table('drip_enrollments')->where('campaign_recipient_id', $recipient->id)->exists()) {
            $retry = false;
            $label = 'Managed by sequence';
            $hint = 'This message belongs to a drip sequence. Review the sequence activity instead of retrying it here.';
        } elseif (in_array($recipient->campaign?->status, ['cancelled', 'paused', 'failed'], true)) {
            $retry = false;
            $label = 'Campaign stopped';
            $hint = 'This campaign is '.$recipient->campaign->status.'. Review its state in Campaigns before sending again.';
        }
        if ($recipient->status !== 'failed') {
            $retry = false;
        }

        return ['category' => $category, 'label' => $label, 'hint' => $hint, 'retryable' => $retry, 'providerCode' => $code,
            'retryAvailableAt' => $category === 'marketing-limit' ? $availableAt?->toIso8601String() : null];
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
