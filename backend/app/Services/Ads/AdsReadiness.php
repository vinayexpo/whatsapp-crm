<?php

namespace App\Services\Ads;

use App\Models\PaidAdAccount;
use Illuminate\Validation\ValidationException;

class AdsReadiness
{
    public function __construct(private MetaAdsClient $client) {}

    public function inspect(PaidAdAccount $account): array
    {
        $checks = [];
        $remote = null;
        $page = null;
        $accountError = null;
        $pageError = null;
        try {
            $remote = $this->client->request($account, 'GET', 'act_'.$account->meta_account_id, [
                'fields' => 'id,account_status,currency,timezone_name,user_tasks',
            ]);
        } catch (ValidationException $error) {
            $accountError = implode(' ', array_merge(...array_values($error->errors())));
        }
        try {
            $page = $this->client->request($account, 'GET', $account->page_id, [
                'fields' => 'id,whatsapp_number,instagram_business_account',
            ]);
        } catch (ValidationException $error) {
            $pageError = implode(' ', array_merge(...array_values($error->errors())));
        }

        $active = $remote && ($remote['id'] ?? '') === 'act_'.$account->meta_account_id && (int) ($remote['account_status'] ?? 0) === 1;
        $advertiser = $remote && (bool) array_intersect($remote['user_tasks'] ?? [], ['ADVERTISE', 'MANAGE']);
        $pageAccessible = $page && ($page['id'] ?? '') === $account->page_id;
        $facebook = $active && $advertiser && $pageAccessible;
        $checks['facebook'] = [
            'ready' => (bool) $facebook,
            'steps' => [
                ['label' => 'Saved ad account ID', 'done' => (bool) $account->meta_account_id],
                ['label' => 'Active ad account with advertiser access', 'done' => (bool) ($active && $advertiser)],
                ['label' => 'Saved Facebook Page ID and Page access', 'done' => (bool) $pageAccessible],
            ],
            'error' => $accountError ?: $pageError,
        ];
        $instagram = $page['instagram_business_account']['id'] ?? null;
        $checks['instagram'] = [
            'ready' => (bool) ($facebook && $account->instagram_id && $instagram === $account->instagram_id),
            'linkedId' => $instagram,
            'steps' => [
                ['label' => 'Complete Facebook setup', 'done' => (bool) $facebook],
                ['label' => 'Link the professional Instagram account to this Facebook Page in Meta', 'done' => (bool) $instagram],
                ['label' => 'Save the matching Instagram account ID in this connection', 'done' => (bool) ($account->instagram_id && $account->instagram_id === $instagram)],
            ],
            'error' => $pageError,
        ];
        $number = preg_replace('/\D/', '', $page['whatsapp_number'] ?? '');
        $checks['whatsapp'] = [
            'ready' => (bool) ($facebook && $account->whatsapp_number && $account->whatsapp_number === $number),
            'linkedNumber' => $number ?: null,
            'steps' => [
                ['label' => 'Complete Facebook setup', 'done' => (bool) $facebook],
                ['label' => 'Link the intended WhatsApp number to this Facebook Page in Meta', 'done' => $number !== ''],
                ['label' => 'Save the matching WhatsApp number with country code in this connection', 'done' => (bool) ($account->whatsapp_number && $account->whatsapp_number === $number)],
            ],
            'error' => $pageError,
        ];

        $result = ['checkedAt' => now()->toIso8601String(), 'platforms' => $checks];
        $account->forceFill(['readiness' => $result])->save();

        return $result;
    }
}
