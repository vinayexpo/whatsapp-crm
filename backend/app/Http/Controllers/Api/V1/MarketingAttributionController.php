<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CommerceSetting;
use App\Models\Company;
use App\Models\MarketingLink;
use App\Services\Commerce\MarketingAttribution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarketingAttributionController extends Controller
{
    public function redirect(Request $request, string $token)
    {
        $link = MarketingLink::where('token', $token)->where('expires_at', '>', now())->firstOrFail();
        abort_unless(Company::whereKey($link->company_id)->where('status', 'active')->exists(), 404);
        $destination = $link->destination;
        // HEAD and recognizable preview crawlers do not produce attribution tokens.
        if ($request->isMethod('GET') && ! preg_match('/bot|crawl|spider|facebookexternalhit|preview|WhatsApp/i', $request->userAgent() ?? '')) {
            $click = (string) Str::uuid();
            DB::table('marketing_clicks')->insert(['marketing_link_id' => $link->id, 'token' => $click, 'created_at' => now()]);
            $fragment = parse_url($destination, PHP_URL_FRAGMENT);
            $destination = explode('#', $destination)[0];
            $destination .= (str_contains($destination, '?') ? '&' : '?').http_build_query(['utm_source' => 'whatsapp', 'utm_medium' => 'messaging', 'utm_campaign' => $link->campaign_id ? Campaign::find($link->campaign_id)?->uuid : 'cart-recovery', 'cc_click' => $click]);
            if ($fragment !== null) {
                $destination .= '#'.$fragment;
            }
        }

        return redirect()->away($destination)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function link(Request $request, MarketingAttribution $attribution)
    {
        $this->authorize('manage', CommerceSetting::class);
        $data = $request->validate(['campaign_uuid' => 'required|uuid', 'destination' => 'required|url:https|max:2000']);
        $campaign = Campaign::where('company_id', $request->user()->company_id)->where('uuid', $data['campaign_uuid'])->firstOrFail();
        $link = $attribution->link($campaign->company_id, $data['destination'], $campaign->id);

        return response()->json(['data' => ['url' => url('/api/r/'.$link->token), 'button_suffix' => $link->token, 'expires_at' => $link->expires_at]], 201);
    }

    public function cost(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        $campaign = Campaign::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail();
        $data = $request->validate(['currency' => ['required', 'regex:/^[A-Z]{3}$/'], 'amount' => 'required|integer|min:0|max:100000000000', 'spent_on' => 'required|date_format:Y-m-d|before_or_equal:today']);
        DB::table('campaign_costs')->updateOrInsert(['campaign_id' => $campaign->id, 'currency' => $data['currency'], 'spent_on' => $data['spent_on']], ['amount' => $data['amount'], 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $data]);
    }

    public function index(Request $request)
    {
        $this->authorize('manage', CommerceSetting::class);
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = $request->input('from', now()->subDays(29)->toDateString());
        $to = $request->input('to', now()->toDateString());
        $campaigns = Campaign::where('company_id', $request->user()->company_id)->latest()->get(['id', 'uuid', 'name']);
        $ids = $campaigns->pluck('id');
        $clicks = DB::table('marketing_clicks as c')->join('marketing_links as l', 'l.id', '=', 'c.marketing_link_id')->whereIn('l.campaign_id', $ids)
            ->whereBetween('c.created_at', [$from.' 00:00:00', $to.' 23:59:59'])->selectRaw('l.campaign_id, COUNT(*) as clicks')->groupBy('l.campaign_id')->pluck('clicks', 'campaign_id');
        $revenue = DB::table('commerce_attributions as a')->join('marketing_clicks as c', 'c.id', '=', 'a.marketing_click_id')->join('marketing_links as l', 'l.id', '=', 'c.marketing_link_id')
            ->where('l.company_id', $request->user()->company_id)->whereBetween('a.paid_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('l.campaign_id, a.currency, COUNT(*) as orders, SUM(a.amount - a.refunded_amount) as revenue')->groupBy('l.campaign_id', 'a.currency')->get();
        $costs = DB::table('campaign_costs')->whereIn('campaign_id', $ids)->whereBetween('spent_on', [$from, $to])->selectRaw('campaign_id, currency, SUM(amount) as amount')->groupBy('campaign_id', 'currency')->get();

        return response()->json(['data' => ['from' => $from, 'to' => $to, 'campaigns' => $campaigns->map(fn ($c) => [
            'uuid' => $c->uuid, 'name' => $c->name, 'clicks' => (int) ($clicks[$c->id] ?? 0),
            'currencies' => $revenue->where('campaign_id', $c->id)->pluck('currency')->merge($costs->where('campaign_id', $c->id)->pluck('currency'))->unique()->map(function ($currency) use ($c, $revenue, $costs) {
                $r = $revenue->where('campaign_id', $c->id)->firstWhere('currency', $currency);
                $cost = $costs->where('campaign_id', $c->id)->firstWhere('currency', $currency)?->amount;

                return ['currency' => $currency, 'orders' => (int) ($r?->orders ?? 0), 'revenue' => (int) ($r?->revenue ?? 0), 'cost' => $cost === null ? null : (int) $cost,
                    'roi' => $cost > 0 ? round((($r?->revenue ?? 0) - $cost) / $cost * 100, 2) : null];
            })->values(),
        ]), 'recovery' => $revenue->whereNull('campaign_id')->values()]]);
    }
}
