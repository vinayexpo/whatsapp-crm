<?php

namespace App\Jobs;

use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Jobs\Concerns\NotifiesOnFailure;
use App\Models\ApiConnection;
use App\Models\Chatbot;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Chatbot\ChatbotReplyServiceInterface;
use App\Services\Messaging\MessagingDriverResolver;
use App\Services\Notifications\NotificationDispatchService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Spatie\Permission\Models\Permission;
use Throwable;

class GenerateChatbotInstagramReply implements ShouldQueue
{
    use NotifiesOnFailure, Queueable;

    public function __construct(public int $conversationId, public int $messageId) {}

    public function handle(ChatbotReplyServiceInterface $replyService, MessagingDriverResolver $resolver): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $inboundMessage = Message::query()->find($this->messageId);

        if (! $conversation || ! $inboundMessage || $conversation->channel !== 'instagram') {
            return;
        }

        $connection = ApiConnection::query()
            ->where('company_id', $conversation->company_id)
            ->where('channel', 'instagram')
            ->when($conversation->api_connection_id, fn ($query) => $query->whereKey($conversation->api_connection_id))
            ->where('status', 'connected')
            ->whereNotNull('access_token')
            ->first();

        if (! $connection || ! $connection->access_token || ! $connection->instagram_account_id) {
            return;
        }

        // Skip if another automation action already replied after this inbound message arrived.
        $alreadyReplied = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', $inboundMessage->id)
            ->exists();

        if ($alreadyReplied) {
            return;
        }

        $chatbot = $this->resolveChatbot($conversation, 'instagram');

        if (! $chatbot) {
            return;
        }

        if ($conversation->chatbot_id !== $chatbot->id) {
            $conversation->update(['chatbot_id' => $chatbot->id]);
        }

        $replyText = $replyService->reply($chatbot, $conversation, $inboundMessage->text);

        $outboundMessage = Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'text' => $replyText,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $conversation->update(['last_message_at' => $outboundMessage->sent_at]);

        $externalId = $resolver->forConnection($connection)->send($outboundMessage, $connection ?? new ApiConnection);
        $outboundMessage->update(['external_message_id' => $externalId]);

        if ($inboundMessage->reply_routing) {
            $inboundMessage->update(['reply_routing' => [
                'name' => $chatbot->name,
                'reason' => 'An active chatbot handled this message because no higher-priority rule replied.',
            ]]);
            MessageReceived::dispatch($inboundMessage);
        }

        MessageReceived::dispatch($outboundMessage->load('conversation'));
        ConversationUpdated::dispatch($conversation);

        if ($replyService->isHandoff($replyText)) {
            $this->notifyHandoff($chatbot, $conversation);
        }
    }

    private function resolveChatbot(Conversation $conversation, string $channel): ?Chatbot
    {
        $baseQuery = Chatbot::query()
            ->where('company_id', $conversation->company_id)
            ->where('status', 'active')
            ->whereJsonContains('channels', $channel);

        if ($conversation->api_connection_id) {
            $chatbot = (clone $baseQuery)
                ->where('api_connection_id', $conversation->api_connection_id)
                ->first();

            if ($chatbot) {
                return $chatbot;
            }
        }

        return $baseQuery->whereNull('api_connection_id')->first();
    }

    private function notifyHandoff(Chatbot $chatbot, Conversation $conversation): void
    {
        if (! Permission::where('name', 'chatbots.manage')->exists()) {
            return;
        }

        $dispatchService = app(NotificationDispatchService::class);
        $contactName = $conversation->contact?->name ?? 'a contact';

        User::query()
            ->where('company_id', $chatbot->company_id)
            ->permission('chatbots.manage')
            ->each(fn (User $user) => $dispatchService->notify(
                $user,
                'chatbot_handoff',
                'Chatbot needs human help',
                "\"{$chatbot->name}\" couldn't answer {$contactName} and may need a human follow-up.",
                ['conversationId' => $conversation->uuid],
            ));
    }

    public function failed(Throwable $e): void
    {
        $companyId = Conversation::withoutGlobalScopes()->find($this->conversationId)?->company_id;

        $this->recordFailure($e, $companyId);
    }
}
