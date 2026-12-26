<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\PaginatesRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\CampaignRecipientResource;
use App\Http\Resources\CampaignResource;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\CustomerSegment;
use App\Models\DailyMetric;
use App\Models\PhonebookFolder;
use App\Models\VoiceAgent;
use App\Models\WhatsappCallFlow;
use App\Models\WhatsappTemplate;
use App\Services\Productivity\SegmentAudience;
use App\Services\Campaigns\CampaignPreflight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Campaign::class);

        return CampaignResource::collection(
            Campaign::query()
                ->with(['customerSegment', 'whatsappTemplate', 'phonebookFolder', 'voiceAgent', 'whatsappCallFlow'])
                ->withCount(['recipients as failed_recipients_count' => fn ($q) => $q->where('status', 'failed')])
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
                ->when($request->filled('channel'), fn ($q) => $q->where('channel', $request->query('channel')))
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%'))
                ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
                ->latest('created_at')
                ->paginate($this->perPageFrom($request))
        );
    }

    public function dashboard(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Campaign::class);

        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'channel' => ['nullable', 'in:whatsapp,instagram,both'],
        ]);

        $campaigns = Campaign::query()
            ->when(! empty($data['channel']), fn ($q) => $q->where('channel', $data['channel']))
            ->when(! empty($data['from']), fn ($q) => $q->whereDate('created_at', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->whereDate('created_at', '<=', $data['to']))
            ->get();

        $totals = [
            'campaignCount' => $campaigns->count(),
            'recipientCount' => (int) $campaigns->sum('recipient_count'),
            'deliveredCount' => (int) $campaigns->sum('delivered_count'),
            'readCount' => (int) $campaigns->sum('read_count'),
            'repliedCount' => (int) $campaigns->sum('replied_count'),
        ];
        $totals['deliveryRate'] = $totals['recipientCount'] > 0
            ? round(($totals['deliveredCount'] / $totals['recipientCount']) * 100, 1)
            : 0;
        $totals['readRate'] = $totals['deliveredCount'] > 0
            ? round(($totals['readCount'] / $totals['deliveredCount']) * 100, 1)
            : 0;
        $totals['replyRate'] = $totals['deliveredCount'] > 0
            ? round(($totals['repliedCount'] / $totals['deliveredCount']) * 100, 1)
            : 0;

        $ranked = $campaigns
            ->filter(fn (Campaign $c) => $c->recipient_count > 0)
            ->map(fn (Campaign $c) => [
                'id' => $c->uuid,
                'name' => $c->name,
                'channel' => $c->channel,
                'recipientCount' => $c->recipient_count,
                'deliveredCount' => $c->delivered_count,
                'readCount' => $c->read_count,
                'repliedCount' => $c->replied_count,
                'deliveryRate' => round(($c->delivered_count / $c->recipient_count) * 100, 1),
                'readRate' => $c->delivered_count > 0 ? round(($c->read_count / $c->delivered_count) * 100, 1) : 0,
                'replyRate' => $c->delivered_count > 0 ? round(($c->replied_count / $c->delivered_count) * 100, 1) : 0,
            ])
            ->sortByDesc('deliveryRate')
            ->values();

        $trend = DailyMetric::query()
            ->when(! empty($data['from']), fn ($q) => $q->whereDate('date', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->whereDate('date', '<=', $data['to']))
            ->orderBy('date')
            ->get()
            ->map(fn (DailyMetric $m) => [
                'date' => $m->date->format('Y-m-d'),
                'sent' => $m->whatsapp_sent + $m->instagram_sent,
                'delivered' => $m->delivered,
                'read' => $m->read,
                'replied' => $m->replied,
            ])
            ->values();

        return response()->json([
            'data' => [
                'totals' => $totals,
                'trend' => $trend,
                'topPerformers' => $ranked->take(5)->values(),
                'bottomPerformers' => $ranked->reverse()->take(5)->values(),
            ],
        ]);
    }

    public function preflight(Request $request, CampaignPreflight $planner): JsonResponse
    {
        $this->authorize('create', Campaign::class);
        $companyId = $request->user()->company_id;
        $data = $request->validate([
            ...CampaignPreflight::RULES,
            'issuePage' => 'sometimes|integer|min:1|max:100000',
            'channel' => 'required|in:whatsapp,instagram,both',
            'audienceTag' => 'nullable|string|max:255',
            'phonebookFolderId' => 'nullable|uuid',
            'segmentId' => 'nullable|uuid',
            'templateId' => 'nullable|uuid',
            'templateVariables' => 'nullable|array|max:100',
            'templateVariables.*' => 'nullable|string|max:2000',
        ]);
        abort_unless(count(array_filter([$data['audienceTag'] ?? null, $data['phonebookFolderId'] ?? null, $data['segmentId'] ?? null])) === 1, 422, 'Choose exactly one audience.');
        $base = empty($data['templateId']) ? null : WhatsappTemplate::where('company_id', $companyId)->where('uuid', $data['templateId'])->firstOrFail();
        $folder = empty($data['phonebookFolderId']) ? null : PhonebookFolder::where('company_id', $companyId)->where('uuid', $data['phonebookFolderId'])->firstOrFail();
        $segment = empty($data['segmentId']) ? null : CustomerSegment::where('company_id', $companyId)->where('uuid', $data['segmentId'])->firstOrFail();
        $campaign = new Campaign([
            'channel' => $data['channel'],
            'audience_tag' => $data['audienceTag'] ?? null,
            'phonebook_folder_id' => $folder?->id,
            'customer_segment_id' => $segment?->id,
            'template_variables' => $data['templateVariables'] ?? [],
            'audience_checks' => $planner->configure($companyId, $data, $base),
        ]);
        $campaign->company_id = $companyId;
        $campaign->setRelation('whatsappTemplate', $base);
        return $this->preflightResult($campaign, $planner, (int) ($data['issuePage'] ?? 1));
    }

    public function savedPreflight(Request $request, Campaign $campaign, CampaignPreflight $planner): JsonResponse
    {
        $this->authorize('create', Campaign::class);
        abort_unless($request->user()->company_id && $campaign->company_id === $request->user()->company_id, 404);
        abort_unless($campaign->phonebook_folder_id || $campaign->customer_segment_id || filled($campaign->audience_tag), 422,
            'This campaign has no saved audience to recheck.');
        $page = $request->validate(['issuePage' => 'sometimes|integer|min:1|max:100000'])['issuePage'] ?? 1;

        return $this->preflightResult($campaign, $planner, (int) $page);
    }

    private function preflightResult(Campaign $campaign, CampaignPreflight $planner, int $issuePage): JsonResponse
    {
        $audience = $planner->audience($campaign);
        abort_unless($audience, 422, 'This audience is no longer available.');
        $counts = array_fill_keys(['total', 'eligible', 'fallback', 'opted_out', 'duplicate', 'missing_values', 'missing_language', 'missing_destination', 'sender_mismatch', 'template_unavailable', 'outside_window', 'excluded'], 0);
        $rows = [];
        $issueCount = 0;
        foreach ($planner->decisions($campaign, $audience->orderBy('contacts.id')->lazy(500)) as [$contact, $reason, $template, $fallback]) {
            $counts['total']++;
            $counts[$reason ?? 'eligible']++;
            $counts['fallback'] += (int) $fallback;
            if (($reason || $fallback) && ++$issueCount > ($issuePage - 1) * 50 && count($rows) < 50) {
                $rows[] = ['id' => $contact->uuid, 'name' => $contact->name, 'channel' => $contact->channel, 'language' => $contact->preferred_language, 'reason' => $reason ?? 'fallback', 'template' => $template?->name];
            }
        }

        return response()->json(['data' => ['counts' => $counts, 'rows' => $rows, 'issuePage' => $issuePage, 'issuePages' => max(1, (int) ceil($issueCount / 50))]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Campaign::class);

        $data = $request->validate([
            ...CampaignPreflight::RULES,
            'name' => ['required', 'string', 'max:255'],
            'channel' => ['required_without_all:voiceAgentId,whatsappCallFlowId', 'nullable', 'in:whatsapp,instagram,both'],
            'message' => ['required_without_all:voiceAgentId,whatsappCallFlowId', 'nullable', 'string'],
            'attachmentType' => ['nullable', 'in:image,video'],
            'attachmentUrl' => ['nullable', 'url'],
            'attachmentFile' => ['nullable', 'file', 'mimes:jpg,jpeg,png,gif,webp,mp4,mov,webm', 'max:51200'],
            'audienceTag' => ['required_without_all:phonebookFolderId,segmentId', 'nullable', 'string'],
            'phonebookFolderId' => ['required_without_all:audienceTag,segmentId', 'nullable', 'string'],
            'segmentId' => ['nullable', 'uuid'],
            'scheduledAt' => ['nullable', 'date'],
            'templateId' => ['nullable', 'string'],
            'templateVariables' => ['nullable', 'array'],
            'templateVariables.*' => ['nullable', 'string', 'max:2000'],
            'voiceAgentId' => ['nullable', 'string', 'prohibits:whatsappCallFlowId'],
            'whatsappCallFlowId' => ['nullable', 'string', 'prohibits:voiceAgentId'],
        ]);

        if (! empty($data['attachmentType']) && empty($data['attachmentUrl']) && ! $request->hasFile('attachmentFile')) {
            throw ValidationException::withMessages([
                'attachmentUrl' => 'Provide an attachmentUrl or attachmentFile when attachmentType is set.',
            ]);
        }

        if ((! empty($data['attachmentUrl']) || $request->hasFile('attachmentFile')) && empty($data['attachmentType'])) {
            throw ValidationException::withMessages([
                'attachmentType' => 'attachmentType is required when attaching media.',
            ]);
        }

        $attachmentUrl = $data['attachmentUrl'] ?? null;

        if ($request->hasFile('attachmentFile')) {
            $attachmentUrl = Storage::disk('public')->url(
                $request->file('attachmentFile')->store('campaign-attachments', 'public')
            );
        }

        if (! empty($data['audienceTag']) && ! empty($data['phonebookFolderId'])) {
            throw ValidationException::withMessages([
                'audienceTag' => 'Provide either audienceTag or phonebookFolderId, not both.',
            ]);
        }

        $segment = ! empty($data['segmentId']) ? CustomerSegment::where('company_id', $request->user()->company_id)->where('uuid', $data['segmentId'])->firstOrFail() : null;
        abort_unless(count(array_filter([$data['audienceTag'] ?? null, $data['phonebookFolderId'] ?? null, $data['segmentId'] ?? null])) === 1, 422, 'Choose exactly one audience: tag, phonebook or dynamic segment.');

        $template = null;

        if (! empty($data['templateId'])) {
            $template = WhatsappTemplate::query()->where('uuid', $data['templateId'])->first();

            if (! $template) {
                throw ValidationException::withMessages([
                    'templateId' => 'The selected template could not be found.',
                ]);
            }
        }

        $folder = null;

        if (! empty($data['phonebookFolderId'])) {
            $folder = PhonebookFolder::query()->where('uuid', $data['phonebookFolderId'])->first();

            if (! $folder) {
                throw ValidationException::withMessages([
                    'phonebookFolderId' => 'The selected phonebook folder could not be found.',
                ]);
            }
        }

        $isCallCampaign = ! empty($data['voiceAgentId']) || ! empty($data['whatsappCallFlowId']);

        $voiceAgent = null;

        if (! empty($data['voiceAgentId'])) {
            $voiceAgent = VoiceAgent::query()
                ->where('uuid', $data['voiceAgentId'])
                ->where('company_id', $request->user()->company_id)
                ->first();

            if (! $voiceAgent) {
                throw ValidationException::withMessages([
                    'voiceAgentId' => 'The selected voice agent could not be found.',
                ]);
            }
        }

        $whatsappCallFlow = null;

        if (! empty($data['whatsappCallFlowId'])) {
            $whatsappCallFlow = WhatsappCallFlow::query()
                ->where('uuid', $data['whatsappCallFlowId'])
                ->where('company_id', $request->user()->company_id)
                ->first();

            if (! $whatsappCallFlow) {
                throw ValidationException::withMessages([
                    'whatsappCallFlowId' => 'The selected WhatsApp call flow could not be found.',
                ]);
            }
        }

        $recipientCount = $folder
            ? $folder->contacts()
                ->when(! $isCallCampaign && $data['channel'] !== 'both', fn ($q) => $q->where('channel', $data['channel']))
                ->count()
            : Contact::query()
                ->whereHas('tags', fn ($q) => $q->where('name', ($data['audienceTag'] ?? '')))
                ->when(! $isCallCampaign && $data['channel'] !== 'both', fn ($q) => $q->where('channel', $data['channel']))
                ->count();

        if ($segment) {
            $recipientCount = app(SegmentAudience::class)->query($segment)->when(! $isCallCampaign && ($data['channel'] ?? 'whatsapp') !== 'both', fn ($q) => $q->where('channel', $data['channel'] ?? 'whatsapp'))->count();
        }

        $checks = ! $isCallCampaign && (! empty($data['preflightEnabled']) || ! empty($data['languageTemplates']))
            ? app(CampaignPreflight::class)->configure($request->user()->company_id, $data, $template)
            : null;
        $isImmediate = empty($data['scheduledAt']);

        $campaign = Campaign::query()->create([
            'name' => $data['name'],
            'channel' => $data['channel'] ?? 'whatsapp',
            'status' => $isImmediate ? 'active' : 'scheduled',
            'message' => $data['message'] ?? '',
            'attachment_url' => $attachmentUrl,
            'attachment_type' => $attachmentUrl ? ($data['attachmentType'] ?? null) : null,
            'customer_segment_id' => $segment?->id,
            'audience_tag' => ($folder || $segment) ? null : $data['audienceTag'],
            'phonebook_folder_id' => $folder?->id,
            'recipient_count' => $recipientCount,
            'delivered_count' => 0,
            'read_count' => 0,
            'replied_count' => 0,
            'scheduled_at' => $isImmediate ? now() : $data['scheduledAt'],
            'whatsapp_template_id' => $template?->id,
            'audience_checks' => $checks,
            'template_variables' => $template ? ($data['templateVariables'] ?? []) : null,
            'voice_agent_id' => $voiceAgent?->id,
            'whatsapp_call_flow_id' => $whatsappCallFlow?->id,
        ]);

        return response()->json(['data' => new CampaignResource($campaign)], 201);
    }

    public function recipients(Campaign $campaign): AnonymousResourceCollection
    {
        $this->authorize('view', $campaign);

        return CampaignRecipientResource::collection(
            $campaign->recipients()
                ->with('contact')
                ->latest('id')
                ->get()
        );
    }

    public function destroy(Campaign $campaign): JsonResponse
    {
        $this->authorize('delete', $campaign);

        $campaign->delete();

        return response()->json(null, 204);
    }
}
