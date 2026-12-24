<?php

use App\Jobs\ExpireStaleOrderSessions;
use App\Jobs\RecoverCommerceCart;
use App\Jobs\RunMetaAdsTask;
use App\Jobs\SyncCommerceCatalog;
use App\Jobs\SyncExternalStore;
use App\Jobs\VerifyCommercePayments;
use App\Models\CartRecoveryAttempt;
use App\Models\CommerceCart;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\PaidAdAccount;
use App\Models\PaidAdCampaign;
use App\Services\Messaging\DripEngine;
use App\Services\Operations\SupportTelemetry;
use App\Services\Productivity\AppointmentCare;
use App\Services\Productivity\FollowUps;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('campaigns:dispatch')->everyMinute()->withoutOverlapping(60);
Schedule::call(function () {
    \App\Models\ApiConnection::query()->where('status', 'connected')->whereNotNull('company_id')
        ->whereIn('channel', ['whatsapp', 'instagram'])
        ->eachById(fn ($connection) => \App\Jobs\CheckIntegrationHealth::dispatch($connection->id));
    app(\App\Services\Operations\IntegrationMonitor::class)->inspectQueueAndLeads();
})->name('integration-monitoring')->everyFifteenMinutes()->withoutOverlapping();
Schedule::call(function () {
    CommerceStore::where('enabled', true)->where('catalog_sync_enabled', true)->whereNotNull('credentials')
        ->eachById(fn ($store) => SyncExternalStore::dispatch($store->id));
})->name('external-store-catalog')->everyFifteenMinutes()->withoutOverlapping();
Schedule::call(function () {
    CommerceCart::where('status', 'active')->whereNotNull('consented_at')->whereNull('opted_out_at')
        ->whereNotIn('id', CartRecoveryAttempt::select('commerce_cart_id'))
        ->where('activity_at', '<=', now()->subMinutes(30))->where('activity_at', '>=', now()->subDays(7))
        ->eachById(fn ($cart) => RecoverCommerceCart::dispatch($cart->id));
})->name('commerce-cart-recovery')->everyFiveMinutes()->withoutOverlapping();
Schedule::job(new ExpireStaleOrderSessions)->everyFiveMinutes()->withoutOverlapping();
Schedule::call(function () {
    PaidAdCampaign::where('automation->enabled', true)->whereNotNull('remote_id')->eachById(fn ($c) => RunMetaAdsTask::dispatch('guard', $c->id, $c->company_id));
})->name('meta-ads-spend-guard')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(function () {
    PaidAdAccount::where('auto_sync', true)->whereNotNull('verified_at')->eachById(fn ($account) => RunMetaAdsTask::dispatch('sync', $account->id, $account->company_id));
})->name('meta-ads-pull')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('metrics:aggregate-daily')->dailyAt('23:55');
Schedule::command('automations:check-no-reply')->everyFifteenMinutes();
Schedule::call(function () {
    CommerceSetting::where('sync_enabled', true)->eachById(fn ($settings) => SyncCommerceCatalog::dispatch($settings->id));
})->name('commerce-catalog-sync')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(function () {
    CommerceSetting::where('whatsapp_pay_enabled', true)->eachById(fn ($settings) => VerifyCommercePayments::dispatch($settings->company_id));
})->name('commerce-payment-verification')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(fn () => app(DripEngine::class)->tick())->name('drip-sequences')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => DB::table('conversation_presence')->where('last_seen_at', '<', now()->subDay())->delete())->name('expire-inbox-presence')->hourly()->withoutOverlapping();

Schedule::call(fn () => app(SupportTelemetry::class)->escalate())->name('support-escalations')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => app(FollowUps::class)->overdue())->name('follow-up-reminders')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(AppointmentCare::class)->remind())->name('appointment-reminders')->everyMinute()->withoutOverlapping();
Schedule::call(function () {
    DB::table('sales_reminders')->where('status', 'pending')->where('due_at', '<=', now())
        ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => \App\Jobs\SendSalesReminder::dispatch($row->id)));
})->name('sales-reminders')->everyFiveMinutes()->withoutOverlapping();
