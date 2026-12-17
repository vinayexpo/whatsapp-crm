<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\WhatsappTemplateResource;
use App\Models\CampaignRecipient;
use App\Models\Conversation;
use App\Models\DripSequence;
use App\Models\WhatsappTemplate;
use App\Services\Messaging\DripEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DripSequenceController extends Controller
{
    private function access(Request $request): int
    {
        abort_unless($request->user()->can('automations.manage'), 403);
        abort_unless($request->user()->company_id, 422, 'Choose a company workspace.');

        return $request->user()->company_id;
    }

    public function templates(Request $request)
    {
        $companyId = $this->access($request);

        return WhatsappTemplateResource::collection(WhatsappTemplate::where('company_id', $companyId)->where('status', 'approved')->with('apiConnection')->orderBy('name')->limit(500)->get());
    }

    public function index(Request $request)
    {
        $companyId = $this->access($request);
        $items = DripSequence::where('company_id', $companyId)->latest()->limit(100)->get()->map(function ($sequence) {
            return array_merge($sequence->only(['uuid', 'name', 'status', 'keyword', 'steps']), [
                'enrollments' => DB::table('drip_enrollments')->where('drip_sequence_id', $sequence->id)
                    ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            ]);
        });

        return response()->json(['data' => $items]);
    }

    public function save(Request $request, ?DripSequence $dripSequence = null)
    {
        $companyId = $this->access($request);
        abort_if($dripSequence && $dripSequence->company_id !== $companyId, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'status' => ['required', 'in:draft,active,paused'],
            'keyword' => ['nullable', 'string', 'max:100'], 'steps' => ['required', 'array', 'min:1', 'max:30'],
            'steps.*.delayMinutes' => ['required', 'integer', 'min:1', 'max:43200'],
            'steps.*.templateId' => ['required', 'uuid', Rule::exists('whatsapp_templates', 'uuid')->where('company_id', $companyId)->where('status', 'approved')],
            'steps.*.variables' => ['sometimes', 'array'], 'steps.*.variables.*' => ['string', 'max:2000'],
            'steps.*.attachmentUrl' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            'steps.*.attachmentType' => ['sometimes', 'nullable', 'in:image,video,document'],
        ]);
        foreach ($data['steps'] as $index => $step) {
            $template = WhatsappTemplate::where('company_id', $companyId)->where('uuid', $step['templateId'])->firstOrFail();
            $variables = $step['variables'] ?? [];
            preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $template->body, $matches);
            foreach ($matches[1] as $key) {
                abort_unless(trim($variables[$key] ?? '') !== '', 422, 'Step '.($index + 1).' needs a value for template variable '.$key.'.');
            }
            $header = collect($template->components ?? [])->firstWhere('type', 'HEADER');
            if (in_array($header['format'] ?? '', ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                abort_unless(! empty($step['attachmentUrl']), 422, 'Step '.($index + 1).' needs header media.');
            }
            $buttons = collect($template->components ?? [])->firstWhere('type', 'BUTTONS');
            foreach ($buttons['buttons'] ?? [] as $bi => $button) {
                if (($button['type'] ?? '') === 'URL' && str_contains($button['url'] ?? '', '{{1}}')) {
                    abort_unless(trim($variables['button_'.$bi] ?? '') !== '', 422, 'Step '.($index + 1).' needs its website button suffix.');
                }
            }
            $carousel = collect($template->components ?? [])->firstWhere('type', 'CAROUSEL');
            foreach ($carousel['cards'] ?? [] as $ci => $card) {
                abort_unless(filter_var($variables['card_'.$ci.'_media'] ?? '', FILTER_VALIDATE_URL) && str_starts_with($variables['card_'.$ci.'_media'], 'https://'), 422, 'Step '.($index + 1).' needs HTTPS media for each carousel card.');
            }
        }
        if ($dripSequence && $dripSequence->steps !== $data['steps']) {
            abort_if(DB::table('drip_enrollments')->where('drip_sequence_id', $dripSequence->id)->where('status', 'active')->exists(), 422, 'Stop active enrollments before changing sequence steps.');
        }
        $sequence = $dripSequence ?? new DripSequence;
        $sequence->fill($data);
        $sequence->company_id = $companyId;
        $sequence->save();

        return response()->json(['data' => $sequence], $dripSequence ? 200 : 201);
    }

    public function enroll(Request $request, DripSequence $dripSequence, DripEngine $engine)
    {
        $companyId = $this->access($request);
        abort_unless($dripSequence->company_id === $companyId, 404);
        $data = $request->validate(['conversationId' => ['required', 'uuid'], 'consentConfirmed' => ['required', 'accepted']]);
        $conversation = Conversation::where('company_id', $companyId)->where('uuid', $data['conversationId'])->firstOrFail();
        abort_if($conversation->contact->marketing_opted_out_at, 422, 'This contact opted out. Only their START message can resubscribe them.');
        $conversation->contact->forceFill(['marketing_consented_at' => $conversation->contact->marketing_consented_at ?? now()])->save();
        $engine->enroll($dripSequence, $conversation);

        return response()->json(['message' => 'Contact enrolled once. Replies, purchases and opt-outs stop further steps.'], 201);
    }

    public function enrollments(Request $request, DripSequence $dripSequence)
    {
        abort_unless($dripSequence->company_id === $this->access($request), 404);
        $rows = DB::table('drip_enrollments')->where('drip_sequence_id', $dripSequence->id)
            ->join('conversations', 'conversations.id', '=', 'drip_enrollments.conversation_id')
            ->join('contacts', 'contacts.id', '=', 'conversations.contact_id')
            ->select('drip_enrollments.*', 'contacts.name', 'conversations.uuid as conversationId')->latest('drip_enrollments.id')->paginate(50);

        return response()->json($rows);
    }

    public function stop(Request $request, DripSequence $dripSequence)
    {
        abort_unless($dripSequence->company_id === $this->access($request), 404);
        CampaignRecipient::where('status', 'pending')->whereIn('id', DB::table('drip_enrollments')->where('drip_sequence_id', $dripSequence->id)->where('status', 'active')->select('campaign_recipient_id'))
            ->update(['status' => 'failed', 'failure_reason' => 'Sequence stopped by team before submission.']);
        DB::table('drip_enrollments')->where('drip_sequence_id', $dripSequence->id)->where('status', 'active')
            ->update(['status' => 'stopped', 'stop_reason' => 'stopped-by-team', 'updated_at' => now()]);

        return response()->noContent();
    }

    public function destroy(Request $request, DripSequence $dripSequence)
    {
        abort_unless($dripSequence->company_id === $this->access($request), 404);
        abort_if(DB::table('drip_enrollments')->where('drip_sequence_id', $dripSequence->id)->where('status', 'active')->exists(), 422, 'Stop enrollments before deleting this sequence.');
        $dripSequence->delete();

        return response()->noContent();
    }
}
