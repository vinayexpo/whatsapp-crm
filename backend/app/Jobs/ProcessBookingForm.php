<?php

namespace App\Jobs;

use App\Models\BookingService;
use App\Models\Message;
use App\Models\WhatsappFlow;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Operations\BookingEngine;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProcessBookingForm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 86400;

    public function __construct(public int $messageId, public array $response) {}

    public function uniqueId(): string
    {
        return (string) $this->messageId;
    }

    public function handle(BookingEngine $engine): void
    {
        $m = Message::with('conversation.contact')->find($this->messageId);
        $c = $m?->conversation;
        if (! $c || empty($this->response['flow_token'])) {
            return;
        }
        $sent = $c->messages()->where('direction', 'outbound')->where('sent_at', '>=', now()->subDay())->where('interactive_flow->flow_token', $this->response['flow_token'])->latest('id')->first();
        if (! $sent) {
            return;
        }
        $flow = WhatsappFlow::where('company_id', $c->company_id)->where('meta_flow_id', $sent->interactive_flow['flow_id'] ?? '')->first();
        $s = $flow ? BookingService::where('company_id', $c->company_id)->where('whatsapp_flow_id', $flow->id)->where('active', true)->first() : null;
        if (! $s) {
            return;
        }
        $origin = 'booking:'.$m->id;
        if ($c->messages()->where('origin', $origin)->exists()) {
            return;
        }
        try {
            $date = $this->response[$s->date_field] ?? '';
            $time = $this->response[$s->time_field] ?? '';
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! preg_match('/^\d{2}:\d{2}$/', $time)) {
                throw new \InvalidArgumentException;
            }
            $start = CarbonImmutable::parse($date.' '.$time, $s->timezone);
            $a = $engine->reserve($s, ['reminderConsent' => ($this->response['appointment_reminders'] ?? false) === true, 'customerName' => mb_substr((string) ($this->response[$s->name_field] ?? $c->contact->name), 0, 160), 'phone' => $c->contact->phone ?? $c->contact->handle, 'startsAt' => $start->toIso8601String(), 'idempotencyKey' => 'whatsapp:'.hash('sha256', $this->response['flow_token'])], 'whatsapp', $c->contact);
            $reply = 'Your '.$s->name.' appointment is confirmed for '.$a->starts_at->timezone($s->timezone)->format('d M Y H:i').' ('.$s->timezone.'). Reference: '.$a->uuid;
        } catch (HttpException|\InvalidArgumentException $e) {
            $reply = 'We could not reserve that appointment time. Please choose another available slot or ask our team for help.';
        }
        app(CommerceMessageSender::class)->send($c, $reply, null, $origin);
    }
}
