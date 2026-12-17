<?php

namespace App\Services\Messaging;

use App\Jobs\SendBusinessHoursReply;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Commerce\CommerceMessageSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TeamOperations
{
    public function settings(int $companyId): array
    {
        return array_replace([
            'routing' => 'manual', 'agents' => [], 'rules' => [], 'timezone' => 'Asia/Kolkata',
            'hoursEnabled' => false, 'hours' => [], 'holidays' => [],
            'awayMessage' => '', 'slaMinutes' => 30, 'messagesPerMinute' => 60,
            'escalationEnabled' => false, 'escalationReassign' => false, 'escalationAgents' => [],
        ], Company::findOrFail($companyId)->support_settings ?? []);
    }

    public function metrics(int $companyId, Collection $agents, int $sla): array
    {
        $metrics = [];
        foreach ($agents as $agent) {
            $metrics[$agent->id] = ['id' => $agent->uuid, 'name' => $agent->name, 'open' => 0, 'resolved' => 0, 'breached' => 0, 'replySum' => 0, 'replyCount' => 0, 'resolutionSum' => 0];
        }
        Conversation::where('company_id', $companyId)->whereIn('assigned_to', $agents->pluck('id'))
            ->select(['id', 'assigned_to', 'status', 'created_at', 'waiting_since', 'first_inbound_at', 'first_agent_reply_at', 'resolved_at'])->chunkById(1000, function ($conversations) use (&$metrics, $sla) {
                foreach ($conversations as $conversation) {
                    $metric = &$metrics[$conversation->assigned_to];
                    if (in_array($conversation->status, ['open', 'pending'], true)) {
                        $metric['open']++;
                        if ($conversation->waiting_since?->lt(now()->subMinutes($sla))) {
                            $metric['breached']++;
                        }
                    }
                    if ($conversation->first_agent_reply_at && $conversation->first_inbound_at) {
                        $metric['replyCount']++;
                        $metric['replySum'] += max(0, $conversation->first_inbound_at->diffInMinutes($conversation->first_agent_reply_at, false));
                    }
                    if (in_array($conversation->status, ['resolved', 'archived'], true) && $conversation->resolved_at) {
                        $metric['resolved']++;
                        $metric['resolutionSum'] += max(0, $conversation->created_at->diffInMinutes($conversation->resolved_at, false));
                    }
                    unset($metric);
                }
            });

        return array_values(array_map(function ($metric) {
            $metric['firstResponseMinutes'] = $metric['replyCount'] ? round($metric['replySum'] / $metric['replyCount'], 1) : null;
            $metric['resolutionMinutes'] = $metric['resolved'] ? round($metric['resolutionSum'] / $metric['resolved'], 1) : null;
            unset($metric['replySum'], $metric['replyCount'], $metric['resolutionSum']);

            return $metric;
        }, $metrics));
    }

    public function inbound(Conversation $conversation, Message $message): void
    {
        if (! $conversation->company_id) {
            return;
        }
        $settings = $this->settings($conversation->company_id);
        $conversation->forceFill(['first_inbound_at' => $conversation->first_inbound_at ?? $message->sent_at])->save();
        if (! $conversation->waiting_since || in_array($conversation->status, ['resolved', 'archived'], true)) {
            $conversation->forceFill(['waiting_since' => $message->sent_at, 'resolved_at' => null, 'status' => 'open'])->save();
        }
        $this->route($conversation, $settings);
        if (! $settings['hoursEnabled'] || $settings['awayMessage'] === '' || $this->isOpen($settings)) {
            return;
        }
        SendBusinessHoursReply::dispatch($conversation->id)->afterCommit();
    }

    public function awayReply(Conversation $conversation): void
    {
        $settings = $this->settings($conversation->company_id);
        $inbound = $conversation->messages()->where('direction', 'inbound')->max('sent_at');
        if (! $settings['hoursEnabled'] || $settings['awayMessage'] === '' || $this->isOpen($settings) || ! $inbound || now()->diffInHours($inbound, absolute: true) >= 24) {
            return;
        }
        Cache::lock('away-reply:'.$conversation->id, 90)->get(function () use ($conversation, $settings) {
            if ($conversation->messages()->where('origin', 'business-hours')->where('sent_at', '>=', now()->subHours(12))->exists()) {
                return;
            }
            app(CommerceMessageSender::class)->send($conversation, $settings['awayMessage'], null, 'business-hours');
        });
    }

    public function isOpen(array $settings): bool
    {
        $local = now()->timezone($settings['timezone']);
        if (in_array($local->toDateString(), $settings['holidays'], true)) {
            return false;
        }
        $range = $settings['hours'][(string) $local->dayOfWeekIso] ?? null;

        return $range && $local->format('H:i') >= $range['open'] && $local->format('H:i') < $range['close'];
    }

    public function route(Conversation $conversation, ?array $settings = null): void
    {
        $settings ??= $this->settings($conversation->company_id);
        if ($conversation->assigned_to || $settings['routing'] === 'manual') {
            return;
        }
        DB::transaction(function () use ($conversation, $settings) {
            // Serialise routing per company so simultaneous arrivals don't all
            // choose the same apparently least-busy agent.
            $company = Company::whereKey($conversation->company_id)->lockForUpdate()->firstOrFail();
            $conversation->refresh();
            if ($conversation->assigned_to) {
                return;
            }
            $pool = $settings['agents'];
            foreach ($settings['rules'] as $rule) {
                $contact = $conversation->contact;
                $matches = $rule['field'] === 'tag'
                    ? $contact->tags()->where('name', $rule['value'])->exists()
                    : strcasecmp((string) $contact->getAttribute($rule['field']), $rule['value']) === 0;
                if ($matches) {
                    $pool = $rule['agents'];
                    break;
                }
            }
            $users = User::where('company_id', $company->id)->where('status', 'active')
                ->whereIn('uuid', $pool)->permission('conversations.reply')->orderBy('id')->get();
            if ($users->isEmpty()) {
                return;
            }
            if ($settings['routing'] === 'round-robin') {
                $last = (int) ($company->support_settings['lastAgentId'] ?? 0);
                $agent = $users->first(fn ($user) => $user->id > $last) ?? $users->first();
            } else {
                $counts = Conversation::where('company_id', $company->id)->whereIn('status', ['open', 'pending'])
                    ->selectRaw('assigned_to, count(*) as total')->groupBy('assigned_to')->pluck('total', 'assigned_to');
                $agent = $users->sortBy(fn ($user) => $counts[$user->id] ?? 0)->first();
            }
            $conversation->update(['assigned_to' => $agent->id]);
            $company->support_settings = array_replace($company->support_settings ?? [], ['lastAgentId' => $agent->id]);
            $company->save();
        });
    }
}
