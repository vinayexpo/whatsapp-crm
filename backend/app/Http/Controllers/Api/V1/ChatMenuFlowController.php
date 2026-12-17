<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\PaginatesRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\ChatMenuFlowResource;
use App\Models\ChatMenuFlow;
use App\Services\ChatFlow\ChatMenuFlowGeneratorServiceInterface;
use App\Services\Commerce\TriggerKeywordUniquenessValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class ChatMenuFlowController extends Controller
{
    use PaginatesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ChatMenuFlow::class);

        return ChatMenuFlowResource::collection(
            ChatMenuFlow::query()
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
                ->when($request->filled('channel'), fn ($q) => $q->where('channel', $request->query('channel')))
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%'))
                ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
                ->orderBy('name')
                ->paginate($this->perPageFrom($request))
        );
    }

    public function store(Request $request, TriggerKeywordUniquenessValidator $validator): JsonResponse
    {
        $this->authorize('create', ChatMenuFlow::class);

        $data = $this->validateFlow($request, isUpdate: false);

        $validator->assertNoCommerceCollision($request->user()->company_id, $data['triggerKeyword'] ?? null);

        $flow = ChatMenuFlow::query()->create([
            'name' => $data['name'],
            'channel' => $data['channel'] ?? 'both',
            'status' => $data['status'] ?? 'paused',
            'trigger_keyword' => $data['triggerKeyword'] ?? null,
            'entry_node_id' => $data['entryNodeId'],
            'nodes' => $data['nodes'],
        ]);

        return response()->json(['data' => new ChatMenuFlowResource($flow)], 201);
    }

    public function show(ChatMenuFlow $chatMenuFlow): JsonResponse
    {
        $this->authorize('view', $chatMenuFlow);

        return response()->json(['data' => new ChatMenuFlowResource($chatMenuFlow)]);
    }

    public function update(Request $request, ChatMenuFlow $chatMenuFlow, TriggerKeywordUniquenessValidator $validator): JsonResponse
    {
        $this->authorize('update', $chatMenuFlow);

        $data = $this->validateFlow($request, isUpdate: true);

        if (array_key_exists('triggerKeyword', $data)) {
            $validator->assertNoCommerceCollision($request->user()->company_id, $data['triggerKeyword']);
        }

        $update = [];
        $map = [
            'name' => 'name',
            'channel' => 'channel',
            'status' => 'status',
            'triggerKeyword' => 'trigger_keyword',
            'entryNodeId' => 'entry_node_id',
            'nodes' => 'nodes',
        ];

        foreach ($map as $requestKey => $column) {
            if (array_key_exists($requestKey, $data)) {
                $update[$column] = $data[$requestKey];
            }
        }

        $chatMenuFlow->update($update);

        return response()->json(['data' => new ChatMenuFlowResource($chatMenuFlow)]);
    }

    public function destroy(ChatMenuFlow $chatMenuFlow): JsonResponse
    {
        $this->authorize('delete', $chatMenuFlow);

        $chatMenuFlow->delete();

        return response()->json(['message' => 'Chat menu flow deleted.']);
    }

    public function generate(Request $request, ChatMenuFlowGeneratorServiceInterface $generator): JsonResponse
    {
        $this->authorize('create', ChatMenuFlow::class);

        $data = $request->validate([
            'prompt' => ['required', 'string', 'max:2000'],
        ]);

        $draft = $generator->generate($request->user()->company, $data['prompt']);

        if (! $draft) {
            throw ValidationException::withMessages([
                'prompt' => $generator->lastError()
                    ?? 'Could not generate a menu from that description. Make sure an AI assistant is configured, and try a more specific prompt.',
            ]);
        }

        return response()->json(['data' => $draft]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFlow(Request $request, bool $isUpdate): array
    {
        $required = $isUpdate ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'channel' => ['sometimes', 'in:whatsapp,web,both'],
            'status' => ['sometimes', 'in:active,paused'],
            'triggerKeyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'entryNodeId' => [$required, 'string'],
            'nodes' => [$required, 'array', 'min:1', 'max:100'],
            'nodes.*.id' => ['required_with:nodes', 'string'],
            'nodes.*.position.x' => ['sometimes', 'numeric', 'min:0', 'max:20000'],
            'nodes.*.position.y' => ['sometimes', 'numeric', 'min:0', 'max:20000'],
            'nodes.*.condition.field' => ['required_if:nodes.*.type,condition', 'in:tag,location,pipeline_stage_id,message'],
            'nodes.*.condition.value' => ['required_if:nodes.*.type,condition', 'string', 'max:255'],
            'nodes.*.type' => ['required_with:nodes', 'in:menu,content,condition'],
            // WhatsApp interactive message bodies are capped at 1024 characters by Meta.
            'nodes.*.message' => ['required_with:nodes', 'string', 'max:1024'],
            'nodes.*.mediaUrl' => ['sometimes', 'nullable', 'string'],
            'nodes.*.mediaType' => ['sometimes', 'nullable', 'string'],
            'nodes.*.renderAs' => ['sometimes', 'in:button,list'],
            // WhatsApp caps the list-picker button label at 20 characters.
            'nodes.*.listButtonLabel' => ['sometimes', 'nullable', 'string', 'max:20'],
            'nodes.*.buttons' => ['sometimes', 'array', 'max:10'],
            'nodes.*.buttons.*.id' => ['required_with:nodes.*.buttons', 'string'],
            // Meta caps quick-reply button titles at 20 characters and list-row
            // titles at 24; 20 is used as the single limit shown in the UI so
            // buttons never silently fail once >3 of them switch to list rendering.
            'nodes.*.buttons.*.label' => ['required_with:nodes.*.buttons', 'string', 'max:20'],
            'nodes.*.buttons.*.nextNodeId' => ['required_with:nodes.*.buttons', 'string'],
        ]);

        if (isset($data['nodes'])) {
            $nodes = collect($data['nodes'])->keyBy('id');
            if ($nodes->count() !== count($data['nodes']) || (isset($data['entryNodeId']) && ! $nodes->has($data['entryNodeId']))) {
                throw ValidationException::withMessages(['nodes' => 'Use unique step IDs and an existing first step.']);
            }
            foreach ($nodes as $node) {
                if ($node['type'] === 'condition' && count($node['buttons'] ?? []) !== 2) {
                    throw ValidationException::withMessages(['nodes' => 'Each condition needs a yes and a no branch.']);
                }
                foreach ($node['buttons'] ?? [] as $button) {
                    if (! $nodes->has($button['nextNodeId'])) {
                        throw ValidationException::withMessages(['nodes' => 'Every reply and condition branch must point to an existing step.']);
                    }
                }
            }
            $visit = function (string $id, array $path) use (&$visit, $nodes): void {
                $node = $nodes[$id];
                if ($node['type'] !== 'condition') {
                    return;
                }
                if (in_array($id, $path, true) || count($path) > 30) {
                    throw ValidationException::withMessages(['nodes' => 'Condition branches must reach a message without looping.']);
                }
                foreach ($node['buttons'] as $button) {
                    $visit($button['nextNodeId'], [...$path, $id]);
                }
            };
            foreach ($nodes->keys() as $id) {
                $visit($id, []);
            }
        }

        return $data;
    }
}
