<?php

use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\Notification;
use App\Models\User;
use App\Services\Operations\IntegrationMonitor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Cache;

it('alerts only the affected workspace after two matching connection failures', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'status' => 'active']);
    $admin->assignRole('admin');
    $outside = User::factory()->create(['status' => 'active', 'company_id' => Company::factory()->create()->id]);
    $outside->assignRole('admin');
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $company->id, 'channel' => 'whatsapp']);
    Cache::forget('integration:connection:'.$connection->id.'.observed');
    Cache::forget('integration:connection:'.$connection->id.'.alerted');
    $monitor = app(IntegrationMonitor::class);
    $failure = [['name' => 'Provider access', 'ok' => false, 'detail' => 'Token is expired.']];
    $monitor->connection($connection, $failure);
    expect(Notification::count())->toBe(0);
    $monitor->connection($connection, $failure);
    $monitor->connection($connection, $failure);
    $alert = Notification::sole();
    expect($alert->user_id)->toBe($admin->id)->and($alert->company_id)->toBe($company->id);
    $this->actingAs($admin)->getJson('/api/v1/operations/integration-evidence')->assertOk()->assertJsonPath('data.failedLeads', 0);
});
