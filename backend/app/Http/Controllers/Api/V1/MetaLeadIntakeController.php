<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMetaLead;
use App\Models\Company;
use App\Models\MetaLeadReceipt;
use App\Models\PaidAdAccount;
use App\Models\User;
use App\Services\Ads\MetaAdsClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MetaLeadIntakeController extends Controller
{
    public function show(Request $request, PaidAdAccount $paidAdAccount)
    {
        $this->authorizeAccount($request, $paidAdAccount);
        $settings = $paidAdAccount->lead_settings ?? [];
        $owners = User::where('company_id', $paidAdAccount->company_id)->where('status', 'active')
            ->permission('conversations.reply')->orderBy('name')->get(['id', 'uuid', 'name']);
        $receipts = MetaLeadReceipt::where('company_id', $paidAdAccount->company_id)
            ->where('paid_ad_account_id', $paidAdAccount->id)->latest('id')->limit(25)->get();

        return response()->json(['data' => [
            'attribution' => $this->attribution($paidAdAccount),
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'configured' => ! empty($settings['page_token']) && ! empty($settings['app_secret']) && ! empty($settings['verify_token']),
            'owner' => $owners->firstWhere('id', $settings['owner_id'] ?? null)?->uuid,
            'owners' => $owners->map(fn ($owner) => ['id' => $owner->uuid, 'name' => $owner->name]),
            'webhookPath' => '/api/webhooks/meta-leads/'.$paidAdAccount->uuid,
            'receipts' => $receipts->map(fn ($receipt) => [
                'id' => $receipt->id, 'form' => $receipt->form_id,
                'status' => $receipt->status, 'time' => $receipt->created_at?->toIso8601String(),
                'ad' => $receipt->meta_ad_id, 'campaign' => $receipt->meta_campaign_id,
                'name' => $receipt->lead_details['name'] ?? null,
            ]),
        ]])->header('Cache-Control', 'no-store');
    }

    private function attribution(PaidAdAccount $account)
    {
        $stage = Company::find($account->company_id)?->agent_settings['stage_id'] ?? null;
        $query = DB::table('meta_lead_receipts as leads')
            ->leftJoin('contacts', function ($join) {
                $join->on('contacts.id', '=', 'leads.contact_id')->on('contacts.company_id', '=', 'leads.company_id')->whereNull('contacts.deleted_at');
            })
            ->where('leads.company_id', $account->company_id)->where('leads.paid_ad_account_id', $account->id)
            ->where('leads.created_at', '>=', now()->subDays(90));

        return $query->groupBy('leads.form_id', 'leads.meta_ad_id', 'leads.meta_campaign_id')
            ->selectRaw('leads.form_id as form, leads.meta_ad_id as ad, leads.meta_campaign_id as campaign, COUNT(*) as received')
            ->selectRaw('SUM(CASE WHEN leads.assigned_at IS NOT NULL THEN 1 ELSE 0 END) as assigned')
            ->selectRaw('SUM(CASE WHEN contacts.pipeline_stage_id = ? THEN 1 ELSE 0 END) as qualified', [$stage])
            ->selectRaw("SUM(CASE WHEN EXISTS (SELECT 1 FROM appointments WHERE appointments.company_id = leads.company_id AND appointments.contact_id = leads.contact_id AND appointments.created_at >= leads.created_at AND appointments.status = 'confirmed' AND ". $this->latestSource('appointments').") THEN 1 ELSE 0 END) as booked")
            ->selectRaw("SUM(CASE WHEN EXISTS (SELECT 1 FROM orders WHERE orders.company_id = leads.company_id AND orders.contact_id = leads.contact_id AND orders.created_at >= leads.created_at AND orders.payment_status = 'paid' AND ". $this->latestSource('orders').") THEN 1 ELSE 0 END) as converted")
            ->orderByDesc('received')->limit(100)->get();
    }

    private function latestSource(string $eventTable): string
    {
        return "NOT EXISTS (SELECT 1 FROM meta_lead_receipts newer WHERE newer.company_id = leads.company_id AND newer.contact_id = leads.contact_id AND newer.id > leads.id AND newer.created_at <= {$eventTable}.created_at AND newer.status IN ('imported', 'review'))";
    }

    public function update(Request $request, PaidAdAccount $paidAdAccount)
    {
        $this->authorizeAccount($request, $paidAdAccount);
        $data = $request->validate([
            'enabled' => 'required|boolean', 'owner' => 'nullable|uuid',
            'pageToken' => 'nullable|string|min:20|max:5000',
            'appSecret' => 'nullable|string|min:16|max:128',
            'verifyToken' => 'nullable|string|min:16|max:128',
        ]);
        $owner = empty($data['owner']) ? null : User::where('company_id', $paidAdAccount->company_id)
            ->where('status', 'active')->where('uuid', $data['owner'])->permission('conversations.reply')->firstOrFail();
        DB::transaction(function () use ($paidAdAccount, $data, $owner): void {
            $account = PaidAdAccount::query()->lockForUpdate()->findOrFail($paidAdAccount->id);
            $settings = $account->lead_settings ?? [];
            foreach (['pageToken' => 'page_token', 'appSecret' => 'app_secret', 'verifyToken' => 'verify_token'] as $input => $key) {
                if (! empty($data[$input])) {
                    $settings[$key] = $data[$input];
                }
            }
            abort_if($data['enabled'] && (! $owner || empty($settings['page_token']) || empty($settings['app_secret'])
                || empty($settings['verify_token'])), 422, 'Set the Page token, app secret, verify token and follow-up owner.');
            $account->forceFill(['lead_settings' => [...$settings, 'owner_id' => $owner?->id, 'enabled' => $data['enabled']]])->save();
        });

        return $this->show($request, $paidAdAccount->refresh());
    }

    public function check(Request $request, PaidAdAccount $paidAdAccount, MetaAdsClient $meta)
    {
        $this->authorizeAccount($request, $paidAdAccount);
        $token = $paidAdAccount->lead_settings['page_token'] ?? null;
        abort_unless($token, 422, 'Save the Page access token first.');
        $pageAccount = clone $paidAdAccount;
        $pageAccount->access_token = $token;
        $page = $meta->request($pageAccount, 'GET', 'me', ['fields' => 'id,name']);
        abort_unless((string) ($page['id'] ?? '') === $paidAdAccount->page_id, 422, 'The token must belong to the Facebook Page connected to this ad account.');

        return response()->json(['data' => ['page' => $page['name'] ?? $paidAdAccount->page_id]]);
    }

    public function retry(Request $request, PaidAdAccount $paidAdAccount, int $receipt)
    {
        $this->authorizeAccount($request, $paidAdAccount);
        abort_unless($paidAdAccount->lead_settings['enabled'] ?? false, 422, 'Enable lead intake before retrying.');
        $row = MetaLeadReceipt::where('company_id', $paidAdAccount->company_id)
            ->where('paid_ad_account_id', $paidAdAccount->id)->findOrFail($receipt);
        abort_unless($row->page_id === $paidAdAccount->page_id, 422, 'This lead belongs to a different Page.');
        $changed = MetaLeadReceipt::whereKey($row->id)->whereIn('status', ['failed', 'disabled'])->update(['status' => 'queued', 'updated_at' => now()]);
        abort_unless($changed, 422, 'This receipt is already queued or settled.');
        ImportMetaLead::dispatch($row->id)->afterCommit();

        return response()->json(['data' => ['queued' => true]], 202);
    }

    private function authorizeAccount(Request $request, PaidAdAccount $account): void
    {
        abort_unless($request->user()->company_id && $request->user()->company_id === $account->company_id, 404);
        abort_unless($request->user()->can('ads.manage'), 403);
    }
}
