<?php

namespace App\Jobs;

use App\Models\ApiConnection;
use App\Services\Operations\ConnectionHealth;
use App\Services\Operations\IntegrationMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckIntegrationHealth implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 1800;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(ConnectionHealth $health, IntegrationMonitor $monitor): void
    {
        $connection = ApiConnection::whereKey($this->connectionId)->where('status', 'connected')->first();
        if ($connection && $connection->company_id && \App\Models\Company::whereKey($connection->company_id)->where('status', 'active')->exists()) {
            $monitor->connection($connection, $health->check($connection));
        }
    }
}
