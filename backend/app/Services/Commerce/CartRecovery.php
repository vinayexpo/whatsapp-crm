<?php

namespace App\Services\Commerce;

use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Models\CartRecoveryAttempt;
use App\Models\CommerceCart;
use App\Models\CommerceSetting;
use App\Models\CommerceStore;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\OrderSession;
use App\Models\PipelineStage;
use App\Models\WhatsappTemplate;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\MessagingDriverResolver;
use Illuminate\Support\Facades\DB;

class CartRecovery
{
    public function capture(OrderSession $session): void
    {
        if ($session->conversation?->channel !== 'whatsapp') {
            return;
        }
        $context = $session->context ?? [];
        $cancelled = ! empty($context['recovery_cancelled']);
        CommerceCart::updateOrCreate(['order_session_id' => $session->id], [
            'company_id' => $session->company_id, 'external_id' => (string) $session->uuid,
            'phone' => '+'.ltrim($session->contact?->phone ?: $session->contact?->handle ?? '', '+'),
            'customer_name' => $session->contact?->name, 'items' => $context['cart'] ?? [],
            'total' => $context['cart_total'] ?? 0, 'currency' => $session->branch?->currency ?? 'INR',
            'activity_at' => $session->last_interaction_at ?? now(),
            'status' => $session->order_id ? 'converted' : ($cancelled ? 'cancelled' : 'active'),
            'converted_at' => $session->order_id ? now() : null,
            'consented_at' => $context['recovery_consented_at'] ?? null,
        ]);
    }

    public function optOut(Conversation $conversation): void
    {
        $phone = '+'.ltrim($conversation->contact->phone ?: $conversation->contact->handle, '+');
        CommerceCart::where('company_id', $conversation->company_id)->where('phone', $phone)->update(['opted_out_at' => now()]);
        // Persist opt-out for future carts too, independently of any checkout session.
        $contact = $conversation->contact;
        $contact->forceFill(['recovery_opted_out_at' => now()])->save();
    }

    public function send(int $cartId): void
    {
        DB::transaction(function () use ($cartId) {
            $cart = CommerceCart::whereKey($cartId)->lockForUpdate()->first();
            if (! $cart || CartRecoveryAttempt::where('commerce_cart_id', $cartId)->exists()) {
                return;
            }
            if (! Company::whereKey($cart->company_id)->where('status', 'active')->exists()) {
                return;
            }
            $settings = CommerceSetting::where('company_id', $cart->company_id)->first();
            $rules = $settings?->settings['recovery'] ?? [];
            if (empty($rules['enabled']) || ! $cart->consented_at || $cart->opted_out_at || $cart->status !== 'active' || ! $cart->total || empty($cart->items)) {
                return;
            }
            if ($cart->activity_at->gt(now()->subMinutes($rules['delay_minutes'] ?? 60)) || $cart->activity_at->lt(now()->subDays(7))) {
                return;
            }
            $hour = (int) now()->timezone($rules['timezone'] ?? 'Asia/Kolkata')->format('G');
            if ($hour < ($rules['start_hour'] ?? 9) || $hour >= ($rules['end_hour'] ?? 20)) {
                return;
            }
            if ($cart->commerce_store_id && ! CommerceStore::whereKey($cart->commerce_store_id)->where('company_id', $cart->company_id)->where('enabled', true)->exists()) {
                return;
            }
            $session = $cart->order_session_id ? OrderSession::where('company_id', $cart->company_id)->whereKey($cart->order_session_id)->lockForUpdate()->first() : null;
            if ($session && ($session->order_id || ! in_array($session->status, ['active', 'expired'], true) || ! empty($session->context['recovery_cancelled']) || $session->last_interaction_at?->gt($cart->activity_at))) {
                return;
            }
            $connection = $settings->apiConnection;
            $template = WhatsappTemplate::where('company_id', $cart->company_id)->where('uuid', $rules['template_uuid'] ?? '')->where('status', 'approved')->where('category', 'marketing')->where('api_connection_id', $connection?->id)->first();
            if (! $connection?->access_token || $connection->company_id !== $cart->company_id || $connection->status !== 'connected' || $connection->channel !== 'whatsapp' || ! $template) {
                return;
            }
            $layout = app(RecoveryTemplate::class);
            if (! $layout->valid($template) || ($session && $layout->button($template))) {
                return;
            }
            if (! preg_match('/^\+?[1-9][0-9]{7,14}$/', $cart->phone ?? '')) {
                return;
            }
            $contact = Contact::withTrashed()->where('company_id', $cart->company_id)->where('channel', 'whatsapp')->where(function ($q) use ($cart) {
                $q->where('phone', $cart->phone)->orWhere('handle', ltrim($cart->phone, '+'))->orWhere('handle', $cart->phone);
            })->first();
            // Customer opt-outs apply to every source, even when a store resubmits consent.
            if ($contact?->trashed() || $contact?->recovery_opted_out_at || ($contact && app(MarketingConsent::class)->suppressed($contact))) {
                return;
            }
            if (CommerceCart::where('company_id', $cart->company_id)->where('phone', $cart->phone)->whereNotNull('opted_out_at')->exists()) {
                return;
            }
            if ($session && $session->api_connection_id !== $connection->id) {
                return;
            }
            $value = $session ? 'Reply RESUME CART to review your items. Prices and availability are checked at checkout.' : $cart->checkout_url;
            if (! $value) {
                return;
            }
            $link = ! $session ? app(MarketingAttribution::class)->link($cart->company_id, $value, null, $cart->id) : null;
            if ($link) {
                $value = url('/api/r/'.$link->token);
            }
            // Per-customer 24h cap, serialized with the company settings row.
            CommerceSetting::whereKey($settings->id)->lockForUpdate()->first();
            if (CartRecoveryAttempt::where('created_at', '>', now()->subDay())->whereIn('commerce_cart_id', CommerceCart::where('company_id', $cart->company_id)->where('phone', $cart->phone)->select('id'))->exists()) {
                return;
            }
            if (! $contact) {
                $stage = PipelineStage::withoutGlobalScopes()->whereKey('new-lead')->first();
                if (! $stage) {
                    return;
                }
                $contact = new Contact(['channel' => 'whatsapp', 'handle' => ltrim($cart->phone, '+'), 'phone' => $cart->phone, 'name' => $cart->customer_name ?: $cart->phone]);
                $contact->pipeline_stage_id = $stage->id;
                $contact->company_id = $cart->company_id;
                $contact->save();
            }
            $conversation = $session?->conversation ?: Conversation::where('company_id', $cart->company_id)->where('contact_id', $contact->id)->where('api_connection_id', $connection->id)->first();
            if (! $conversation) {
                $conversation = new Conversation(['contact_id' => $contact->id, 'api_connection_id' => $connection->id, 'channel' => 'whatsapp', 'status' => 'open']);
                $conversation->company_id = $cart->company_id;
                $conversation->save();
            }
            $message = Message::create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'text' => preg_replace_callback('/\{\{\s*1\s*\}\}/', fn () => $value, $template->body), 'status' => 'failed', 'sent_at' => now()]);
            $attempt = CartRecoveryAttempt::create(['commerce_cart_id' => $cart->id, 'status' => 'sending', 'message_id' => $message->id]);
            // Commit the send claim before crossing the provider boundary. A crash must not resend it.
            DB::afterCommit(function () use ($cart, $settings, $attempt, $message, $connection, $template, $value, $conversation, $layout, $link) {
                $fresh = $cart->fresh();
                if (! $fresh || $fresh->status !== 'active' || $fresh->opted_out_at || empty($settings->fresh()?->settings['recovery']['enabled']) ||
                    $conversation->contact()->first()?->recovery_opted_out_at || app(MarketingConsent::class)->suppressed($conversation->contact()->first())) {
                    $attempt->update(['status' => 'skipped', 'reason' => 'Recovery stopped before provider submission.']);

                    return;
                }
                try {
                    $external = app(MessagingDriverResolver::class)->forConnection($connection)->send($message, $connection, [
                        'name' => $template->name, 'language' => $template->language, 'components' => $layout->components($template, $value, $link?->token),
                    ]);
                    $message->update(['external_message_id' => $external, 'status' => 'sent', 'sent_at' => now()]);
                    $attempt->update(['status' => 'sent']);
                    $conversation->update(['last_message_at' => now()]);
                } catch (\Throwable $e) {
                    // No automatic retry: the provider may have accepted a timed-out request.
                    $attempt->update(['status' => 'unknown', 'reason' => 'Provider result could not be confirmed. Check delivery in the inbox before taking further action.']);
                    $message->update(['status' => 'failed']);

                    return;
                }
                try {
                    MessageReceived::dispatch($message->load('conversation'));
                    ConversationUpdated::dispatch($conversation);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });
    }
}
