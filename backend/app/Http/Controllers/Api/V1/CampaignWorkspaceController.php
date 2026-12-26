<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CampaignRecipientResource;
use App\Models\ApiConnection;
use App\Models\Campaign;
use App\Services\Operations\MessageRecovery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CampaignWorkspaceController extends Controller
{
    private const TOTALS = [
        'audience' => 'campaigns.recipient_count',
        'sent' => 'recipient_counts.sent',
        'delivered' => 'recipient_counts.delivered',
        'read' => 'recipient_counts.read_count',
        'replied' => 'recipient_counts.replied',
        'failed' => 'recipient_counts.failed',
    ];

    public function index(Request $request)
    {
        $this->authorize('viewAny', Campaign::class);
        $company = $request->user()->company_id;
        abort_unless($company, 403);
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'channel' => 'nullable|in:whatsapp,instagram,both', 'sender' => 'nullable|uuid',
            'campaignSearch' => 'nullable|string|max:120',
            'compare' => 'sometimes|array|list|max:2', 'compare.*' => 'required|uuid|distinct',
            'campaign' => 'nullable|uuid', 'day' => 'nullable|date_format:Y-m-d|after_or_equal:from|before_or_equal:to',
            'page' => 'nullable|integer|min:1',
        ]);
        $sender = empty($data['sender']) ? null : ApiConnection::where('company_id', $company)->where('uuid', $data['sender'])->firstOrFail();
        $base = Campaign::where('campaigns.company_id', $company)->whereNull('campaigns.voice_agent_id')->whereNull('campaigns.whatsapp_call_flow_id')
            ->where('campaigns.created_at', '>=', $data['from'].' 00:00:00')->where('campaigns.created_at', '<=', $data['to'].' 23:59:59')
            ->when(! empty($data['channel']), fn ($query) => $query->where('campaigns.channel', $data['channel']))
            ->when($sender, fn ($query) => $query->where(fn ($match) => $match
                ->whereHas('whatsappTemplate', fn ($template) => $template->where('api_connection_id', $sender->id))
                ->orWhereHas('recipients', fn ($recipient) => $recipient->where('api_connection_id', $sender->id))));
        $choices = (clone $base)
            ->when(! empty($data['campaignSearch']), fn ($query) => $query->where('campaigns.name', 'like', '%'.$data['campaignSearch'].'%'))
            ->latest('campaigns.created_at')->limit(40)->get(['campaigns.uuid', 'campaigns.name'])
            ->map(fn (Campaign $row) => ['id' => $row->uuid, 'name' => $row->name]);
        if (! empty($data['campaign']) && ! $choices->contains('id', $data['campaign'])) {
            $option = (clone $base)->where('campaigns.uuid', $data['campaign'])->first(['campaigns.uuid', 'campaigns.name']);
            if ($option) {
                $choices->prepend(['id' => $option->uuid, 'name' => $option->name]);
            }
        }
        $base->when(! empty($data['campaign']), fn ($query) => $query->where('campaigns.uuid', $data['campaign']));
        $report = $this->report($base);
        $grammar = DB::connection()->getQueryGrammar();
        $columns = implode(', ', array_map(fn ($key, $column) => "COALESCE(SUM($column), 0) as ".$grammar->wrap($key), array_keys(self::TOTALS), self::TOTALS));
        $totals = (clone $report)->toBase()->selectRaw("COUNT(*) as campaigns, $columns")->first();
        $trend = (clone $report)->toBase()->selectRaw("DATE(campaigns.created_at) as date, $columns")
            ->groupByRaw('DATE(campaigns.created_at)')->orderBy('date')->get()->map(fn ($row) => ['date' => $row->date, ...$this->numbers($row)]);
        $page = (clone $report)
            ->when(! empty($data['day']), fn ($query) => $query->whereDate('campaigns.created_at', $data['day']))
            ->select('campaigns.*')
            ->selectRaw(implode(', ', array_map(fn ($key, $column) => "COALESCE($column, 0) as ".$grammar->wrap($key), array_keys(self::TOTALS), self::TOTALS)))
            ->with(['whatsappTemplate.apiConnection', 'customerSegment', 'phonebookFolder'])
            ->orderByDesc('campaigns.created_at')->orderByDesc('campaigns.id')->paginate(15);
        $compared = collect();
        if (! empty($data['compare'])) {
            $compared = (clone $report)->whereIn('campaigns.uuid', $data['compare'])
                ->select('campaigns.uuid as id')
                ->selectRaw(implode(', ', array_map(fn ($key, $column) => "COALESCE($column, 0) as ".$grammar->wrap($key), array_keys(self::TOTALS), self::TOTALS)))
                ->toBase()->get()->map(fn ($row) => ['id' => $row->id, 'counts' => $this->numbers($row)]);
        }
        $recorded = DB::table('campaign_recipients')->join('api_connections', 'api_connections.id', '=', 'campaign_recipients.api_connection_id')
            ->where('api_connections.company_id', $company)->whereIn('campaign_id', $page->getCollection()->modelKeys())
            ->select('campaign_id', 'api_connections.uuid as id', 'api_connections.label', 'api_connections.identifier')->distinct()->get()->groupBy('campaign_id');

        return response()->json(['data' => [
            'totals' => ['campaigns' => (int) $totals->campaigns, ...$this->numbers($totals)],
            'trend' => $trend, 'choices' => $choices, 'compared' => $compared,
            'senders' => ApiConnection::where('company_id', $company)->whereIn('channel', ['whatsapp', 'instagram'])->orderBy('label')
                ->get(['uuid', 'label', 'identifier'])->map(fn (ApiConnection $row) => [
                    'id' => $row->uuid, 'label' => $row->label, 'identifier' => $row->identifier,
                ]),
            'campaigns' => $page->getCollection()->map(function (Campaign $row) use ($recorded) {
                $configured = $row->whatsappTemplate?->apiConnection;
                if ($configured?->company_id !== $row->company_id) {
                    $configured = null;
                }

                return [
                    'id' => $row->uuid, 'name' => $row->name, 'channel' => $row->channel, 'status' => $row->status,
                    'createdAt' => $row->created_at?->toIso8601String(), 'scheduledAt' => $row->scheduled_at?->toIso8601String(),
                    'audienceName' => $row->phonebookFolder?->name ?? $row->customerSegment?->name ?? $row->audience_tag,
                    'template' => $row->whatsappTemplate?->name,
                    'canPreflight' => (bool) ($row->phonebook_folder_id || $row->customer_segment_id || filled($row->audience_tag)),
                    'testAvailable' => $row->whatsappTemplate?->status === 'approved',
                    'configuredSender' => $configured ? ['id' => $configured->uuid, 'label' => $configured->label, 'identifier' => $configured->identifier] : null,
                    'senders' => ($recorded->get($row->id) ?? collect())->map(fn ($entry) => ['id' => $entry->id, 'label' => $entry->label, 'identifier' => $entry->identifier])->values(),
                    'counts' => $this->numbers($row),
                ];
            })->values(),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
            'canManage' => $request->user()->can('campaigns.manage'),
            'canRecover' => $request->user()->can('team.manage') && $request->user()->hasRole('admin'),
        ]]);
    }

    private function report(Builder $campaigns): Builder
    {
        $counts = DB::table('campaign_recipients')
            ->whereIn('campaign_id', (clone $campaigns)->select('campaigns.id')->toBase())
            ->select('campaign_id')->groupBy('campaign_id')
            ->selectRaw("SUM(CASE WHEN sent_at IS NOT NULL OR delivered_at IS NOT NULL OR read_at IS NOT NULL OR status IN ('sent','delivered','read','replied') THEN 1 ELSE 0 END) as sent")
            ->selectRaw("SUM(CASE WHEN delivered_at IS NOT NULL OR read_at IS NOT NULL OR status IN ('delivered','read') THEN 1 ELSE 0 END) as delivered")
            ->selectRaw("SUM(CASE WHEN read_at IS NOT NULL OR status = 'read' THEN 1 ELSE 0 END) as read_count")
            ->selectRaw("SUM(CASE WHEN replied_at IS NOT NULL OR status = 'replied' THEN 1 ELSE 0 END) as replied")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed");

        return (clone $campaigns)->leftJoinSub($counts, 'recipient_counts', 'recipient_counts.campaign_id', '=', 'campaigns.id');
    }

    private function numbers(object $row): array
    {
        return array_map(fn ($key) => (int) ($row->{$key} ?? 0), array_combine(array_keys(self::TOTALS), array_keys(self::TOTALS)));
    }

    public function recipients(Request $request, Campaign $campaign, MessageRecovery $recovery)
    {
        $this->authorize('view', $campaign);
        abort_unless($request->user()->company_id && $campaign->company_id === $request->user()->company_id, 404);
        $status = $request->validate(['status' => 'nullable|in:pending,sent,delivered,read,replied,failed', 'page' => 'nullable|integer|min:1'])['status'] ?? null;
        $page = $campaign->recipients()->with(['contact', 'message'])
            ->when($status, fn ($query) => $query->where('status', $status))->latest('id')->paginate(20);
        $canRecover = $request->user()->can('team.manage') && $request->user()->hasRole('admin');

        return response()->json(['data' => [
            'test' => $request->user()->can('campaigns.manage') && $campaign->whatsappTemplate?->status === 'approved'
                ? ['templateId' => $campaign->whatsappTemplate->uuid, 'variables' => $campaign->template_variables ?? (object) [], 'media' => $campaign->attachment_url]
                : null,
            'rows' => $page->getCollection()->map(function ($item) use ($request, $campaign, $canRecover, $recovery) {
                $item->setRelation('campaign', $campaign);
                $failure = $item->status === 'failed' ? $recovery->explain($item) : null;
                return [...(new CampaignRecipientResource($item))->resolve($request),
                    'recovery' => $failure ? [...$failure, 'retryable' => $canRecover && $failure['retryable']] : null];
            })->values(),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]]);
    }
}
