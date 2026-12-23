<?php

namespace App\Services\Operations;

use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\MetaLeadReceipt;
use App\Models\Message;
use App\Models\User;
use App\Services\Notifications\NotificationDispatchService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class IntegrationMonitor
{
    public function __construct(private NotificationDispatchService $notifications) {}

    public function connection(ApiConnection $connection, array $checks): void
    {
        $failed = collect($checks)->reject(fn ($check) => $check['ok']);
        $failure = $failed->firstWhere('name', 'Provider access') ?? $failed->first();
        if (! $failure && $connection->channel === 'whatsapp' && $this->missingCallbacks($connection)) {
            $failure = ['name' => 'Webhook activity',
                'detail' => 'Several outbound messages were accepted, but no recent webhook was processed. Check the callback and Page or WhatsApp subscription.'];
        }
        $key = 'integration:connection:'.$connection->id;
        if (! $failure) {
            Cache::forget($key.'.observed');
            Cache::forget($key.'.alerted');

            return;
        }
        $previous = Cache::get($key.'.observed');
        Cache::put($key.'.observed', $failure['name'], now()->addHours(2));
        if ($previous !== $failure['name']) {
            return;
        }
        $this->alert($connection->company_id, $key, $connection->label.' needs attention', $failure['detail'], '/operations?tab=health');
    }

    private function missingCallbacks(ApiConnection $connection): bool
    {
        $cutoff = now()->subMinutes(30);
        if ($connection->last_webhook_at?->gt($cutoff)) {
            return false;
        }
        $start = now()->subHours(3);
        if ($connection->last_webhook_at?->gt($start)) {
            $start = $connection->last_webhook_at;
        }

        return Message::where('direction', 'outbound')->whereNotNull('external_message_id')
            ->whereBetween('sent_at', [$start, $cutoff])
            ->whereHas('conversation', fn ($query) => $query->where('company_id', $connection->company_id)->where('api_connection_id', $connection->id))
            ->limit(3)->pluck('id')->count() === 3;
    }

    public function queueLagMinutes(): ?int
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return null;
        }
        $oldest = DB::table('jobs')->where('available_at', '<=', now()->timestamp)
            ->where(fn ($query) => $query->whereNull('reserved_at')->orWhere('reserved_at', '<=', now()->subMinutes(15)->timestamp))
            ->min('available_at');

        return $oldest ? (int) floor((now()->timestamp - (int) $oldest) / 60) : 0;
    }

    public function inspectQueueAndLeads(): void
    {
        $lag = $this->queueLagMinutes();
        if ($lag !== null && $lag >= 15) {
            ApiConnection::query()->where('status', 'connected')->whereNotNull('company_id')->select('company_id')->distinct()
                ->pluck('company_id')->each(fn ($id) => $this->alert($id, 'integration:queue:'.$id, 'Background jobs are delayed',
                    'An available job has waited '.$lag.' minutes. Check queue workers and recent failures.', '/operations?tab=health'));
        }

        $failures = MetaLeadReceipt::query()->whereIn('status', ['failed', 'invalid'])->where('updated_at', '>=', now()->subHours(12))
            ->groupBy('company_id', 'paid_ad_account_id')->get(['company_id', 'paid_ad_account_id']);
        foreach ($failures as $failure) {
            $this->alert($failure->company_id, 'integration:meta-leads:'.$failure->paid_ad_account_id, 'Meta lead intake needs attention',
                'One or more recent submissions failed. Open Lead intake to check the Page token and retry eligible submissions.', '/meta-ads');
        }
    }

    private function alert(?int $companyId, string $key, string $title, string $detail, string $path): void
    {
        if (! $companyId || Company::whereKey($companyId)->value('status') !== 'active' || ! Cache::add($key.'.alerted', true, now()->addHours(12))) {
            return;
        }
        User::where('company_id', $companyId)->where('status', 'active')->permission('team.manage')
            ->each(fn ($user) => $this->notifications->notify($user, 'job_failed', $title, $detail, ['path' => $path]));
    }
}
