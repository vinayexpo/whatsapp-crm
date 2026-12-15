<?php

namespace App\Jobs;

use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\Company;
use App\Services\Commerce\ExternalStoreCatalog;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class SyncExternalStore implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public array $backoff = [60, 300];

    public function __construct(public int $storeId) {}

    public function uniqueId(): string
    {
        return (string) $this->storeId;
    }

    public function handle(ExternalStoreCatalog $catalog): void
    {
        $lock = Cache::lock('store-catalog:'.$this->storeId, 70);
        if (! $lock->get()) {
            $this->release(75);

            return;
        }
        try {
            $store = CommerceStore::find($this->storeId);
            if (! $store || ! $store->enabled || ! $store->catalog_sync_enabled || ! $store->credentials || ! Company::whereKey($store->company_id)->where('status', 'active')->exists()) {
                return;
            }
            if ($catalog->page($store)) {
                self::dispatch($store->id)->delay(now()->addSeconds(2));
            } else {
                $settings = CommerceSetting::where('company_id', $store->company_id)->where('sync_enabled', true)->first();
                if ($settings) {
                    SyncCommerceCatalog::dispatch($settings->id);
                }
            }
        } catch (\Throwable $e) {
            CommerceStore::whereKey($this->storeId)->update(['catalog_error' => 'Store import failed. Check credentials, API permissions, currency and store availability, then retry.']);
            // Provider exceptions can contain token headers: never persist or log their raw request.
            throw new \RuntimeException('External store catalog import failed; check the store connection settings.');
        } finally {
            $lock->release();
        }
    }
}
