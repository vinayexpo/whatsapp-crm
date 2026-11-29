<?php

namespace App\Jobs;

use App\Services\Commerce\CartRecovery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecoverCommerceCart implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public function __construct(public int $cartId) {}

    public function handle(CartRecovery $recovery): void
    {
        $recovery->send($this->cartId);
    }
}
