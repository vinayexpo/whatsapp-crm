<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\PaginatesRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Services\Ai\ConversationLanguage;
use App\Services\Phonebook\ContactSpreadsheetExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Contact::class);

        $query = Contact::query()->with('tags')->orderByDesc('last_interaction_at');
        if ($request->filled('requirement')) {
            $filter = $request->validate(['requirement' => ['required', 'regex:/^[a-z][a-z0-9_]{0,39}$/D'], 'requirementValue' => 'required|string|max:220']);
            $fields = $request->user()->company?->sales_settings['fields'] ?? [];
            abort_unless(collect($fields)->contains('key', $filter['requirement']), 422, 'Choose a configured sales field.');
            $query->where('sales_requirements->'.$filter['requirement'], $filter['requirementValue']);
        }

        if ($request->user()->hasRole('agent')) {
            $query->whereHas('conversations', fn ($q) => $q->where('assigned_to', $request->user()->id));
        }

        $query
            ->when($request->filled('channel'), fn ($q) => $q->where('channel', $request->query('channel')))
            ->when($request->filled('pipelineStage'), fn ($q) => $q->where('pipeline_stage_id', $request->query('pipelineStage')))
            ->when($request->filled('tag'), fn ($q) => $q->whereHas('tags', fn ($t) => $t->where('name', $request->query('tag'))))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->query('search');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('handle', 'like', "%{$search}%"));
            })
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')));

        return ContactResource::collection($query->paginate($this->perPageFrom($request)));
    }

    public function export(Request $request, ContactSpreadsheetExporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', Contact::class);

        $data = $request->validate([
            'format' => ['sometimes', 'in:csv,xlsx'],
        ]);

        $contactsQuery = Contact::query()->orderBy('name');

        if ($request->user()->hasRole('agent')) {
            $contactsQuery->whereHas('conversations', fn ($q) => $q->where('assigned_to', $request->user()->id));
        }

        return $exporter->export($contactsQuery->get(), $data['format'] ?? 'xlsx', 'contacts');
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Contact::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'avatarUrl' => ['nullable', 'string'],
            'channel' => ['required', 'in:whatsapp,instagram'],
            'handle' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'pipelineStage' => ['required', 'exists:pipeline_stages,id'],
            'dealValue' => ['nullable', 'integer', 'min:0'],
        ]);

        $contact = Contact::query()->create([
            'name' => $data['name'],
            'avatar_url' => $data['avatarUrl'] ?? null,
            'channel' => $data['channel'],
            'handle' => $data['handle'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'location' => $data['location'] ?? null,
            'pipeline_stage_id' => $data['pipelineStage'],
            'deal_value' => $data['dealValue'] ?? 0,
            'last_interaction_at' => now(),
            'notes' => [],
            'purchases' => [],
        ]);

        ActivityLog::query()->create([
            'type' => 'contact',
            'description' => "New contact added: {$contact->name}",
            'channel' => $contact->channel,
            'occurred_at' => now(),
        ]);

        return response()->json(['data' => new ContactResource($contact->load('tags'))], 201);
    }

    public function show(Contact $contact): JsonResponse
    {
        $this->authorize('view', $contact);

        return response()->json(['data' => new ContactResource($contact->load('tags'))]);
    }

    public function update(Request $request, Contact $contact): JsonResponse
    {
        $this->authorize('update', $contact);

        $data = $request->validate([
            'whatsappDestination' => ['sometimes', 'required', 'regex:/^[1-9][0-9]{7,14}$/D'],
            'preferredLanguage' => ['sometimes', 'nullable', Rule::in(array_keys(ConversationLanguage::LANGUAGES))],
            'name' => ['sometimes', 'string', 'max:255'],
            'avatarUrl' => ['sometimes', 'nullable', 'string'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dealValue' => ['sometimes', 'integer', 'min:0'],
        ]);

        $map = [
            'preferredLanguage' => 'preferred_language',
            'name' => 'name',
            'avatarUrl' => 'avatar_url',
            'phone' => 'phone',
            'email' => 'email',
            'location' => 'location',
            'dealValue' => 'deal_value',
        ];

        $updates = [];
        foreach ($map as $inputKey => $column) {
            if (array_key_exists($inputKey, $data)) {
                $updates[$column] = $data[$inputKey];
            }
        }

        if (isset($data['whatsappDestination'])) {
            $destination = $data['whatsappDestination'];
            DB::transaction(function () use ($contact, $destination, $updates): void {
                if ($contact->company_id !== null) {
                    Company::query()->lockForUpdate()->findOrFail($contact->company_id);
                }
                $locked = Contact::query()->lockForUpdate()->findOrFail($contact->id);
                $existing = Contact::query()->where('company_id', $locked->company_id)
                    ->where('channel', 'whatsapp')->where('handle', $destination)->whereKeyNot($locked->id)->exists();
                if ($locked->channel !== 'whatsapp' || $existing || preg_match('/^[1-9][0-9]{7,14}$/D', $locked->handle ?? '')) {
                    throw ValidationException::withMessages([
                        'whatsappDestination' => 'Enter an unused WhatsApp number for a contact without a valid WhatsApp destination.',
                    ]);
                }
                $locked->update([...$updates, 'handle' => $destination, 'phone' => $destination]);
            });
            $contact->refresh();
        } else {
            $contact->update($updates);
        }

        return response()->json(['data' => new ContactResource($contact->load('tags'))]);
    }

    public function destroy(Contact $contact): JsonResponse
    {
        $this->authorize('delete', $contact);

        $contact->delete();

        return response()->json(['message' => 'Contact deleted.']);
    }

    public function updatePipelineStage(Request $request, Contact $contact): JsonResponse
    {
        $this->authorize('movePipelineStage', $contact);

        $data = $request->validate([
            'pipelineStage' => ['required', 'exists:pipeline_stages,id'],
            'updatedAt' => ['required', 'date'],
        ]);

        if ($contact->updated_at->notEqualTo($data['updatedAt'])) {
            throw ValidationException::withMessages([
                'updatedAt' => 'This contact was modified by someone else. Please refresh and try again.',
            ]);
        }

        $contact->update(['pipeline_stage_id' => $data['pipelineStage']]);

        $stageName = PipelineStage::query()->find($data['pipelineStage'])?->name ?? $data['pipelineStage'];

        ActivityLog::query()->create([
            'type' => 'pipeline',
            'description' => "{$contact->name} moved to {$stageName}",
            'channel' => $contact->channel,
            'occurred_at' => now(),
        ]);

        return response()->json(['data' => new ContactResource($contact->load('tags'))]);
    }

    public function addTag(Request $request, Contact $contact): JsonResponse
    {
        $this->authorize('manageTags', $contact);

        $data = $request->validate([
            'tag' => ['required', 'string', 'max:255'],
        ]);

        $tag = Tag::query()->firstOrCreate(['name' => $data['tag']]);
        $contact->tags()->syncWithoutDetaching([$tag->id]);

        return response()->json(['data' => new ContactResource($contact->load('tags'))]);
    }
}
