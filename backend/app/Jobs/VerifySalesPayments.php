<?php

namespace App\Jobs;

use App\Models\SalesQuote;
use App\Services\Productivity\SalesPayments;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifySalesPayments implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $companyId, public string $providerId) {}

    public function handle(SalesPayments $payments): void
    {
        $quote = SalesQuote::where('company_id', $this->companyId)->where('payment_link_id', $this->providerId)->first();
        if ($quote && $quote->status === 'payment_pending') {
            $payments->refresh($quote);
        }
    }
}
