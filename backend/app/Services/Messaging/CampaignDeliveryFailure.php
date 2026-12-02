<?php

namespace App\Services\Messaging;

use App\Models\CampaignRecipient;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

class CampaignDeliveryFailure
{
    public function record(Message $message, array $status): void
    {
        DB::transaction(function () use ($message, $status) {
            $locked = Message::whereKey($message->id)->lockForUpdate()->first();
            if (! $locked || in_array($locked->status, ['delivered', 'read'], true)) {
                return;
            }
            $error = $status['errors'][0] ?? [];
            $reason = $error['message'] ?? $error['title'] ?? 'Message delivery failed.';
            $details = data_get($error, 'error_data.details');
            $code = $error['code'] ?? null;
            $reason = trim(($code ? "Meta {$code}: " : '').$reason.($details ? " {$details}" : ''));
            $recipient = CampaignRecipient::where('message_id', $locked->id)->lockForUpdate()->first();
            $locked->update(['status' => 'failed']);
            $recipient?->update(['status' => 'failed', 'failure_reason' => mb_strcut($reason, 0, 60000, 'UTF-8')]);
        });
    }
}
