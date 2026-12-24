<?php

namespace App\Jobs;

use App\Services\Messaging\MessagingDriverResolver;
use App\Services\Productivity\SalesWorkflow;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendSalesReminder implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 900;

    public function __construct(public int $reminderId) {}

    public function uniqueId(): string
    {
        return (string) $this->reminderId;
    }

    public function handle(SalesWorkflow $sales, MessagingDriverResolver $resolver): void
    {
        $sales->remind($this->reminderId, $resolver);
    }
}
