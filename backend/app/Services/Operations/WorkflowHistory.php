<?php

namespace App\Services\Operations;

use App\Jobs\EvaluateAutomationFlows;
use App\Models\AutomationFlow;
use App\Models\ChatMenuFlow;
use App\Models\Conversation;
use App\Models\Chatbot;
use App\Models\DripSequence;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\AutomationConditions;
use Illuminate\Support\Facades\DB;

class WorkflowHistory
{
    public function definition(AutomationFlow|ChatMenuFlow $flow): array
    {
        return $flow->only($flow instanceof ChatMenuFlow ? ['name', 'channel', 'trigger_keyword', 'entry_node_id', 'nodes'] : ['name', 'description', 'trigger', 'conditions', 'actions']);
    }

    public function revision(AutomationFlow|ChatMenuFlow $flow): void
    {
        DB::table('workflow_revisions')->insert(['company_id' => $flow->company_id, ($flow instanceof ChatMenuFlow ? 'chat_menu_flow_id' : 'automation_flow_id') => $flow->id, 'user_id' => auth()->id(), 'definition' => json_encode($this->definition($flow)), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function created(AutomationFlow|ChatMenuFlow $flow): void
    {
        if ($flow->company_id) {
            $this->revision($flow);
        }
    }

    public function updating(AutomationFlow|ChatMenuFlow $flow): void
    {
        if (! $flow->company_id) {
            return;
        }
        if (! $flow->isDirty(['name', 'description', 'trigger', 'conditions', 'actions', 'nodes', 'entry_node_id', 'trigger_keyword', 'channel'])) {
            return;
        }
        $old = $flow->replicate();
        $old->setRawAttributes($flow->getRawOriginal());
        $old->id = $flow->id;
        $this->revision($old);
    }

    public function updated(AutomationFlow|ChatMenuFlow $flow): void
    {
        if ($flow->company_id && $flow->wasChanged(['name', 'description', 'trigger', 'conditions', 'actions', 'nodes', 'entry_node_id', 'trigger_keyword', 'channel'])) {
            $this->revision($flow);
        }
    }

    public function preview(AutomationFlow|ChatMenuFlow $flow, Conversation $c, string $message, bool $newContact = false): array
    {
        if ($flow instanceof ChatMenuFlow) {
            return $this->menuPreview($flow, $c, $message);
        }
        $t = $flow->trigger ?? [];
        $type = $t['type'] ?? '';
        $channel = ($t['channel'] ?? 'both') === 'both' || ($t['channel'] ?? null) === $c->channel;
        $keyword = (string) ($t['keyword'] ?? '');
        $trigger = match ($type) {
            'new-message' => true,'keyword' => $keyword !== '' && str_contains(mb_strtolower($message), mb_strtolower($keyword)),'new-contact' => $newContact,default => false
        };
        $conditions = $flow->conditions ?? [];
        // Override only the sample message condition. The real contact supplies all other fields.
        $checks = [];
        foreach ($conditions as $condition) {
            if (($condition['field'] ?? '') === 'messageContains') {
                $value = (string) ($condition['value'] ?? '');
                $ok = ($condition['operator'] ?? 'is') === 'contains' ? str_contains(mb_strtolower($message), mb_strtolower($value)) : strcasecmp($message, $value) === 0;
            } else {
                $ok = app(AutomationConditions::class)->matches([$condition], $c);
            }
            $checks[] = ['field' => $condition['field'] ?? 'unknown', 'matched' => $ok];
        }
        $matched = $channel && $trigger && ! in_array(false, array_column($checks, 'matched'), true);

        return ['matched' => $matched, 'status' => $flow->status, 'triggerMatched' => $channel && $trigger, 'conditions' => $checks, 'steps' => array_map(fn ($a) => ['type' => $a['type'] ?? 'unknown', 'value' => $a['value'] ?? null, 'wouldRun' => $matched], $flow->actions ?? []), 'note' => in_array($type, ['comment-received', 'story-mention', 'no-reply'], true) ? 'This trigger needs its real event; a message preview does not simulate it.' : 'Preview only. No actions were executed. Draft and paused flows do not execute live.'];
    }

    public function overlaps(Conversation $conversation, string $message, bool $newContact): array
    {
        $company = $conversation->company_id;
        $candidates = [];
        foreach (AutomationFlow::where('company_id', $company)->where('status', 'active')->get()
            ->sortBy(fn ($flow) => EvaluateAutomationFlows::priority($flow, $conversation->channel)) as $flow) {
            $preview = $this->preview($flow, $conversation, $message, $newContact);
            $replies = collect($preview['steps'])->contains(fn ($step) => in_array($step['type'], ['send-message', 'ai-reply', 'send-whatsapp-flow'], true));
            if ($preview['matched'] && $replies) {
                $candidates[] = ['kind' => 'Automation', 'name' => $flow->name, 'detail' => 'Trigger and contact conditions match and the flow has a reply action.'];
            }
        }
        foreach (ChatMenuFlow::where('company_id', $company)->where('status', 'active')->whereIn('channel', [$conversation->channel, 'both'])->orderBy('id')->cursor() as $menu) {
            if ($conversation->channel === 'whatsapp' && $this->preview($menu, $conversation, $message)['matched']) {
                array_unshift($candidates, ['kind' => 'Chat menu', 'name' => $menu->name, 'detail' => 'The menu entry keyword matches.']);
                break;
            }
        }
        if (in_array($conversation->channel, ['whatsapp', 'instagram'], true)) {
            $bots = Chatbot::where('company_id', $company)->where('status', 'active')->whereJsonContains('channels', $conversation->channel);
            $bot = $conversation->api_connection_id
                ? (clone $bots)->where('api_connection_id', $conversation->api_connection_id)->first()
                : null;
            $bot ??= $bots->whereNull('api_connection_id')->first();
            if ($bot) {
                $candidates[] = ['kind' => 'AI chatbot', 'name' => $bot->name, 'detail' => 'An active chatbot covers this channel and account. A recorded reply to this message can suppress it.'];
            }
        }
        if ($conversation->channel === 'whatsapp' && $conversation->contact?->marketing_consented_at
            && ! app(MarketingConsent::class)->suppressed($conversation->contact)) {
            foreach (DripSequence::where('company_id', $company)->where('status', 'active')->whereNotNull('keyword')->cursor() as $sequence) {
                if (strcasecmp(trim($sequence->keyword), trim($message)) === 0) {
                    $candidates[] = ['kind' => 'Drip sequence', 'name' => $sequence->name, 'detail' => 'Exact keyword and marketing consent match. This enrolls the customer for a later send.'];
                }
            }
        }

        return [
            'candidates' => $candidates,
            'overlap' => count($candidates) > 1,
            'priority' => 'First eligible immediate reply wins: WhatsApp commerce and menus, then keyword, new-contact and incoming-message rules, then the chatbot. Channel-specific rules and longer keywords take priority within a trigger type. Drips schedule later sends.',
        ];
    }

    public function execute(AutomationFlow|ChatMenuFlow $flow, ?Conversation $conversation, callable $actions, ?array $steps = null): void
    {
        if (! $flow->company_id) {
            $actions();

            return;
        }
        $id = DB::table('workflow_runs')->insertGetId(['company_id' => $flow->company_id, ($flow instanceof ChatMenuFlow ? 'chat_menu_flow_id' : 'automation_flow_id') => $flow->id, 'conversation_id' => $conversation?->id, 'status' => 'running', 'steps' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        try {
            $actions();
            DB::table('workflow_runs')->where('id', $id)->update(['status' => 'completed', 'steps' => json_encode($steps ?? array_map(fn ($a) => ['type' => $a['type'] ?? 'unknown', 'status' => ($a['type'] ?? '') === 'ai-reply' ? 'queued' : 'attempted'], $flow->actions ?? [])), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            DB::table('workflow_runs')->where('id', $id)->update(['status' => 'failed', 'steps' => json_encode([['status' => 'failed', 'detail' => 'Execution failed. Inspect the related conversation/provider result before retrying.']]), 'updated_at' => now()]);
            throw $e;
        }
    }

    private function menuPreview(ChatMenuFlow $flow, Conversation $c, string $message): array
    {
        $nodes = collect($flow->nodes ?? [])->keyBy('id');
        $node = $nodes[$flow->entry_node_id] ?? null;
        $steps = [];
        $seen = [];
        $channel = ($flow->channel === 'both' || $flow->channel === $c->channel || ($flow->channel === 'web' && $c->channel === 'website'));
        $matched = $channel && $flow->trigger_keyword && strcasecmp(trim($message), trim($flow->trigger_keyword)) === 0;
        while ($node && count($steps) < 30 && ! in_array($node['id'], $seen, true)) {
            $seen[] = $node['id'];
            $steps[] = ['type' => $node['type'] ?? 'menu', 'value' => $node['message'] ?? $node['id'], 'wouldRun' => (bool) $matched];
            if (($node['type'] ?? '') !== 'condition') {
                break;
            }
            $condition = $node['condition'] ?? [];
            $value = (string) ($condition['value'] ?? '');
            $yes = match ($condition['field'] ?? '') {
                'tag' => $c->contact->tags()->where('name', $value)->exists(),
                'message' => $value !== '' && str_contains(mb_strtolower($message), mb_strtolower($value)),
                'location','pipeline_stage_id' => strcasecmp((string) $c->contact->getAttribute($condition['field']), $value) === 0,
                default => false,
            };
            $steps[] = ['type' => 'condition', 'value' => $yes ? 'Yes branch' : 'No branch', 'wouldRun' => (bool) $matched];
            $node = $nodes[$node['buttons'][$yes ? 0 : 1]['nextNodeId'] ?? ''] ?? null;
        }

        return ['matched' => (bool) $matched, 'triggerMatched' => (bool) $matched, 'conditions' => [], 'steps' => $steps, 'note' => 'Preview follows the entry and automatic condition branches, stopping at the first customer reply. No messages are sent.'];
    }
}
