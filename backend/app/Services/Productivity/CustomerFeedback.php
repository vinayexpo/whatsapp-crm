<?php

namespace App\Services\Productivity;

use App\Jobs\SendCustomerSurvey;
use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\CustomerSurvey;
use App\Models\Message;
use App\Services\Commerce\CommerceMessageSender;
use Illuminate\Support\Facades\DB;

class CustomerFeedback
{
    public function updated(Conversation $c): void
    {
        if (! $c->company_id || ! $c->wasChanged('status') || $c->status !== 'resolved' || $c->channel !== 'whatsapp') {
            return;
        }
        if (! (Company::find($c->company_id)?->productivity_settings['csatEnabled'] ?? false)) {
            return;
        }
        DB::transaction(function () use ($c) {
            Conversation::whereKey($c->id)->lockForUpdate()->first();
            if (CustomerSurvey::where('conversation_id', $c->id)->where('created_at', '>=', now()->subDay())->exists()) {
                return;
            }
            $s = CustomerSurvey::create(['company_id' => $c->company_id, 'conversation_id' => $c->id, 'agent_id' => $c->assigned_to, 'status' => 'queued']);
            SendCustomerSurvey::dispatch($s->id)->afterCommit();
        });
    }

    public function send(int $id): void
    {
        DB::transaction(function () use ($id) {
            $s = CustomerSurvey::whereKey($id)->lockForUpdate()->first();
            if (! $s || $s->status !== 'queued') {
                return;
            }
            $c = Conversation::find($s->conversation_id);
            $last = $c?->messages()->where('direction', 'inbound')->max('sent_at');
            if (! $c || $c->status !== 'resolved' || ! $last || now()->diffInHours($last, absolute: true) >= 24 || ! (Company::find($s->company_id)?->productivity_settings['csatEnabled'] ?? false)) {
                $s->update(['status' => 'skipped']);

                return;
            }
            $connection = $c->api_connection_id ? ApiConnection::where('company_id', $c->company_id)->where('channel', 'whatsapp')->find($c->api_connection_id) : ApiConnection::where('company_id', $c->company_id)->where('channel', 'whatsapp')->first();
            if (! $connection?->access_token || $connection->status !== 'connected' || Company::find($c->company_id)?->status !== 'active') {
                $s->update(['status' => 'skipped']);

                return;
            }
            // Mark attempted first. An ambiguous provider timeout must not trigger duplicates.
            $s->update(['status' => 'sending']);
            try {
                $buttons = [];
                foreach (range(1, 5) as $score) {
                    $buttons[] = ['id' => 'csat:'.$s->uuid.':'.$score, 'label' => $score.' / 5'];
                }
                $m = app(CommerceMessageSender::class)->send($c, 'How was your support experience? Choose a rating from 1 (poor) to 5 (excellent). Your feedback helps us improve.', $buttons, 'customer-survey');
                $s->update(['status' => 'sent', 'message_id' => $m->id]);
            } catch (\Throwable $e) {
                $s->update(['status' => 'failed']);
                report($e);
            }
        });
    }

    public function receive(Conversation $c, Message $m): bool
    {
        $id = $m->interactive_reply_id ?? '';
        $text = trim($m->text ?? '');
        $q = CustomerSurvey::where('company_id', $c->company_id)->where('conversation_id', $c->id)->where('status', 'sent')->where('created_at', '>=', now()->subDays(7));
        if (preg_match('/^csat:([a-f0-9-]{36}):([1-5])$/', $id, $match)) {
            $existing = CustomerSurvey::where('company_id', $c->company_id)->where('conversation_id', $c->id)->where('uuid', $match[1])->where('status', 'answered')->exists();
            if ($existing) {
                return true;
            }
            $q->where('uuid', $match[1]);
            $score = (int) $match[2];
        } elseif (preg_match('/^[1-5]$/', $text)) {
            $q->where('message_id', $c->messages()->where('direction', 'outbound')->max('id'));
            $score = (int) $text;
        } else {
            return false;
        }

        return DB::transaction(function () use ($q, $score) {
            $s = $q->lockForUpdate()->first();
            if (! $s) {
                return false;
            }$s->update(['score' => $score, 'answered_at' => now(), 'status' => 'answered']);

            return true;
        });
    }
}
