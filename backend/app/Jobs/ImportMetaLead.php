<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\Contact;
use App\Models\FollowUpTask;
use App\Models\MetaLeadReceipt;
use App\Models\PaidAdAccount;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Ads\MetaAdsClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ImportMetaLead implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 1800;

    public function __construct(public int $receiptId) {}

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(MetaAdsClient $client): void
    {
        $receipt = MetaLeadReceipt::find($this->receiptId);
        if (! $receipt || $receipt->status !== 'queued') {
            return;
        }
        $account = PaidAdAccount::where('company_id', $receipt->company_id)->find($receipt->paid_ad_account_id);
        $settings = $account?->lead_settings ?? [];
        if (! $account || $account->page_id !== $receipt->page_id || empty($settings['enabled'])
            || empty($settings['page_token']) || Company::find($receipt->company_id)?->status === 'suspended') {
            $receipt->update(['status' => 'disabled']);

            return;
        }
        $pageAccount = clone $account;
        $pageAccount->access_token = $settings['page_token'];
        $lead = $client->request($pageAccount, 'GET', $receipt->lead_id, ['fields' => 'id,form_id,ad_id,campaign_id,field_data']);
        if ((string) ($lead['id'] ?? '') !== $receipt->lead_id || (string) ($lead['form_id'] ?? '') !== $receipt->form_id
            || ! is_array($lead['field_data'] ?? null)) {
            $receipt->update(['status' => 'invalid']);

            return;
        }

        $fields = collect($lead['field_data'])->filter(fn ($item) => is_array($item) && is_string($item['name'] ?? null))
            ->mapWithKeys(fn ($item) => [strtolower($item['name']) => is_string(data_get($item, 'values.0')) ? trim(mb_substr(data_get($item, 'values.0'), 0, 400)) : '']);
        $name = mb_substr($fields->get('full_name') ?: trim($fields->get('first_name', '').' '.$fields->get('last_name', '')), 0, 255);
        $email = filter_var($fields->get('email'), FILTER_VALIDATE_EMAIL) ?: null;
        $phone = $fields->get('phone_number') ?: $fields->get('phone');
        $digits = is_string($phone) && preg_match('/^\+?[1-9][0-9 ().-]*$/D', $phone) ? preg_replace('/\D/', '', $phone) : '';
        $number = is_string($phone) && str_starts_with($phone, '+') && preg_match('/^[1-9][0-9]{7,14}$/D', $digits) ? $digits : null;

        $adId = preg_match('/^\d{3,30}$/D', (string) ($lead['ad_id'] ?? '')) ? (string) $lead['ad_id'] : null;
        $campaignId = preg_match('/^\d{3,30}$/D', (string) ($lead['campaign_id'] ?? '')) ? (string) $lead['campaign_id'] : null;
        DB::transaction(function () use ($receipt, $settings, $name, $email, $phone, $number, $adId, $campaignId): void {
            $company = Company::query()->lockForUpdate()->findOrFail($receipt->company_id);
            $receipt = MetaLeadReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== 'queued' || $company->status === 'suspended') {
                return;
            }
            $account = PaidAdAccount::where('company_id', $receipt->company_id)->find($receipt->paid_ad_account_id);
            if (! $account || $account->page_id !== $receipt->page_id || ($account->lead_settings ?? []) !== $settings) {
                $receipt->update(['status' => 'disabled']);

                return;
            }
            $stageId = PipelineStage::where('company_id', $company->id)->orderBy('position')->value('id');
            $contact = null;
            if ($number && $stageId) {
                $contact = Contact::where('company_id', $company->id)->where('channel', 'whatsapp')->where('handle', $number)->first();
                if (! $contact) {
                    $contact = new Contact(['channel' => 'whatsapp', 'handle' => $number, 'phone' => $number,
                        'name' => $name ?: $number, 'email' => $email, 'pipeline_stage_id' => $stageId,
                        'deal_value' => 0, 'last_interaction_at' => now(), 'notes' => [], 'purchases' => []]);
                    $contact->company_id = $company->id;
                    $contact->save();
                }
            }
            $owner = User::where('company_id', $company->id)->where('status', 'active')
                ->whereKey($settings['owner_id'] ?? null)->permission('conversations.reply')->first();
            if ($owner) {
                FollowUpTask::create([
                    'company_id' => $company->id, 'contact_id' => $contact?->id, 'owner_id' => $owner->id, 'created_by' => $owner->id,
                    'title' => 'Meta lead follow-up', 'notes' => implode("\n", array_filter([$name, $email, $phone, 'Meta form '.$receipt->form_id])),
                    'status' => 'open', 'due_at' => now()->addHour(),
                ]);
            }
            $receipt->update([
                'meta_ad_id' => $adId, 'meta_campaign_id' => $campaignId, 'assigned_at' => $owner ? now() : null,
                'contact_id' => $contact?->id, 'lead_details' => ['name' => $name, 'email' => $email, 'phone' => $phone],
                'status' => $owner && $contact ? 'imported' : 'review',
            ]);
        }, 3);
    }

    public function failed(): void
    {
        MetaLeadReceipt::whereKey($this->receiptId)->where('status', 'queued')->update(['status' => 'failed']);
    }
}
