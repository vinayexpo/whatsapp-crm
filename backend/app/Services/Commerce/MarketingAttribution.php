<?php

namespace App\Services\Commerce;

use App\Models\Campaign;
use App\Models\CommerceStore;
use App\Models\MarketingLink;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarketingAttribution
{
    public function link(int $companyId, string $destination, ?int $campaignId = null, ?int $cartId = null): MarketingLink
    {
        $host = strtolower(parse_url($destination, PHP_URL_HOST) ?? '');
        abort_unless(parse_url($destination, PHP_URL_SCHEME) === 'https' && ! parse_url($destination, PHP_URL_USER) && ! parse_url($destination, PHP_URL_PORT) &&
            CommerceStore::where('company_id', $companyId)->where('domain', $host)->where('enabled', true)->exists(), 422, 'Use an HTTPS destination on an enabled store domain.');
        if ($campaignId) {
            abort_unless(Campaign::where('company_id', $companyId)->whereKey($campaignId)->exists(), 422, 'Campaign does not belong to this workspace.');
        }

        return MarketingLink::create(['company_id' => $companyId, 'campaign_id' => $campaignId, 'commerce_cart_id' => $cartId, 'destination' => $destination, 'token' => Str::random(48), 'expires_at' => now()->addDays(90)]);
    }

    public function trackVariables(Campaign $campaign, array $variables): array
    {
        foreach ($variables as $key => $value) {
            if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL) || parse_url($value, PHP_URL_SCHEME) !== 'https' || str_starts_with((string) $key, 'button_')) {
                continue;
            }
            $host = strtolower(parse_url($value, PHP_URL_HOST) ?? '');
            if (CommerceStore::where('company_id', $campaign->company_id)->where('domain', $host)->where('enabled', true)->exists()) {
                $link = MarketingLink::where('company_id', $campaign->company_id)->where('campaign_id', $campaign->id)->where('destination', $value)->where('expires_at', '>', now())->first()
                    ?? $this->link($campaign->company_id, $value, $campaign->id);
                $variables[$key] = url('/api/r/'.$link->token);
            }
        }

        return $variables;
    }

    /** Only an authenticated store event can record a paid order; phone matching is deliberately excluded. */
    public function paid(CommerceStore $store, array $data): void
    {
        $at = Carbon::parse($data['occurred_at'])->utc();
        $existing = DB::table('commerce_attributions')->where('commerce_store_id', $store->id)->where('external_order_id', $data['order_id'])->lockForUpdate()->first();
        if ($existing && Carbon::parse($existing->source_updated_at)->gte($at)) {
            return;
        }
        abort_if($existing && $existing->currency !== strtoupper($data['currency']), 422, 'A paid order cannot change currency.');
        $paidAt = $existing ? Carbon::parse($existing->paid_at)->utc() : $at;
        $click = DB::table('marketing_clicks as clicks')->join('marketing_links as links', 'links.id', '=', 'clicks.marketing_link_id')
            ->where('clicks.token', $data['click_id'] ?? '')->where('links.company_id', $store->company_id)
            ->where('clicks.created_at', '<=', $paidAt)->where('clicks.created_at', '>=', $paidAt->copy()->subDays(30))
            ->select('clicks.id', 'links.destination')->first();
        $clickId = $click && strtolower(parse_url($click->destination, PHP_URL_HOST) ?? '') === $store->domain ? $click->id : null;
        DB::table('commerce_attributions')->updateOrInsert(['commerce_store_id' => $store->id, 'external_order_id' => $data['order_id']], [
            'marketing_click_id' => $existing?->marketing_click_id ?? $clickId,
            'amount' => $data['total'], 'refunded_amount' => min($data['refunded_total'] ?? 0, $data['total']),
            'currency' => strtoupper($data['currency']), 'paid_at' => $existing?->paid_at ?? $at,
            'source_updated_at' => $at, 'created_at' => $existing?->created_at ?? now(), 'updated_at' => now(),
        ]);
    }
}
