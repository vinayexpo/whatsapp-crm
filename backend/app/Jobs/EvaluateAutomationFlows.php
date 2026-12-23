<?php

namespace App\Jobs;

use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Jobs\Concerns\NotifiesOnFailure;
use App\Models\ApiConnection;
use App\Models\AutomationFlow;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramComment;
use App\Models\InstagramStoryMention;
use App\Models\Message;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappFlow;
use App\Services\Ai\WorkspaceAgents;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Messaging\AutomationConditions;
use App\Services\Messaging\MessagingDriverResolver;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Operations\WorkflowHistory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Throwable;

class EvaluateAutomationFlows implements ShouldQueue
{
    use NotifiesOnFailure, Queueable;

    public const REPLY_ACTIONS = ['send-message', 'ai-reply', 'send-whatsapp-flow'];

    public function __construct(
        public ?int $conversationId,
        public ?int $messageId,
        public bool $isNewContact,
        public ?int $commentId = null,
        public ?int $storyMentionId = null,
        public bool $isNoReplyCheck = false,
        public bool $routeReply = false,
    ) {}

    public function handle(): void
    {
        $companyId = $this->commentId
            ? InstagramComment::find($this->commentId)?->company_id
            : ($this->storyMentionId ? InstagramStoryMention::find($this->storyMentionId)?->company_id : Conversation::find($this->conversationId)?->company_id);
        $flows = AutomationFlow::query()->where('company_id', $companyId)->where('status', 'active')->get();

        if ($this->commentId) {
            $comment = InstagramComment::query()->find($this->commentId);

            if (! $comment) {
                return;
            }

            foreach ($flows as $flow) {
                if ($this->matchesCommentTrigger($flow, $comment)) {
                    app(WorkflowHistory::class)->execute($flow, null, fn () => $this->runCommentActions($flow, $comment, app(MessagingDriverResolver::class)));
                }
            }

            return;
        }

        if ($this->storyMentionId) {
            $mention = InstagramStoryMention::query()->find($this->storyMentionId);

            if (! $mention) {
                return;
            }

            foreach ($flows as $flow) {
                if ($this->matchesStoryMentionTrigger($flow, $mention)) {
                    app(WorkflowHistory::class)->execute($flow, null, fn () => $this->runStoryMentionActions($flow, $mention, app(MessagingDriverResolver::class)));
                }
            }

            return;
        }

        $conversation = Conversation::query()->find($this->conversationId);

        if ($this->isNoReplyCheck) {
            if (! $conversation || $conversation->agent_paused_at) {
                return;
            }

            $contact = Contact::query()->find($conversation->contact_id);

            foreach ($flows as $flow) {
                if ($this->matchesNoReplyTrigger($flow, $conversation)) {
                    app(WorkflowHistory::class)->execute($flow, $conversation, fn () => $this->runActions($flow, $conversation, $contact));
                }
            }

            return;
        }

        if ($conversation?->agent_paused_at) {
            return;
        }

        $message = Message::query()->find($this->messageId);

        if (! $conversation || ! $message || $message->conversation_id !== $conversation->id) {
            return;
        }

        $contact = Contact::query()->find($conversation->contact_id);

        $matched = $flows->filter(fn ($flow) => $this->matchesTrigger($flow, $conversation, $message));
        if (! ($this->routeReply ?? false)) {
            foreach ($matched as $flow) {
                app(WorkflowHistory::class)->execute($flow, $conversation, fn () => $this->runActions($flow, $conversation, $contact));
            }

            return;
        }

        $matched = $matched->sortBy(fn ($flow) => self::priority($flow, $conversation->channel));
        $winner = $matched->first(fn ($flow) => collect($flow->actions)->contains(
            fn ($action) => in_array($action['type'] ?? null, self::REPLY_ACTIONS, true)
        ));
        $routing = [
            'name' => $winner?->name ?? 'Chatbot fallback',
            'reason' => $winner
                ? match ($winner->trigger['type']) {
                    'keyword' => 'The keyword and contact conditions matched.',
                    'new-contact' => 'This is a new contact and the rule conditions matched.',
                    default => 'The incoming-message rule conditions matched.',
                }
                : 'No matching automation has a reply action. An active chatbot can reply if available.',
        ];

        // Claim before any external send so retrying a partially completed job cannot send a second reply.
        if (Message::query()->whereKey($message->id)->whereNull('reply_routing')
            ->update(['reply_routing' => json_encode($routing, JSON_INVALID_UTF8_SUBSTITUTE)]) !== 1) {
            return;
        }
        MessageReceived::dispatch($message->refresh());

        foreach ($matched as $flow) {
            $canReply = $flow->id === $winner?->id;
            $replyAvailable = $canReply;
            $steps = [];
            foreach ($flow->actions ?? [] as $action) {
                $type = $action['type'] ?? 'unknown';
                $status = $type === 'ai-reply' ? 'queued' : 'attempted';
                if (in_array($type, self::REPLY_ACTIONS, true)) {
                    $status = $replyAvailable ? $status : 'skipped';
                    $replyAvailable = false;
                }
                $steps[] = ['type' => $type, 'status' => $status];
            }
            if ($steps && collect($steps)->every(fn ($step) => $step['status'] === 'skipped')) {
                continue;
            }
            app(WorkflowHistory::class)->execute(
                $flow,
                $conversation,
                fn () => $this->runActions($flow, $conversation, $contact, $canReply),
                $steps,
            );
        }

        if (! $winner) {
            if (app(WorkspaceAgents::class)->handle($conversation, $message)) {
                return;
            }
            match ($conversation->channel) {
                'whatsapp' => GenerateChatbotWhatsAppReply::dispatch($conversation->id, $message->id),
                'instagram' => GenerateChatbotInstagramReply::dispatch($conversation->id, $message->id),
                default => null,
            };
        }
    }

    public static function priority(AutomationFlow $flow, string $channel): array
    {
        return [
            match ($flow->trigger['type'] ?? null) {
                'keyword' => 0,
                'new-contact' => 1,
                default => 2,
            },
            ($flow->trigger['channel'] ?? 'both') === $channel ? 0 : 1,
            -mb_strlen((string) ($flow->trigger['keyword'] ?? '')),
            $flow->id,
        ];
    }

    private function matchesTrigger(AutomationFlow $flow, Conversation $conversation, Message $message): bool
    {
        if ($flow->company_id !== $conversation->company_id || ! app(AutomationConditions::class)->matches($flow->conditions ?? [], $conversation)) {
            return false;
        }
        $trigger = $flow->trigger ?? [];
        $type = $trigger['type'] ?? null;
        $channel = $trigger['channel'] ?? 'both';

        if ($channel !== 'both' && $channel !== $conversation->channel) {
            return false;
        }

        return match ($type) {
            'new-message' => true,
            'new-contact' => $this->isNewContact,
            'keyword' => ! empty($trigger['keyword'])
                && str_contains(mb_strtolower($message->text ?? ''), mb_strtolower($trigger['keyword'])),
            default => false,
        };
    }

    private function matchesCommentTrigger(AutomationFlow $flow, InstagramComment $comment): bool
    {
        $trigger = $flow->trigger ?? [];
        $type = $trigger['type'] ?? null;
        $channel = $trigger['channel'] ?? 'both';

        if ($channel !== 'both' && $channel !== 'instagram') {
            return false;
        }

        return match ($type) {
            'comment-received' => empty($trigger['keyword'])
                || str_contains(strtolower($comment->text ?? ''), strtolower($trigger['keyword'])),
            default => false,
        };
    }

    private function matchesNoReplyTrigger(AutomationFlow $flow, Conversation $conversation): bool
    {
        if ($flow->company_id !== $conversation->company_id || ! app(AutomationConditions::class)->matches($flow->conditions ?? [], $conversation)) {
            return false;
        }
        $trigger = $flow->trigger ?? [];
        $type = $trigger['type'] ?? null;
        $channel = $trigger['channel'] ?? 'both';

        if ($channel !== 'both' && $channel !== $conversation->channel) {
            return false;
        }

        return $type === 'no-reply';
    }

    private function matchesStoryMentionTrigger(AutomationFlow $flow, InstagramStoryMention $mention): bool
    {
        $trigger = $flow->trigger ?? [];
        $type = $trigger['type'] ?? null;
        $channel = $trigger['channel'] ?? 'both';

        if ($channel !== 'both' && $channel !== 'instagram') {
            return false;
        }

        return $type === 'story-mention';
    }

    private function runActions(AutomationFlow $flow, Conversation $conversation, ?Contact $contact, ?bool $canReply = null): void
    {
        foreach ($flow->actions ?? [] as $action) {
            $type = $action['type'] ?? null;
            $value = $action['value'] ?? null;
            if ($canReply !== null && in_array($type, self::REPLY_ACTIONS, true)) {
                if (! $canReply) {
                    continue;
                }
                $canReply = false;
            }

            match ($type) {
                'send-message' => $this->sendMessage($conversation, (string) $value),
                'assign-agent' => $this->assignAgent($conversation, (string) $value),
                'ai-reply' => $this->messageId ? GenerateAutomationReply::dispatch($conversation->id, $this->messageId, $flow->id, (string) $value) : null,
                'notify-team' => $this->notifyTeam($conversation, (string) $value),
                'add-tag' => $this->addTag($contact, (string) $value),
                'move-pipeline-stage' => $contact?->update(['pipeline_stage_id' => $value]),
                'send-whatsapp-flow' => $this->sendWhatsappFlow($conversation, (string) $value, (string) ($action['screenId'] ?? 'START')),
                default => null,
            };
        }

        $flow->update([
            'triggered_count' => $flow->triggered_count + 1,
            'last_triggered_at' => now(),
        ]);

        $this->notifyFlowTriggered($flow);
    }

    private function runCommentActions(AutomationFlow $flow, InstagramComment $comment, MessagingDriverResolver $resolver): void
    {
        foreach ($flow->actions ?? [] as $action) {
            $type = $action['type'] ?? null;
            $value = $action['value'] ?? null;

            match ($type) {
                'send-instagram-dm' => $this->sendInstagramDm($comment, (string) $value, $resolver),
                default => null,
            };
        }

        $flow->update([
            'triggered_count' => $flow->triggered_count + 1,
            'last_triggered_at' => now(),
        ]);

        $this->notifyFlowTriggered($flow);
    }

    private function sendInstagramDm(InstagramComment $comment, string $text, MessagingDriverResolver $resolver): void
    {
        if ($text === '') {
            return;
        }

        $contact = Contact::query()->find($comment->contact_id);

        if (! $contact) {
            return;
        }

        $conversation = Conversation::query()->firstOrCreate(
            ['contact_id' => $contact->id, 'channel' => 'instagram'],
            ['company_id' => $comment->company_id, 'status' => 'open', 'unread_count' => 0],
        );
        if ($conversation->company_id === null) {
            $conversation->company_id = $comment->company_id;
            $conversation->save();
        }

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'text' => $text,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $conversation->update(['last_message_at' => $message->sent_at]);

        $connection = ApiConnection::query()->where('channel', 'instagram')->where('company_id', $comment->company_id)->first();
        $externalId = $resolver->forConnection($connection)->send($message, $connection ?? new ApiConnection);
        $message->update(['external_message_id' => $externalId]);

        $comment->update(['replied_at' => now()]);

        MessageReceived::dispatch($message->load('conversation'));
        ConversationUpdated::dispatch($conversation);
    }

    private function runStoryMentionActions(AutomationFlow $flow, InstagramStoryMention $mention, MessagingDriverResolver $resolver): void
    {
        foreach ($flow->actions ?? [] as $action) {
            $type = $action['type'] ?? null;
            $value = $action['value'] ?? null;

            match ($type) {
                'send-instagram-dm' => $this->sendInstagramDmForMention($mention, (string) $value, $resolver),
                default => null,
            };
        }

        $flow->update([
            'triggered_count' => $flow->triggered_count + 1,
            'last_triggered_at' => now(),
        ]);

        $this->notifyFlowTriggered($flow);
    }

    private function sendInstagramDmForMention(InstagramStoryMention $mention, string $text, MessagingDriverResolver $resolver): void
    {
        if ($text === '') {
            return;
        }

        $contact = Contact::query()->find($mention->contact_id);

        if (! $contact) {
            return;
        }

        $conversation = Conversation::query()->firstOrCreate(
            ['contact_id' => $contact->id, 'channel' => 'instagram'],
            ['company_id' => $mention->company_id, 'status' => 'open', 'unread_count' => 0],
        );
        if ($conversation->company_id === null) {
            $conversation->company_id = $mention->company_id;
            $conversation->save();
        }

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'text' => $text,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $conversation->update(['last_message_at' => $message->sent_at]);

        $connection = ApiConnection::query()->where('channel', 'instagram')->where('company_id', $mention->company_id)->first();
        $externalId = $resolver->forConnection($connection)->send($message, $connection ?? new ApiConnection);
        $message->update(['external_message_id' => $externalId]);

        $mention->update(['replied_at' => now()]);

        MessageReceived::dispatch($message->load('conversation'));
        ConversationUpdated::dispatch($conversation);
    }

    private function sendMessage(Conversation $conversation, string $text): void
    {
        if ($text === '') {
            return;
        }

        if ($conversation->channel === 'whatsapp') {
            $lastInbound = $conversation->messages()->where('direction', 'inbound')->max('sent_at');
            if (! $lastInbound || now()->diffInHours($lastInbound, absolute: true) >= 24) {
                return; // Scheduled follow-ups must use approved-template drips.
            }
        }
        app(CommerceMessageSender::class)->send($conversation, $text);
    }

    private function assignAgent(Conversation $conversation, string $uuid): void
    {
        $agent = User::where('company_id', $conversation->company_id)->where('uuid', $uuid)->where('status', 'active')->permission('conversations.reply')->first();
        if ($agent) {
            $conversation->update(['assigned_to' => $agent->id]);
            ConversationUpdated::dispatch($conversation);
        }
    }

    private function sendWhatsappFlow(Conversation $conversation, string $flowUuid, string $screenId = 'START'): void
    {
        if ($flowUuid === '') {
            return;
        }

        if ($conversation->channel !== 'whatsapp') {
            return;
        }
        $flow = WhatsappFlow::where('company_id', $conversation->company_id)->where('uuid', $flowUuid)->where('status', 'published')->first();
        if (! $flow || ($conversation->api_connection_id && $flow->api_connection_id !== $conversation->api_connection_id)) {
            return;
        }
        $lastInbound = $conversation->messages()->where('direction', 'inbound')->max('sent_at');
        if (! $lastInbound || now()->diffInHours($lastInbound, absolute: true) >= 24) {
            return;
        }
        $connection = $flow->apiConnection;
        $message = Message::create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'status' => 'pending', 'text' => $flow->name, 'sent_at' => now(),
            'interactive_flow' => ['flow_message_version' => '3', 'flow_token' => (string) Str::uuid(), 'flow_id' => $flow->meta_flow_id, 'flow_cta' => 'Open form',
                'flow_action' => 'navigate', 'flow_action_payload' => ['screen' => $flow->definition ? 'SCREEN_0' : $screenId]]]);
        try {
            $external = app(MessagingDriverResolver::class)->forConnection($connection)->send($message, $connection);
            $message->update(['status' => 'sent', 'external_message_id' => $external]);
        } catch (Throwable $e) {
            $message->update(['status' => 'failed']);
            throw $e;
        }
        $conversation->update(['last_message_at' => $message->sent_at]);
        MessageReceived::dispatch($message->load('conversation'));
        ConversationUpdated::dispatch($conversation);
    }

    private function notifyTeam(Conversation $conversation, string $text): void
    {
        User::where('company_id', $conversation->company_id)->where('status', 'active')->permission('conversations.reply')
            ->each(fn ($user) => app(NotificationDispatchService::class)->notify($user, 'automation_triggered', 'Conversation needs attention', $text ?: 'An automation requested a team follow-up.', ['conversationId' => $conversation->uuid, 'contactId' => $conversation->contact->uuid]));
    }

    private function notifyFlowTriggered(AutomationFlow $flow): void
    {
        if (! Permission::where('name', 'automations.manage')->exists()) {
            return;
        }

        $dispatchService = app(NotificationDispatchService::class);

        User::query()
            ->where('company_id', $flow->company_id)
            ->permission('automations.manage')
            ->each(fn (User $user) => $dispatchService->notify(
                $user,
                'automation_triggered',
                'Automation triggered',
                "\"{$flow->name}\" ran automatically.",
                ['automationFlowId' => $flow->uuid],
            ));
    }

    private function addTag(?Contact $contact, string $tagName): void
    {
        if (! $contact || $tagName === '') {
            return;
        }

        $tag = Tag::query()->firstOrCreate(
            ['name' => $tagName, 'company_id' => $contact->company_id],
            ['company_id' => $contact->company_id],
        );
        $contact->tags()->syncWithoutDetaching([$tag->id]);
    }

    public function failed(Throwable $e): void
    {
        $companyId = match (true) {
            $this->commentId !== null => InstagramComment::withoutGlobalScopes()->find($this->commentId)?->company_id,
            $this->storyMentionId !== null => InstagramStoryMention::withoutGlobalScopes()->find($this->storyMentionId)?->company_id,
            default => Conversation::withoutGlobalScopes()->find($this->conversationId)?->company_id,
        };

        $this->recordFailure($e, $companyId);
    }
}
