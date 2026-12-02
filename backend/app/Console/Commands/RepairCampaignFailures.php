<?php

namespace App\Console\Commands;

use App\Models\CampaignRecipient;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Services\Messaging\CampaignDeliveryFailure;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('campaigns:repair-failures {--since= : ISO date; defaults to seven days ago} {--apply : Save repairs; otherwise preview only}')]
#[Description('Restore campaign failures from stored WhatsApp statuses without sending messages')]
class RepairCampaignFailures extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        try {
            $since = Carbon::parse($this->option('since') ?: now()->subDays(7));
        } catch (\Throwable) {
            $this->error('Invalid --since date.');

            return self::FAILURE;
        }
        $matched = [];
        WebhookEvent::where('provider', 'whatsapp')->where('created_at', '>=', $since)->chunkById(100, function ($events) use (&$matched) {
            foreach ($events as $event) {
                foreach (data_get($event->payload, 'entry', []) as $entry) {
                    foreach ($entry['changes'] ?? [] as $change) {
                        foreach (data_get($change, 'value.statuses', []) as $status) {
                            if (($status['status'] ?? '') !== 'failed' || empty($status['id'])) {
                                continue;
                            }
                            $message = Message::where('external_message_id', $status['id'])->where('status', 'failed')->first();
                            if (! $message) {
                                continue;
                            }
                            $recipient = CampaignRecipient::where('message_id', $message->id)->first();
                            if (! $recipient || ($recipient->status === 'failed' && filled($recipient->failure_reason))) {
                                continue;
                            }
                            $matched[$recipient->id] = true;
                            if ($this->option('apply')) {
                                app(CampaignDeliveryFailure::class)->record($message, $status);
                            }
                        }
                    }
                }
            }
        });
        $this->info(($this->option('apply') ? 'Repaired ' : 'Would repair ').count($matched).' campaign recipients. No messages sent.');

        return self::SUCCESS;
    }
}
