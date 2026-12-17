<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\TeamOperations;
use App\Services\Notifications\NotificationDispatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeamOperationsController extends Controller
{
    private function company(Request $request): int
    {
        abort_unless($request->user()->company_id, 422, 'Select a company workspace first.');

        return $request->user()->company_id;
    }

    public function show(Request $request, TeamOperations $operations)
    {
        abort_unless($request->user()->can('team.manage'), 403);
        $companyId = $this->company($request);
        $agents = User::where('company_id', $companyId)->where('status', 'active')->permission('conversations.reply')->get();

        $sla = $operations->settings($companyId)['slaMinutes'];

        return response()->json(['data' => [
            'settings' => $operations->settings($companyId),
            'agents' => $agents->map(fn ($user) => ['id' => $user->uuid, 'name' => $user->name]),
            'metrics' => $operations->metrics($companyId, $agents, $sla),
            'suppressedContacts' => Contact::where('company_id', $companyId)->whereNotNull('marketing_opted_out_at')->count(),
        ]]);
    }

    public function update(Request $request)
    {
        abort_unless($request->user()->can('team.manage'), 403);
        $companyId = $this->company($request);
        $agentRule = Rule::exists('users', 'uuid')->where('company_id', $companyId)->where('status', 'active');
        $data = $request->validate([
            'routing' => ['required', 'in:manual,round-robin,least-busy'],
            'agents' => ['present', 'array', 'max:200'], 'agents.*' => ['uuid', $agentRule],
            'rules' => ['present', 'array', 'max:50'],
            'rules.*.field' => ['required', 'in:location,tag,pipeline_stage_id'],
            'rules.*.value' => ['required', 'string', 'max:255'],
            'rules.*.agents' => ['required', 'array', 'min:1'], 'rules.*.agents.*' => ['uuid', $agentRule],
            'timezone' => ['required', 'timezone:all'], 'hoursEnabled' => ['required', 'boolean'],
            'hours' => ['present', 'array'], 'hours.*.open' => ['required', 'date_format:H:i'],
            'hours.*.close' => ['required', 'date_format:H:i', 'after:hours.*.open'],
            'holidays' => ['present', 'array', 'max:366'], 'holidays.*' => ['date_format:Y-m-d'],
            'awayMessage' => ['nullable', 'string', 'max:1024'],
            'slaMinutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'messagesPerMinute' => ['required', 'integer', 'min:1', 'max:600'],
        ]);
        foreach (array_keys($data['hours']) as $day) {
            abort_unless(in_array((int) $day, range(1, 7), true), 422, 'Business hours use weekdays 1 through 7.');
        }
        $data['awayMessage'] ??= '';
        $company = Company::findOrFail($companyId);
        $company->support_settings = array_replace($company->support_settings ?? [], $data);
        $company->save();

        return response()->json(['data' => $data]);
    }

    public function collaboration(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);
        abort_unless($conversation->company_id === $request->user()->company_id, 404);
        $notes = DB::table('conversation_notes')->where('conversation_id', $conversation->id)
            ->leftJoin('users', 'users.id', '=', 'conversation_notes.user_id')
            ->select('conversation_notes.*', 'users.name as author', 'users.uuid as authorId')->latest('conversation_notes.id')->limit(100)->get();
        $presence = DB::table('conversation_presence')->join('users', 'users.id', '=', 'conversation_presence.user_id')
            ->where('conversation_id', $conversation->id)->where('last_seen_at', '>', now()->subSeconds(18))
            ->where('users.company_id', $conversation->company_id)->where('users.status', 'active')->where('users.id', '!=', $request->user()->id)
            ->get(['users.uuid as id', 'users.name', 'conversation_presence.typing'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'typing' => (bool) $p->typing]);

        return response()->json(['data' => ['notes' => $notes->map(fn ($note) => [
            'canDelete' => $note->user_id === $request->user()->id || $request->user()->can('team.manage'),
            'id' => $note->id, 'body' => $note->body, 'author' => $note->author ?? 'Former teammate',
            'authorId' => $note->authorId, 'mentions' => json_decode($note->mentions ?? '[]', true), 'createdAt' => $note->created_at,
        ]), 'presence' => $presence, 'waitingSince' => $conversation->waiting_since?->toIso8601String(),
            'slaMinutes' => app(TeamOperations::class)->settings($conversation->company_id)['slaMinutes'],
        ]]);
    }

    public function presence(Request $request, Conversation $conversation)
    {
        $this->authorize('view', $conversation);
        abort_unless($conversation->company_id === $request->user()->company_id, 404);
        $data = $request->validate(['typing' => ['required', 'boolean'], 'leaving' => ['sometimes', 'boolean']]);
        $key = ['conversation_id' => $conversation->id, 'user_id' => $request->user()->id];
        if ($data['leaving'] ?? false) {
            DB::table('conversation_presence')->where($key)->delete();
        } else {
            DB::table('conversation_presence')->upsert([[...$key, 'typing' => $data['typing'], 'last_seen_at' => now()]], ['conversation_id', 'user_id'], ['typing', 'last_seen_at']);
        }

        return response()->noContent();
    }

    public function note(Request $request, Conversation $conversation, NotificationDispatchService $notifications)
    {
        $this->authorize('reply', $conversation);
        abort_unless($conversation->company_id === $request->user()->company_id, 404);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000'], 'mentions' => ['sometimes', 'array', 'max:20'],
            'mentions.*' => ['uuid', Rule::exists('users', 'uuid')->where('company_id', $conversation->company_id)]]);
        DB::table('conversation_notes')->insert(['conversation_id' => $conversation->id, 'user_id' => $request->user()->id,
            'body' => $data['body'], 'mentions' => json_encode($data['mentions'] ?? []), 'created_at' => now(), 'updated_at' => now()]);
        User::where('company_id', $conversation->company_id)->whereIn('uuid', $data['mentions'] ?? [])->each(fn ($user) => $notifications->notify($user, 'automation_triggered', 'Mentioned in an internal note', $request->user()->name.' mentioned you in a conversation.', ['conversationId' => $conversation->uuid, 'contactId' => $conversation->contact->uuid]));

        return response()->json(['message' => 'Private note added.'], 201);
    }

    public function deleteNote(Request $request, Conversation $conversation, int $note)
    {
        $this->authorize('reply', $conversation);
        abort_unless($conversation->company_id === $request->user()->company_id, 404);
        $query = DB::table('conversation_notes')->where('conversation_id', $conversation->id)->where('id', $note);
        $record = (clone $query)->first();
        abort_unless($record, 404);
        abort_unless($record->user_id === $request->user()->id || $request->user()->can('team.manage'), 403);
        $query->delete();

        return response()->noContent();
    }
}
