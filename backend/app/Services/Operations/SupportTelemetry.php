<?php

namespace App\Services\Operations;

use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\TeamOperations;
use App\Services\Notifications\NotificationDispatchService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SupportTelemetry
{
    public function created(Conversation $c): void
    {
        if (! $c->company_id) {
            return;
        }
        $this->period($c, false);
        if ($c->waiting_since) {
            $this->startCycle($c);
        }
    }

    public function updated(Conversation $c): void
    {
        if (! $c->company_id) {
            return;
        }
        $closed = in_array($c->status, ['resolved', 'archived'], true);
        $wasClosed = in_array($c->getOriginal('status'), ['resolved', 'archived'], true);
        if ($c->wasChanged('assigned_to') || ($c->wasChanged('status') && $closed !== $wasClosed)) {
            $settings = app(TeamOperations::class)->settings($c->company_id);
            foreach (DB::table('conversation_periods')->where('conversation_id', $c->id)->whereNull('ended_at')->get() as $period) {
                DB::table('conversation_periods')->where('id', $period->id)->update(['ended_at' => now(), 'end_reason' => $c->wasChanged('assigned_to') ? 'reassigned' : $c->status, 'business_seconds' => $this->businessSeconds($period->started_at, now(), $settings)]);
            }
            if (! $closed) {
                $this->period($c, in_array($c->getOriginal('status'), ['resolved', 'archived'], true));
            }
        }
        if (! $closed && ! DB::table('conversation_periods')->where('conversation_id', $c->id)->whereNull('ended_at')->exists()) {
            $this->period($c, false);
        }
        if ($closed) {
            DB::table('response_cycles')->where('conversation_id', $c->id)->whereNull('closed_at')->whereNull('replied_at')->update(['closed_at' => now()]);
        } elseif ($c->wasChanged('waiting_since')) {
            if ($c->waiting_since) {
                $this->startCycle($c);
            } elseif ($c->getOriginal('waiting_since')) {
                $cycle = DB::table('response_cycles')->where('conversation_id', $c->id)->whereNull('replied_at')->whereNull('closed_at')->latest('id')->first();
                if ($cycle) {
                    DB::table('response_cycles')->where('id', $cycle->id)->update(['user_id' => $c->assigned_to, 'replied_at' => now(), 'business_seconds' => $this->businessSeconds($cycle->waiting_at, now(), app(TeamOperations::class)->settings($c->company_id))]);
                }
            }
        }
    }

    public function reply(Conversation $c, int $userId): void
    {
        $cycle = DB::table('response_cycles')->where('conversation_id', $c->id)->whereNull('replied_at')->whereNull('closed_at')->latest('id')->first();
        if ($cycle && User::where('company_id', $c->company_id)->whereKey($userId)->exists()) {
            DB::table('response_cycles')->where('id', $cycle->id)->whereNull('replied_at')->update(['user_id' => $userId, 'replied_at' => now(), 'business_seconds' => $this->businessSeconds($cycle->waiting_at, now(), app(TeamOperations::class)->settings($c->company_id))]);
        }
    }

    private function period(Conversation $c, bool $reopened): void
    {
        if (in_array($c->status, ['resolved', 'archived'], true)) {
            return;
        }
        DB::table('conversation_periods')->insert(['company_id' => $c->company_id, 'conversation_id' => $c->id, 'user_id' => $c->assigned_to, 'started_at' => now(), 'reopened' => $reopened]);
    }

    private function startCycle(Conversation $c): void
    {
        if (! DB::table('response_cycles')->where('conversation_id', $c->id)->whereNull('replied_at')->whereNull('closed_at')->exists()) {
            DB::table('response_cycles')->insert(['company_id' => $c->company_id, 'conversation_id' => $c->id, 'user_id' => $c->assigned_to, 'waiting_at' => $c->waiting_since]);
        }
    }

    public function businessSeconds($start, $end, array $settings): int
    {
        $a = CarbonImmutable::parse($start)->utc();
        $b = CarbonImmutable::parse($end)->utc();
        if ($b->lte($a)) {
            return 0;
        }
        if (! $settings['hoursEnabled']) {
            return (int) $a->diffInSeconds($b);
        }
        $seconds = 0;
        $local = $a->timezone($settings['timezone'])->startOfDay();
        for ($day = $local; $day->lte($b->timezone($settings['timezone'])); $day = $day->addDay()) {
            if (in_array($day->toDateString(), $settings['holidays'], true)) {
                continue;
            }
            $range = $settings['hours'][(string) $day->dayOfWeekIso] ?? null;
            if (! $range) {
                continue;
            }
            $open = $day->setTimeFromTimeString($range['open'])->utc()->max($a);
            $close = $day->setTimeFromTimeString($range['close'])->utc()->min($b);
            if ($close->gt($open)) {
                $seconds += (int) $open->diffInSeconds($close);
            }
        }

        return $seconds;
    }

    public function escalate(): void
    {
        DB::table('response_cycles')->whereNull('replied_at')->whereNull('closed_at')->whereNull('escalated_at')->orderBy('id')->chunkById(250, function ($cycles) {
            foreach ($cycles as $cycle) {
                $c = Conversation::find($cycle->conversation_id);
                if (! $c || ! in_array($c->status, ['open', 'pending'], true) || ! $c->waiting_since) {
                    continue;
                }
                $s = app(TeamOperations::class)->settings($c->company_id);
                if (! ($s['escalationEnabled'] ?? false) || $this->businessSeconds($cycle->waiting_at, now(), $s) < $s['slaMinutes'] * 60) {
                    continue;
                }
                DB::transaction(function () use ($cycle, $s, $c) {
                    $locked = DB::table('response_cycles')->where('id', $cycle->id)->lockForUpdate()->first();
                    $c = Conversation::whereKey($c->id)->lockForUpdate()->first();
                    if (! $locked || $locked->escalated_at || $locked->closed_at || $locked->replied_at || ! $c?->waiting_since || ! in_array($c->status, ['open', 'pending'], true)) {
                        return;
                    }
                    $previous = $c->assigned_to;
                    if ($s['escalationReassign'] ?? false) {
                        $eligible = User::where('company_id', $c->company_id)->where('status', 'active')->whereIn('uuid', $s['escalationAgents'] ?? [])->where('id', '!=', $previous)->permission('conversations.reply')->get();
                        $counts = Conversation::where('company_id', $c->company_id)->whereIn('status', ['open', 'pending'])->selectRaw('assigned_to, COUNT(*) as total')->groupBy('assigned_to')->pluck('total', 'assigned_to');
                        $agent = $eligible->sortBy(fn ($u) => $counts[$u->id] ?? 0)->first();
                        if ($agent) {
                            $c->update(['assigned_to' => $agent->id]);
                        }
                    }
                    DB::table('response_cycles')->where('id', $cycle->id)->update(['escalated_at' => now()]);
                    DB::table('operation_events')->insert(['company_id' => $c->company_id, 'kind' => 'sla-escalation', 'subject_id' => $c->id, 'details' => json_encode(['previousAgentId' => $previous, 'assignedAgentId' => $c->assigned_to]), 'created_at' => now()]);
                    User::where('company_id', $c->company_id)->where('status', 'active')->permission('team.manage')->each(fn ($u) => app(NotificationDispatchService::class)->notify($u, 'automation_triggered', 'Response target missed', 'A conversation needs attention.', ['conversationId' => $c->uuid, 'contactId' => $c->contact->uuid]));
                    if ($c->assigned_to && $c->assigned_to !== $previous && ($agent ?? null)) {
                        app(NotificationDispatchService::class)->notify($agent, 'automation_triggered', 'Escalated conversation assigned', 'Please respond to the waiting customer.', ['conversationId' => $c->uuid, 'contactId' => $c->contact->uuid]);
                    }
                    ConversationUpdated::dispatch($c);
                });
            }
        });
    }

    public function report(int $companyId, string $from, string $to): array
    {
        $periods = DB::table('conversation_periods')->where('company_id', $companyId)->whereBetween('started_at', [$from, $to])->selectRaw('user_id, COUNT(*) as assignments, SUM(reopened) as reopened, SUM(CASE WHEN end_reason = ? THEN 1 ELSE 0 END) as resolutions, AVG(CASE WHEN end_reason = ? THEN business_seconds ELSE NULL END) as resolution_seconds', ['resolved', 'resolved'])->groupBy('user_id')->get()->keyBy('user_id');
        $cycles = DB::table('response_cycles')->where('company_id', $companyId)->whereBetween('waiting_at', [$from, $to])->selectRaw('user_id, COUNT(replied_at) as replies, AVG(business_seconds) as average_seconds, SUM(CASE WHEN escalated_at IS NOT NULL THEN 1 ELSE 0 END) as escalations')->groupBy('user_id')->get()->keyBy('user_id');

        return User::where('company_id', $companyId)->get(['id', 'uuid', 'name'])->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name, 'assignments' => (int) ($periods[$u->id]->assignments ?? 0), 'reopened' => (int) ($periods[$u->id]->reopened ?? 0), 'resolutions' => (int) ($periods[$u->id]->resolutions ?? 0), 'businessResolutionMinutes' => isset($periods[$u->id]->resolution_seconds) ? round($periods[$u->id]->resolution_seconds / 60, 1) : null, 'replies' => (int) ($cycles[$u->id]->replies ?? 0), 'businessResponseMinutes' => isset($cycles[$u->id]->average_seconds) ? round($cycles[$u->id]->average_seconds / 60, 1) : null, 'escalations' => (int) ($cycles[$u->id]->escalations ?? 0)])->all();
    }
}
