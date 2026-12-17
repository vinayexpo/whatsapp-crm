<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Services\Messaging\TeamOperations;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBusinessHoursReply implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public int $timeout = 60;

    public function __construct(public int $conversationId) {}

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(TeamOperations $operations): void
    {
        $conversation = Conversation::find($this->conversationId);
        if ($conversation) {
            $operations->awayReply($conversation);
        }
    }
}
