<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\PaginatesRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Http\Resources\PhonebookFolderResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PhonebookFolder;
use App\Models\PipelineStage;
use App\Services\Phonebook\ContactImportService;
use App\Services\Phonebook\ContactSpreadsheetExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PhonebookFolderController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', PhonebookFolder::class);

        return PhonebookFolderResource::collection(
            PhonebookFolder::query()
                ->withCount('contacts')
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%'))
                ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
                ->orderBy('name')
                ->paginate($this->perPageFrom($request))
        );
    }

    public function contacts(Request $request, PhonebookFolder $phonebookFolder): AnonymousResourceCollection
    {
        $this->authorize('view', $phonebookFolder);

        return ContactResource::collection(
            $phonebookFolder->contacts()->with('tags')->orderByPivot('id', 'desc')->paginate($this->perPageFrom($request))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', PhonebookFolder::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $folder = PhonebookFolder::query()->create(['name' => $data['name']]);

        return response()->json(['data' => new PhonebookFolderResource($folder->loadCount('contacts'))], 201);
    }

    public function show(PhonebookFolder $phonebookFolder): JsonResponse
    {
        $this->authorize('view', $phonebookFolder);

        return response()->json([
            'data' => new PhonebookFolderResource($phonebookFolder->load('contacts.tags')->loadCount('contacts')),
        ]);
    }

    public function update(Request $request, PhonebookFolder $phonebookFolder): JsonResponse
    {
        $this->authorize('update', $phonebookFolder);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $phonebookFolder->update(['name' => $data['name']]);

        return response()->json(['data' => new PhonebookFolderResource($phonebookFolder->loadCount('contacts'))]);
    }

    public function destroy(PhonebookFolder $phonebookFolder): JsonResponse
    {
        $this->authorize('delete', $phonebookFolder);

        $phonebookFolder->delete();

        return response()->json(['message' => 'Phonebook folder deleted.']);
    }

    public function addContacts(Request $request, PhonebookFolder $phonebookFolder): JsonResponse
    {
        $this->authorize('manageContacts', $phonebookFolder);

        $data = $request->validate([
            'contactIds' => ['required', 'array', 'min:1'],
            'contactIds.*' => ['string'],
        ]);

        $contactIds = Contact::query()->whereIn('uuid', $data['contactIds'])->pluck('id');
        $phonebookFolder->contacts()->syncWithoutDetaching($contactIds);

        return response()->json([
            'data' => new PhonebookFolderResource($phonebookFolder->load('contacts.tags')->loadCount('contacts')),
        ]);
    }

    public function addManualContact(Request $request, PhonebookFolder $phonebookFolder): JsonResponse
    {
        $this->authorize('manageContacts', $phonebookFolder);
        $this->authorize('create', Contact::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ().-]*$/'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $handle = preg_replace('/[^0-9]/', '', $data['phone']);
        if (! preg_match('/^[1-9][0-9]{7,14}$/', $handle)) {
            throw ValidationException::withMessages(['phone' => 'Enter a phone number with its country code.']);
        }

        DB::transaction(function () use ($phonebookFolder, $data, $handle): void {
            if ($phonebookFolder->company_id !== null) {
                Company::query()->lockForUpdate()->findOrFail($phonebookFolder->company_id);
            }
            $folder = PhonebookFolder::query()->lockForUpdate()->findOrFail($phonebookFolder->id);
            $contact = Contact::query()->firstOrCreate(
                ['company_id' => $folder->company_id, 'channel' => 'whatsapp', 'handle' => $handle],
                fn () => [
                    'name' => $data['name'],
                    'phone' => $handle,
                    'email' => $data['email'] ?? null,
                    'pipeline_stage_id' => PipelineStage::query()
                        ->where('company_id', $folder->company_id)->orderBy('position')->value('id')
                        ?? PipelineStage::query()->firstOrCreate(
                            ['id' => 'new-lead-'.($folder->company_id ?? 'global')],
                            ['company_id' => $folder->company_id, 'name' => 'New Lead', 'position' => 0, 'color' => '#3B82C4'],
                        )->id,
                    'deal_value' => 0,
                    'last_interaction_at' => now(),
                    'notes' => [],
                    'purchases' => [],
                ],
            );

            $folder->contacts()->syncWithoutDetaching([$contact->id]);
        });

        return response()->json([
            'data' => new PhonebookFolderResource($phonebookFolder->loadCount('contacts')),
        ]);
    }

    public function removeContact(PhonebookFolder $phonebookFolder, Contact $contact): JsonResponse
    {
        $this->authorize('manageContacts', $phonebookFolder);

        $phonebookFolder->contacts()->detach($contact->id);

        return response()->json([
            'data' => new PhonebookFolderResource($phonebookFolder->load('contacts.tags')->loadCount('contacts')),
        ]);
    }

    public function previewImport(Request $request, ContactImportService $importer): JsonResponse
    {
        $this->authorize('create', Contact::class);
        $data = $request->validate([
            ...$this->importOptions(),
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
            'folderId' => ['nullable', 'string'],
            'folderName' => ['nullable', 'string', 'max:255'],
        ]);
        $folder = ! empty($data['folderId']) ? PhonebookFolder::where('uuid', $data['folderId'])->firstOrFail()
            : (! empty($data['folderName']) ? PhonebookFolder::where('name', $data['folderName'])->first() : null);
        if ($folder) {
            $this->authorize('manageContacts', $folder);
        } else {
            $this->authorize('create', PhonebookFolder::class);
        }

        return response()->json(['data' => $importer->import($request->file('file'), $folder, $data, true, $request->user()->company_id)]);
    }

    private function importOptions(): array
    {
        return [
            'mapping' => ['sometimes', 'array:name,channel,handle,phone,email'],
            'mapping.*' => ['required', 'integer', 'min:0', 'max:1000', 'distinct'],
            'countryCode' => ['nullable', 'regex:/^[1-9]\d{0,2}$/D'],
            'nationalLength' => ['nullable', 'integer', 'min:6', 'max:12'],
        ];
    }

    public function import(Request $request, ContactImportService $importer): JsonResponse
    {
        $this->authorize('create', Contact::class);

        $data = $request->validate([
            ...$this->importOptions(),
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
            'folderId' => ['required_without:folderName', 'nullable', 'string'],
            'folderName' => ['required_without:folderId', 'nullable', 'string', 'max:255'],
        ]);

        if (! empty($data['folderId']) && ! empty($data['folderName'])) {
            throw ValidationException::withMessages([
                'folderId' => 'Provide either folderId or folderName, not both.',
            ]);
        }

        [$folder, $summary] = DB::transaction(function () use ($data, $request, $importer): array {
            if (! empty($data['folderId'])) {
                $folder = PhonebookFolder::query()->where('uuid', $data['folderId'])->first();

                if (! $folder) {
                    throw ValidationException::withMessages([
                        'folderId' => 'The selected folder was not found.',
                    ]);
                }

                $this->authorize('manageContacts', $folder);
            } else {
                $this->authorize('create', PhonebookFolder::class);
                $folder = PhonebookFolder::query()->firstOrCreate(['name' => $data['folderName']]);
            }

            $summary = $importer->import($request->file('file'), $folder, $data);

            return [$folder, $summary];
        });

        return response()->json([
            'data' => new PhonebookFolderResource($folder->loadCount('contacts')),
            'summary' => $summary,
        ]);
    }

    public function template(ContactSpreadsheetExporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', PhonebookFolder::class);

        return $exporter->template();
    }

    public function export(Request $request, PhonebookFolder $phonebookFolder, ContactSpreadsheetExporter $exporter): StreamedResponse
    {
        $this->authorize('view', $phonebookFolder);

        $data = $request->validate([
            'format' => ['sometimes', 'in:csv,xlsx'],
        ]);

        $contacts = $phonebookFolder->contacts()->get();
        $filename = 'phonebook-'.str($phonebookFolder->name)->slug();

        return $exporter->export($contacts, $data['format'] ?? 'xlsx', $filename);
    }
}
