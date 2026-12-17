<?php

namespace App\Services\Operations;

use App\Models\ApiConnection;
use Illuminate\Support\Facades\Http;

class ConnectionHealth
{
    public function check(ApiConnection $connection): array
    {
        $checks = [];
        $checks[] = ['name' => 'Access token', 'ok' => (bool) $connection->access_token, 'detail' => $connection->access_token ? 'Configured; provider access checked below.' : 'Add the access token in API connections.'];
        $checks[] = ['name' => 'Webhook signature', 'ok' => (bool) $connection->app_secret, 'detail' => $connection->app_secret ? 'App Secret configured.' : 'Add the App Secret from the matching Meta app.'];
        $id = $connection->channel === 'whatsapp' ? $connection->phone_number_id : $connection->instagram_account_id;
        if ($connection->access_token && $id && in_array($connection->channel, ['whatsapp', 'instagram'], true)) {
            try {
                $version = config('services.meta.graph_version', 'v25.0');
                $fields = $connection->channel === 'whatsapp' ? 'id,display_phone_number,verified_name,quality_rating' : 'id,username';
                $r = Http::withToken($connection->access_token)->connectTimeout(5)->timeout(12)->get('https://graph.facebook.com/'.$version.'/'.rawurlencode($id), ['fields' => $fields]);
                $code = (int) $r->json('error.code');
                $detail = $r->successful() ? 'Account is accessible. This does not prove inbound delivery.' : match ($code) {
                    190 => 'Token is expired or invalid. Reconnect this account.',10,200 => 'Permission denied. Check app permissions and assigned business assets.', default => 'Provider rejected the check (HTTP '.$r->status().', code '.$code.'). Check account ID and access.'
                };
                $checks[] = ['name' => 'Provider access', 'ok' => $r->successful(), 'detail' => $detail];
                if ($connection->channel === 'whatsapp' && $connection->waba_id) {
                    $apps = Http::withToken($connection->access_token)->connectTimeout(5)->timeout(12)->get('https://graph.facebook.com/'.$version.'/'.rawurlencode($connection->waba_id).'/subscribed_apps');
                    $checks[] = ['name' => 'Webhook subscription', 'ok' => $apps->successful() && count($apps->json('data', [])) > 0, 'detail' => $apps->successful() && count($apps->json('data', [])) > 0 ? 'At least one app subscribed. Confirm the matching app and callback in Meta.' : 'Could not confirm a subscribed app. Check WABA access and webhook subscription.'];
                }
            } catch (\Throwable) {
                $checks[] = ['name' => 'Provider access', 'ok' => false, 'detail' => 'Provider could not be reached. Retry the check; no messages were sent.'];
            }
        } else {
            $checks[] = ['name' => 'Provider access', 'ok' => false, 'detail' => 'Configure a token and account ID before checking.'];
        }
        $connection->forceFill(['health_checked_at' => now(), 'health_details' => $checks])->save();

        return $checks;
    }
}
