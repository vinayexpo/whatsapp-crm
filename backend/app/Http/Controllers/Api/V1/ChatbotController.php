<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\PaginatesRequests;
use App\Http\Controllers\Controller;
use App\Services\Chatbot\OpenAiChatbotReplyService;
use App\Http\Resources\ChatbotResource;
use App\Models\ApiConnection;
use App\Models\Chatbot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class ChatbotController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Chatbot::class);

        return ChatbotResource::collection(
            Chatbot::query()
                ->with('apiConnection')
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
                ->when($request->filled('channel'), fn ($q) => $q->whereJsonContains('channels', $request->query('channel')))
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%'))
                ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
                ->orderBy('name')
                ->paginate($this->perPageFrom($request))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Chatbot::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,inactive'],
            'allowedOrigins' => ['sometimes', 'nullable', 'array'],
            'allowedOrigins.*' => ['string'],
            'welcomeMessage' => ['sometimes', 'nullable', 'string'],
            'generalFallbackEnabled' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.*' => ['in:website,instagram,whatsapp'],
            'apiConnectionId' => ['sometimes', 'nullable', 'string', 'exists:api_connections,uuid'],
        ]);

        $connectionId = isset($data['apiConnectionId'])
            ? ApiConnection::query()->withoutGlobalScopes()->where('uuid', $data['apiConnectionId'])->value('id')
            : null;

        $this->validateApiConnection($connectionId);

        $chatbot = Chatbot::query()->create([
            'name' => $data['name'],
            'status' => $data['status'] ?? 'active',
            'allowed_origins' => $data['allowedOrigins'] ?? null,
            'welcome_message' => $data['welcomeMessage'] ?? null,
            'general_fallback_enabled' => $data['generalFallbackEnabled'] ?? false,
            'channels' => $data['channels'] ?? ['website'],
            'api_connection_id' => $connectionId,
        ]);

        return response()->json(['data' => new ChatbotResource($chatbot)], 201);
    }

    public function preview(Request $request, Chatbot $chatbot, OpenAiChatbotReplyService $service): JsonResponse
    {
        abort_unless($request->user()->company_id && $chatbot->company_id === $request->user()->company_id, 404);
        $this->authorize('update', $chatbot);
        $data = $request->validate([
            'channel' => 'required|in:website,whatsapp,instagram',
            'message' => 'required|string|max:2000',
            'history' => 'sometimes|array|list|max:10',
            'history.*' => 'required|array:role,content',
            'history.*.role' => 'required|in:user,assistant',
            'history.*.content' => 'required|string|max:4000',
        ]);
        abort_unless(in_array($data['channel'], $chatbot->channels ?? [], true), 422, 'Enable this channel in chatbot settings first.');
        $reply = $service->preview($chatbot, $data['channel'], $data['message'], $data['history'] ?? []);
        abort_unless($reply, 422, 'The AI provider could not return a reply. Check AI settings and usage limits.');

        return response()->json(['data' => ['reply' => mb_substr($reply, 0, 4000)]])->header('Cache-Control', 'no-store');
    }

    public function show(Chatbot $chatbot): JsonResponse
    {
        $this->authorize('view', $chatbot);

        return response()->json(['data' => new ChatbotResource($chatbot)]);
    }

    public function update(Request $request, Chatbot $chatbot): JsonResponse
    {
        $this->authorize('update', $chatbot);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,inactive'],
            'allowedOrigins' => ['sometimes', 'nullable', 'array'],
            'allowedOrigins.*' => ['string'],
            'welcomeMessage' => ['sometimes', 'nullable', 'string'],
            'generalFallbackEnabled' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.*' => ['in:website,instagram,whatsapp'],
            'apiConnectionId' => ['sometimes', 'nullable', 'string', 'exists:api_connections,uuid'],
        ]);

        $connectionId = isset($data['apiConnectionId'])
            ? ApiConnection::query()->withoutGlobalScopes()->where('uuid', $data['apiConnectionId'])->value('id')
            : null;

        $this->validateApiConnection($connectionId, $chatbot->company_id);

        $update = [];
        if (array_key_exists('name', $data)) {
            $update['name'] = $data['name'];
        }
        if (array_key_exists('status', $data)) {
            $update['status'] = $data['status'];
        }
        if (array_key_exists('allowedOrigins', $data)) {
            $update['allowed_origins'] = $data['allowedOrigins'];
        }
        if (array_key_exists('welcomeMessage', $data)) {
            $update['welcome_message'] = $data['welcomeMessage'];
        }
        if (array_key_exists('generalFallbackEnabled', $data)) {
            $update['general_fallback_enabled'] = $data['generalFallbackEnabled'];
        }
        if (array_key_exists('channels', $data)) {
            $update['channels'] = $data['channels'];
        }
        if (array_key_exists('apiConnectionId', $data)) {
            $update['api_connection_id'] = $connectionId;
        }

        $chatbot->update($update);

        return response()->json(['data' => new ChatbotResource($chatbot)]);
    }

    public function destroy(Chatbot $chatbot): JsonResponse
    {
        $this->authorize('delete', $chatbot);

        $chatbot->delete();

        return response()->json(['message' => 'Chatbot deleted.']);
    }

    private function validateApiConnection(?int $apiConnectionId, ?int $chatbotCompanyId = null): void
    {
        if ($apiConnectionId === null) {
            return;
        }

        $connection = ApiConnection::query()->withoutGlobalScopes()->find($apiConnectionId);

        if (! $connection || ! in_array($connection->channel, ['whatsapp', 'instagram'], true)) {
            throw ValidationException::withMessages([
                'apiConnectionId' => 'Select a WhatsApp or Instagram account belonging to this company.',
            ]);
        }

        $companyId = $chatbotCompanyId
            ?? auth()->user()?->company_id
            ?? $connection->company_id;

        if ($companyId !== null && (int) $connection->company_id !== (int) $companyId) {
            throw ValidationException::withMessages([
                'apiConnectionId' => 'The selected messaging account does not belong to this company.',
            ]);
        }
    }
}
