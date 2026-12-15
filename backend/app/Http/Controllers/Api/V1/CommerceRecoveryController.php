<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CartRecoveryAttempt;
use App\Models\CommerceCart;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\MarketingAttribution;
use App\Services\Commerce\RecoveryTemplate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommerceRecoveryController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('manage', CommerceSetting::class);
        $company = $request->user()->company_id;
        $settings = CommerceSetting::where('company_id', $company)->first();
        $carts = CommerceCart::where('company_id', $company)->latest('activity_at')->paginate(25);

        return response()->json(['data' => [
            'settings' => $settings?->settings['recovery'] ?? ['enabled' => false, 'delay_minutes' => 60, 'timezone' => 'Asia/Kolkata', 'start_hour' => 9, 'end_hour' => 20],
            'stores' => CommerceStore::where('company_id', $company)->latest()->get()->each(function ($s) {
                $s->setAttribute('credentials_configured', filled($s->credentials));
                $s->setAttribute('api_currency', $s->credentials['currency'] ?? null);
                $s->setAttribute('shop_domain', $s->credentials['shop_domain'] ?? null);
            }),
            'carts' => $carts,
            'attempts' => CartRecoveryAttempt::whereIn('commerce_cart_id', $carts->pluck('id'))->latest()->get(),
            'templates' => WhatsappTemplate::where('company_id', $company)->where('status', 'approved')->where('category', 'marketing')->get(['uuid', 'name', 'body', 'api_connection_id']),
            'summary' => CommerceCart::where('company_id', $company)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status'),
        ]]);
    }

    public function settings(Request $request)
    {
        $this->authorize('manage', CommerceSetting::class);
        $data = $request->validate([
            'enabled' => 'required|boolean', 'delay_minutes' => 'required|integer|min:30|max:10080',
            'timezone' => 'required|timezone', 'start_hour' => 'required|integer|min:0|max:22',
            'end_hour' => 'required|integer|gt:start_hour|max:23', 'template_uuid' => 'nullable|uuid',
        ]);
        $settings = CommerceSetting::where('company_id', $request->user()->company_id)->firstOrFail();
        if ($data['enabled']) {
            $template = WhatsappTemplate::where('uuid', $data['template_uuid'] ?? '')->where('company_id', $settings->company_id)
                ->where('api_connection_id', $settings->api_connection_id)->where('status', 'approved')->where('category', 'marketing')->first();
            abort_unless($template && app(RecoveryTemplate::class)->valid($template), 422, 'Choose an approved marketing template with body variable {{1}}, or one dynamic URL button using '.url('/api/r/').'{{1}}. A button template may have zero or one body variable.');
            abort_unless($settings->apiConnection?->channel === 'whatsapp' && $settings->apiConnection?->access_token, 422, 'Connect WhatsApp in Commerce setup first.');
        }
        $settings->update(['settings' => array_replace($settings->settings ?? [], ['recovery' => $data])]);

        return response()->json(['data' => $data]);
    }

    public function store(Request $request)
    {
        $this->authorize('manage', CommerceSetting::class);
        $data = $request->validate(['name' => 'required|string|max:100', 'provider' => 'required|in:shopify,woocommerce,custom', 'domain' => ['required', 'string', 'max:200', 'regex:/^(?=.{1,200}$)[a-z0-9]+(?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i']]);
        $data['domain'] = strtolower($data['domain']);
        $secret = Str::random(64);
        $store = CommerceStore::create($data + ['company_id' => $request->user()->company_id, 'webhook_secret' => $secret]);

        return response()->json(['data' => ['store' => $store, 'secret' => $secret, 'endpoint' => url('/api/webhooks/commerce/'.$store->uuid)]], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        $store = CommerceStore::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail();
        $data = $request->validate(['enabled' => 'sometimes|boolean', 'name' => 'sometimes|required|string|max:100', 'rotate_secret' => 'sometimes|boolean']);
        $secret = ! empty($data['rotate_secret']) ? Str::random(64) : null;
        unset($data['rotate_secret']);
        if ($secret) {
            $data['webhook_secret'] = $secret;
        }
        $store->update($data);

        return response()->json(['data' => ['store' => $store, 'secret' => $secret]])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $uuid)
    {
        $this->authorize('manage', CommerceSetting::class);
        CommerceStore::where('company_id', $request->user()->company_id)->where('uuid', $uuid)->firstOrFail()->delete();

        return response()->noContent();
    }

    public function webhook(Request $request, string $uuid)
    {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $store = CommerceStore::where('uuid', $uuid)->where('enabled', true)->firstOrFail();
        $stamp = (string) $request->header('X-Commerce-Timestamp');
        abort_unless(ctype_digit($stamp) && abs(time() - (int) $stamp) <= 300, 401);
        $digest = hash_hmac('sha256', $stamp.'.'.$request->getContent(), $store->webhook_secret);
        abort_unless(hash_equals($digest, (string) $request->header('X-Commerce-Signature')), 401);
        $data = $request->validate([
            'event_id' => 'required|string|max:150', 'type' => 'required|in:cart.updated,checkout.completed,order.paid,cart.cancelled,consent.revoked',
            'cart_id' => 'required|string|max:200', 'occurred_at' => 'required|date|before_or_equal:now',
            'phone' => ['nullable', 'regex:/^\+[1-9][0-9]{7,14}$/'], 'customer_name' => 'nullable|string|max:150',
            'items' => 'sometimes|array|max:100', 'items.*.name' => 'required|string|max:200',
            'items.*.quantity' => 'required|integer|min:1|max:999', 'items.*.unit_price' => 'required|integer|min:0|max:1000000000',
            'total' => 'sometimes|integer|min:0|max:100000000000', 'currency' => ['sometimes', 'regex:/^[A-Za-z]{3}$/'],
            'checkout_url' => 'nullable|url:https|max:2000', 'whatsapp_consent' => 'sometimes|boolean',
            'order_id' => 'required_with:click_id,refunded_total|nullable|string|max:150',
            'click_id' => 'nullable|uuid', 'refunded_total' => 'sometimes|integer|min:0|max:100000000000',
        ]);
        if ($data['type'] === 'order.paid' && isset($data['order_id'])) {
            $request->validate(['total' => 'required|integer|min:0|max:100000000000', 'currency' => ['required', 'regex:/^[A-Za-z]{3}$/']]);
        }
        if (! empty($data['checkout_url'])) {
            abort_unless(strtolower(parse_url($data['checkout_url'], PHP_URL_HOST) ?? '') === $store->domain && ! parse_url($data['checkout_url'], PHP_URL_USER) && ! parse_url($data['checkout_url'], PHP_URL_PORT), 422, 'Checkout URL must use the registered HTTPS store domain.');
        }
        DB::transaction(function () use ($store, $data, $request) {
            // Lock the connection to serialize duplicate deliveries and out-of-order events.
            CommerceStore::whereKey($store->id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', $request->getContent());
            $event = DB::table('commerce_store_events')->where('commerce_store_id', $store->id)->where('event_id', $data['event_id'])->first();
            if ($event) {
                abort_unless(hash_equals($event->digest, $hash), 409, 'Event ID already used with different content.');

                return;
            }
            DB::table('commerce_store_events')->insert(['commerce_store_id' => $store->id, 'event_id' => $data['event_id'], 'topic' => $data['type'], 'digest' => $hash, 'created_at' => now(), 'updated_at' => now()]);
            $store->update(['last_event_at' => now()]);
            if ($data['type'] === 'order.paid' && isset($data['order_id'])) {
                app(MarketingAttribution::class)->paid($store, $data);
            }
            $cart = CommerceCart::firstOrNew(['company_id' => $store->company_id, 'commerce_store_id' => $store->id, 'external_id' => $data['cart_id']]);
            $at = Carbon::parse($data['occurred_at'])->utc();
            $terminal = in_array($data['type'], ['checkout.completed', 'order.paid', 'cart.cancelled', 'consent.revoked'], true);
            if ($data['type'] === 'consent.revoked' || (array_key_exists('whatsapp_consent', $data) && ! $data['whatsapp_consent'])) {
                $cart->opted_out_at = now();
                if ($cart->exists) {
                    $cart->save();
                }
            }
            if ($cart->exists && ($cart->status === 'converted' || (! $terminal && $cart->activity_at->gt($at)))) {
                return;
            }
            if (isset($data['phone']) && $cart->phone && $data['phone'] !== $cart->phone) {
                $cart->consented_at = null;
            }
            $cart->fill(['items' => $data['items'] ?? $cart->items ?? [], 'total' => $data['total'] ?? $cart->total ?? 0,
                'currency' => strtoupper($data['currency'] ?? $cart->currency ?? 'INR'), 'activity_at' => $at,
                'phone' => $data['phone'] ?? $cart->phone, 'customer_name' => $data['customer_name'] ?? $cart->customer_name,
                'checkout_url' => $data['checkout_url'] ?? $cart->checkout_url]);
            if (in_array($data['type'], ['checkout.completed', 'order.paid'], true)) {
                $cart->fill(['status' => 'converted', 'converted_at' => now()]);
            } elseif ($data['type'] === 'cart.cancelled') {
                $cart->status = 'cancelled';
            } elseif (! $cart->exists) {
                $cart->status = 'active';
            }
            if ($data['type'] === 'consent.revoked' || (array_key_exists('whatsapp_consent', $data) && ! $data['whatsapp_consent'])) {
                $cart->opted_out_at = now();
            } elseif (! empty($data['whatsapp_consent']) && ! $cart->opted_out_at) {
                $cart->consented_at ??= $at;
            }
            $cart->save();
            $store->update(['last_event_at' => now()]);
        });

        return response()->json(['accepted' => true]);
    }
}
