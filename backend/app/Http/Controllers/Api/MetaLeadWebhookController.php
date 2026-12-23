<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMetaLead;
use App\Models\MetaLeadReceipt;
use App\Models\PaidAdAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetaLeadWebhookController extends Controller
{
    public function verify(Request $request, PaidAdAccount $paidAdAccount): Response
    {
        $settings = $paidAdAccount->lead_settings ?? [];
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        abort_unless(! empty($settings['enabled']) && ! empty($settings['verify_token']) && is_string($token)
            && is_string($challenge) && $request->query('hub_mode') === 'subscribe'
            && hash_equals($settings['verify_token'], $token), 403);

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request, PaidAdAccount $paidAdAccount): Response
    {
        $settings = $paidAdAccount->lead_settings ?? [];
        abort_unless(! empty($settings['enabled']) && ! empty($settings['app_secret']), 403);
        $signature = 'sha256='.hash_hmac('sha256', $request->getContent(), $settings['app_secret']);
        abort_unless(hash_equals($signature, $request->header('X-Hub-Signature-256', '')), 401);
        abort_if(strlen($request->getContent()) > 262144, 413);
        if ($request->input('object') !== 'page') {
            return response()->noContent();
        }

        foreach ((array) $request->input('entry', []) as $entry) {
            if ((string) data_get($entry, 'id') !== $paidAdAccount->page_id) {
                continue;
            }
            foreach ((array) data_get($entry, 'changes', []) as $change) {
                $page = (string) data_get($change, 'value.page_id');
                $form = (string) data_get($change, 'value.form_id');
                $lead = (string) data_get($change, 'value.leadgen_id');
                if (data_get($change, 'field') !== 'leadgen' || $page !== $paidAdAccount->page_id
                    || ! preg_match('/^\d{3,30}$/D', $form) || ! preg_match('/^\d{3,30}$/D', $lead)) {
                    continue;
                }
                $receipt = MetaLeadReceipt::firstOrCreate([
                    'company_id' => $paidAdAccount->company_id, 'page_id' => $page, 'lead_id' => $lead,
                ], ['paid_ad_account_id' => $paidAdAccount->id, 'form_id' => $form, 'status' => 'queued']);
                if ($receipt->status === 'queued' && $receipt->paid_ad_account_id === $paidAdAccount->id) {
                    ImportMetaLead::dispatch($receipt->id)->afterCommit();
                }
            }
        }

        return response()->noContent();
    }
}
