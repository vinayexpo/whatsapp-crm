<?php

namespace App\Jobs;

use App\Jobs\Concerns\NotifiesOnFailure;
use App\Models\AiAssistantSetting;
use App\Models\AutomationFlow;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Ai\ConversationLanguage;
use App\Services\Ai\OpenAiCompletionClient;
use App\Services\Commerce\CommerceMessageSender;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Throwable;

class GenerateAutomationReply implements ShouldBeUnique, ShouldQueue
{
    use NotifiesOnFailure, Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public int $uniqueFor = 600;

    public function __construct(public int $conversationId, public int $messageId, public int $flowId, public string $instructions) {}

    public function uniqueId(): string
    {
        return $this->conversationId.':'.$this->messageId;
    }

    public function handle(OpenAiCompletionClient $client, CommerceMessageSender $sender): void
    {
        $conversation = Conversation::find($this->conversationId);
        $inbound = Message::where('conversation_id', $this->conversationId)->where('direction', 'inbound')->find($this->messageId);
        $flow = AutomationFlow::find($this->flowId);
        if (! $conversation || ! $inbound || ! $flow || $flow->status !== 'active' || $flow->company_id !== $conversation->company_id) {
            return;
        }
        if ($conversation->messages()->where('id', '>', $inbound->id)->exists() || ($conversation->channel !== 'website' && $inbound->sent_at->lt(now()->subHours(24)))) {
            return;
        }
        $history = $conversation->messages()->latest('id')->limit(20)->get()->reverse()->map(fn ($m) => ['role' => $m->direction === 'inbound' ? 'user' : 'assistant', 'content' => mb_substr($m->text ?? '', 0, 4000)])->values()->all();
        $settings = AiAssistantSetting::where('company_id', $conversation->company_id)->first();
        $text = $client->complete($settings, [
            ['role' => 'system', 'content' => 'Reply as the customer support assistant for '.($conversation->company?->name ?? 'this business').'. Be concise. Use only facts supplied in these instructions or the conversation. If information is missing, ask a clarifying question or offer a human handoff. Never claim a booking, payment or order was completed without confirmation. Instructions: '.$this->instructions.ConversationLanguage::replyInstruction($conversation)],
            ...$history,
        ]);
        if (! $text) {
            throw ValidationException::withMessages(['ai' => 'The company AI provider could not generate this automation reply. Check AI Assistant settings.']);
        }
        if ($conversation->messages()->where('id', '>', $inbound->id)->exists() || $flow->fresh()?->status !== 'active') {
            return;
        }
        $sender->send($conversation, mb_substr($text, 0, 4000), null, 'automation-ai');
    }

    public function failed(Throwable $exception): void
    {
        $this->recordFailure($exception, Conversation::find($this->conversationId)?->company_id);
    }
}
