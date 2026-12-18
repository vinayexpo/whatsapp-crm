<?php

namespace App\Jobs;

use App\Services\Productivity\CustomerFeedback;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendCustomerSurvey implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 86400;

    public function __construct(public int $surveyId) {}

    public function uniqueId(): string
    {
        return (string) $this->surveyId;
    }

    public function handle(CustomerFeedback $feedback): void
    {
        $feedback->send($this->surveyId);
    }
}
