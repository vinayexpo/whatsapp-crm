<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiConnection;
use App\Models\AutomationFlow;
use App\Models\CampaignRecipient;
use App\Models\Chatbot;
use App\Models\ChatbotTrainingEntry;
use App\Models\ChatMenuFlow;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\TeamOperations;
use App\Services\Operations\AiGovernance;
use App\Services\Operations\ConnectionHealth;
use App\Services\Operations\MessageRecovery;
use App\Services\Operations\SupportTelemetry;
use App\Services\Operations\WorkflowHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OperationsController extends Controller
{
    private function company(Request $r): int
    {
        abort_unless($r->user()?->can('team.manage'), 403);
        abort_unless($r->user()->company_id, 422, 'Select a company workspace.');

        return $r->user()->company_id;
    }

    public function health(Request $r)
    {
        $id = $this->company($r);

        return response()->json(['data' => ApiConnection::where('company_id', $id)->get()->map(fn ($c) => ['id' => $c->uuid, 'label' => $c->label, 'channel' => $c->channel, 'status' => $c->status, 'lastWebhookAt' => $c->last_webhook_at?->toIso8601String(), 'lastInboundAt' => $c->last_inbound_at?->toIso8601String(), 'checkedAt' => $c->health_checked_at?->toIso8601String(), 'checks' => $c->health_details ?? []])]);
    }

    public function integrationEvidence(Request $request, \App\Services\Operations\IntegrationMonitor $monitor)
    {
        $company = $this->company($request);
        $lastLead = \App\Models\MetaLeadReceipt::where('company_id', $company)->whereIn('status', ['imported', 'review'])->latest('created_at')->first();
        $lastCall = \App\Models\WhatsappCall::where('company_id', $company)->where('status', 'completed')->whereNotNull('meta_call_id')
            ->whereNotNull('ended_at')->latest('ended_at')->first();

        return response()->json(['data' => [
            'lastLeadAt' => $lastLead?->created_at?->toIso8601String(),
            'lastCallAt' => $lastCall?->ended_at?->toIso8601String(),
            'queueLagMinutes' => $monitor->queueLagMinutes(),
            'failedLeads' => \App\Models\MetaLeadReceipt::where('company_id', $company)->whereIn('status', ['failed', 'invalid'])
                ->where('updated_at', '>=', now()->subDay())->count(),
        ]]);
    }

    public function check(Request $r, ApiConnection $apiConnection, ConnectionHealth $health)
    {
        abort_unless($apiConnection->company_id === $this->company($r), 404);

        return response()->json(['data' => $health->check($apiConnection)]);
    }

    public function failures(Request $r, MessageRecovery $recovery)
    {
        $id = $this->company($r);
        $q = CampaignRecipient::whereHas('campaign', fn ($q) => $q->where('company_id', $id))->where('status', 'failed')->with(['campaign', 'contact', 'message'])->latest('id');
        if ($r->filled('campaign')) {
            $filter = $r->validate(['campaign' => 'required|uuid']);
            $q->whereHas('campaign', fn ($campaign) => $campaign->where('uuid', $filter['campaign']));
        }
        if ($r->filled('search')) {
            $search = mb_substr($r->string('search')->toString(), 0, 160);
            $q->where(fn ($q) => $q->where('failure_reason', 'like', '%'.$search.'%')->orWhereHas('campaign', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))->orWhereHas('contact', fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%')));
        }
        $rows = $q->paginate(25);

        return response()->json(['data' => $rows->getCollection()->map(fn ($x) => ['id' => $x->uuid, 'campaign' => $x->campaign?->name, 'contact' => $x->contact?->name, 'phone' => $x->contact?->phone, 'reason' => $x->failure_reason, 'recoveryCount' => $x->recovery_count, ...$recovery->explain($x)]), 'page' => $rows->currentPage(), 'lastPage' => $rows->lastPage(), 'total' => $rows->total()]);
    }

    public function retry(Request $r, MessageRecovery $recovery)
    {
        $id = $this->company($r);
        $d = $r->validate(['recipients' => 'required|array|min:1|max:100', 'recipients.*' => 'required|uuid|distinct']);

        return response()->json(['data' => ['queued' => $recovery->retry($id, $d['recipients'])]]);
    }

    public function workflows(Request $r)
    {
        $id = $this->company($r);

        return response()->json(['data' => ['flows' => AutomationFlow::where('company_id', $id)->get(['uuid', 'name', 'status'])->map(fn ($f) => [...$f->toArray(), 'kind' => 'automation'])->concat(ChatMenuFlow::where('company_id', $id)->get(['uuid', 'name', 'status'])->map(fn ($f) => [...$f->toArray(), 'kind' => 'menu'])), 'conversations' => Conversation::where('company_id', $id)->with('contact:id,name')->latest('last_message_at')->limit(100)->get()->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->contact?->name ?? 'Conversation'])]]);
    }

    public function workflowConflicts(Request $request, WorkflowHistory $history)
    {
        $company = $this->company($request);
        $data = $request->validate(['conversationId' => 'required|uuid', 'message' => 'required|string|max:4000', 'newContact' => 'sometimes|boolean']);
        $conversation = Conversation::where('company_id', $company)->where('uuid', $data['conversationId'])->firstOrFail();

        return response()->json(['data' => $history->overlaps($conversation, $data['message'], $data['newContact'] ?? false)]);
    }

    public function history(Request $r, AutomationFlow $automationFlow)
    {
        abort_unless($automationFlow->company_id === $this->company($r), 404);

        return response()->json(['data' => ['definition' => app(WorkflowHistory::class)->definition($automationFlow), 'revisions' => DB::table('workflow_revisions')->where('automation_flow_id', $automationFlow->id)->latest('id')->limit(50)->get()->map(fn ($v) => ['id' => $v->id, 'definition' => json_decode($v->definition, true), 'createdAt' => $v->created_at]), 'runs' => DB::table('workflow_runs')->where('automation_flow_id', $automationFlow->id)->latest('id')->limit(50)->get()->map(fn ($v) => ['id' => $v->id, 'status' => $v->status, 'steps' => json_decode($v->steps, true), 'createdAt' => $v->created_at])]]);
    }

    public function preview(Request $r, AutomationFlow $automationFlow, WorkflowHistory $history)
    {
        $id = $this->company($r);
        abort_unless($automationFlow->company_id === $id, 404);
        $d = $r->validate(['conversationId' => 'required|uuid', 'message' => 'required|string|max:4000', 'newContact' => 'sometimes|boolean']);
        $c = Conversation::where('company_id', $id)->where('uuid', $d['conversationId'])->firstOrFail();

        return response()->json(['data' => [...$history->preview($automationFlow, $c, $d['message'], $d['newContact'] ?? false), 'conflicts' => $history->overlaps($c, $d['message'], $d['newContact'] ?? false)]]);
    }

    public function restore(Request $r, AutomationFlow $automationFlow, int $revision)
    {
        $id = $this->company($r);
        abort_unless($automationFlow->company_id === $id, 404);
        DB::transaction(function () use ($automationFlow, $revision) {
            $flow = AutomationFlow::whereKey($automationFlow->id)->lockForUpdate()->firstOrFail();
            $v = DB::table('workflow_revisions')->where('automation_flow_id', $flow->id)->where('id', $revision)->first();
            abort_unless($v, 404);
            app(WorkflowHistory::class)->revision($flow);
            // Restoration never activates an old definition automatically.
            $flow->update([...json_decode($v->definition, true), 'status' => 'draft']);
        });

        return response()->json(['message' => 'Revision restored as draft. Preview it before activation.']);
    }

    public function menuHistory(Request $r, ChatMenuFlow $chatMenuFlow)
    {
        abort_unless($chatMenuFlow->company_id === $this->company($r), 404);

        return response()->json(['data' => ['definition' => app(WorkflowHistory::class)->definition($chatMenuFlow), 'revisions' => DB::table('workflow_revisions')->where('chat_menu_flow_id', $chatMenuFlow->id)->latest('id')->limit(50)->get()->map(fn ($v) => ['id' => $v->id, 'definition' => json_decode($v->definition, true), 'createdAt' => $v->created_at]), 'runs' => DB::table('workflow_runs')->where('chat_menu_flow_id', $chatMenuFlow->id)->latest('id')->limit(50)->get()->map(fn ($v) => ['id' => $v->id, 'status' => $v->status, 'steps' => json_decode($v->steps, true), 'createdAt' => $v->created_at])]]);
    }

    public function menuPreview(Request $r, ChatMenuFlow $chatMenuFlow, WorkflowHistory $history)
    {
        $id = $this->company($r);
        abort_unless($chatMenuFlow->company_id === $id, 404);
        $d = $r->validate(['conversationId' => 'required|uuid', 'message' => 'required|string|max:4000']);
        $c = Conversation::where('company_id', $id)->where('uuid', $d['conversationId'])->firstOrFail();

        return response()->json(['data' => [...$history->preview($chatMenuFlow, $c, $d['message']), 'conflicts' => $history->overlaps($c, $d['message'], false)]]);
    }

    public function menuRestore(Request $r, ChatMenuFlow $chatMenuFlow, int $revision)
    {
        abort_unless($chatMenuFlow->company_id === $this->company($r), 404);
        DB::transaction(function () use ($chatMenuFlow, $revision) {
            $flow = ChatMenuFlow::whereKey($chatMenuFlow->id)->lockForUpdate()->firstOrFail();
            $v = DB::table('workflow_revisions')->where('chat_menu_flow_id', $flow->id)->where('id', $revision)->first();
            abort_unless($v, 404);
            $flow->update([...json_decode($v->definition, true), 'status' => 'paused']);
        });

        return response()->json(['message' => 'Menu revision restored and paused.']);
    }

    public function support(Request $r, TeamOperations $ops, SupportTelemetry $telemetry)
    {
        $id = $this->company($r);
        $d = $r->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d|after_or_equal:from']);
        $from = CarbonImmutable::parse($d['from'] ?? now()->subDays(30)->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($d['to'] ?? now()->toDateString())->endOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'Choose a report range of at most 366 days.');

        return response()->json(['data' => ['settings' => $ops->settings($id), 'agents' => User::where('company_id', $id)->where('status', 'active')->permission('conversations.reply')->get(['uuid', 'name'])->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name]), 'metrics' => $telemetry->report($id, $from->toDateTimeString(), $to->toDateTimeString()), 'events' => DB::table('operation_events')->where('company_id', $id)->where('kind', 'sla-escalation')->latest('id')->limit(30)->get(['id', 'kind', 'created_at'])]]);
    }

    public function escalation(Request $r)
    {
        $id = $this->company($r);
        $d = $r->validate(['escalationEnabled' => 'required|boolean', 'escalationReassign' => 'required|boolean', 'escalationAgents' => 'present|array|max:100', 'escalationAgents.*' => ['uuid', Rule::exists('users', 'uuid')->where('company_id', $id)->where('status', 'active')]]);
        abort_if($d['escalationEnabled'] && $d['escalationReassign'] && empty($d['escalationAgents']), 422, 'Select an escalation agent pool.');
        $c = Company::findOrFail($id);
        $c->support_settings = array_replace($c->support_settings ?? [], $d);
        $c->save();

        return response()->json(['data' => $d]);
    }

    public function ai(Request $r, AiGovernance $governance)
    {
        $id = $this->company($r);
        $s = $governance->settings($id);
        $usage = DB::table('ai_usage_records')->where('company_id', $id)->where('created_at', '>=', now()->startOfMonth());

        return response()->json(['data' => ['settings' => $s, 'usage' => ['requests' => (clone $usage)->where('status', '!=', 'blocked')->count(), 'estimatedCost' => (float) (clone $usage)->sum('estimated_cost'), 'inputTokens' => (int) (clone $usage)->sum('input_tokens'), 'outputTokens' => (int) (clone $usage)->sum('output_tokens')], 'records' => DB::table('ai_usage_records')->where('company_id', $id)->latest('id')->paginate(25), 'chatbots' => Chatbot::where('company_id', $id)->get(['id', 'name'])]]);
    }

    public function aiSettings(Request $r, AiGovernance $governance)
    {
        $id = $this->company($r);
        $d = $r->validate(['enabled' => 'required|boolean', 'monthly_requests' => 'required|integer|min:1|max:10000000', 'max_output_tokens' => 'required|integer|min:64|max:16000', 'monthly_budget' => 'required|numeric|min:0|max:1000000', 'input_rate' => 'required|numeric|min:0|max:10000', 'output_rate' => 'required|numeric|min:0|max:10000']);
        abort_if($d['monthly_budget'] > 0 && ($d['input_rate'] <= 0 || $d['output_rate'] <= 0), 422, 'Enter both provider token rates to enforce an estimated cost budget.');
        $governance->settings($id);
        DB::table('ai_operations_settings')->where('company_id', $id)->update([...$d, 'updated_at' => now()]);

        return response()->json(['data' => $d]);
    }

    public function review(Request $r, int $record)
    {
        $id = $this->company($r);
        $d = $r->validate(['review' => 'required|in:helpful,needs-training', 'correction' => 'nullable|string|max:8000', 'chatbotId' => 'nullable|integer', 'addToTraining' => 'sometimes|boolean']);
        DB::transaction(function () use ($id, $record, $d, $r) {
            $row = DB::table('ai_usage_records')->where('company_id', $id)->where('id', $record)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($d['addToTraining'] ?? false) {
                abort_unless(! empty($d['correction']) && ! empty($row->question), 422, 'Provide a corrected answer for this question.');
                $bot = Chatbot::where('company_id', $id)->whereKey($d['chatbotId'] ?? $row->chatbot_id)->firstOrFail();
                ChatbotTrainingEntry::firstOrCreate(['chatbot_id' => $bot->id, 'question' => $row->question, 'answer' => $d['correction']], ['source' => 'manual']);
            }
            DB::table('ai_usage_records')->where('id', $record)->update(['review' => $d['review'], 'correction' => $d['correction'] ?? null, 'reviewed_by' => $r->user()->id, 'updated_at' => now()]);
        });

        return response()->json(['message' => 'Review saved.']);
    }
}
