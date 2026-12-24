<?php

namespace App\Services\Productivity;

use App\Models\Appointment;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SalesQuote;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\MessagingDriverResolver;
use Illuminate\Support\Facades\DB;

class SalesWorkflow
{
    public const REMINDERS = ['quote', 'booking', 'payment'];

    public function accept(Conversation $conversation, Message $message): bool
    {
        if ($conversation->channel !== 'whatsapp' || $message->conversation_id !== $conversation->id || $message->direction !== 'inbound'
            || ! preg_match('/^\s*ACCEPT\s+(Q-[A-Z0-9]{12})\s*$/iD', $message->text ?? '', $matches)) {
            return false;
        }
        $accepted = SalesQuote::where('company_id', $conversation->company_id)->where('conversation_id', $conversation->id)
            ->where('reference', strtoupper($matches[1]))->where('status', 'sent')->where('expires_at', '>', now())
            ->update(['status' => 'accepted', 'accepted_at' => now()]);
        app(CommerceMessageSender::class)->send($conversation, $accepted
            ? 'Your quote was accepted. Our team can now send your payment request.'
            : 'This quote is unavailable or has already been accepted. Please check with our team.', origin: 'sales-quote');

        return true;
    }

    public function schedule(Conversation $conversation, string $kind, string $key, ?int $after, ?SalesQuote $quote = null): void
    {
        $rule = $conversation->company?->sales_settings['reminders'][$kind] ?? [];
        if ($conversation->channel !== 'whatsapp' || empty($rule['template'])
            || ($kind === 'booking' && DB::table('sales_reminders')->where('conversation_id', $conversation->id)
                ->where('kind', 'booking')->where('status', 'pending')->exists())) {
            return;
        }
        DB::table('sales_reminders')->insertOrIgnore([
            'company_id' => $conversation->company_id, 'conversation_id' => $conversation->id,
            'sales_quote_id' => $quote?->id, 'kind' => $kind, 'source_key' => $kind.':'.$key,
            'after_message_id' => $after, 'due_at' => now()->addHours((int) $rule['hours']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function stopReason(object $row, Conversation $conversation): ?string
    {
        $contact = $conversation->contact;
        if (! $contact || $contact->company_id !== $row->company_id || ! $contact->marketing_consented_at
            || app(MarketingConsent::class)->suppressed($contact)) {
            return 'consent';
        }
        if ($conversation->messages()->where('direction', 'inbound')->where('id', '>', $row->after_message_id ?? 0)->exists()) {
            return 'customer_replied';
        }
        if ($row->kind === 'booking') {
            return Appointment::where('company_id', $row->company_id)->where('contact_id', $contact->id)
                ->where('status', 'confirmed')->where('starts_at', '>=', now())->exists() ? 'booked' : null;
        }
        $quote = SalesQuote::where('company_id', $row->company_id)->where('conversation_id', $conversation->id)->find($row->sales_quote_id);
        $expected = $row->kind === 'quote' ? 'sent' : 'payment_pending';

        return ! $quote || $quote->status !== $expected || ($row->kind === 'quote' && $quote->expires_at->isPast())
            ? 'quote_progressed' : null;
    }

    public static function templateAllowed(WhatsappTemplate $template): bool
    {
        return $template->status === 'approved' && $template->category === 'utility'
            && ! preg_match('/\{\{/', $template->body)
            && collect($template->components)->every(fn ($part) => in_array($part['type'] ?? '', ['BODY', 'FOOTER'], true));
    }

    public function remind(int $id, MessagingDriverResolver $resolver): void
    {
        $row = DB::table('sales_reminders')->where('id', $id)->where('status', 'pending')->where('due_at', '<=', now())->first();
        if (! $row) {
            return;
        }
        $company = Company::where('status', 'active')->find($row->company_id);
        $conversation = Conversation::with(['contact', 'apiConnection'])->where('company_id', $row->company_id)->where('channel', 'whatsapp')->find($row->conversation_id);
        $rule = $company?->sales_settings['reminders'][$row->kind] ?? [];
        $template = WhatsappTemplate::where('company_id', $row->company_id)->where('uuid', $rule['template'] ?? null)->first();
        $connection = $conversation?->apiConnection;
        $stop = ! $conversation ? 'conversation_unavailable' : $this->stopReason($row, $conversation);
        if (! $stop && $row->kind === 'payment') {
            $quote = SalesQuote::where('company_id', $row->company_id)->find($row->sales_quote_id);
            try {
                app(SalesPayments::class)->refresh($quote);
                $stop = $this->stopReason($row, $conversation);
            } catch (\Throwable) {
                $stop = 'payment_unverified';
            }
        }
        if (! $stop && (! $template || ! self::templateAllowed($template) || ! $connection || $connection->id !== $template->api_connection_id
            || $connection->company_id !== $row->company_id || $connection->status !== 'connected' || ! $connection->access_token)) {
            $stop = 'template_unavailable';
        }

        $table = DB::table('sales_reminders')->where('id', $id);
        if (! (clone $table)->where('status', 'pending')->update(['status' => $stop ?? 'sending', 'updated_at' => now()]) || $stop) {
            return;
        }
        if ($stop = $this->stopReason($row, $conversation)) {
            $table->update(['status' => $stop, 'updated_at' => now()]);
            return;
        }
        $message = Message::create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'text' => $template->body,
            'status' => 'pending', 'sent_at' => now(), 'origin' => 'sales-reminder']);
        try {
            $external = $resolver->forConnection($connection)->send($message, $connection, [
                'name' => $template->name, 'language' => $template->language, 'components' => [],
            ]);
        } catch (\Throwable $error) {
            report($error);
            $message->update(['status' => 'failed']);
            $table->update(['status' => 'failed', 'updated_at' => now()]);
            return;
        }
        $message->update(['status' => 'sent', 'external_message_id' => $external]);
        $conversation->update(['last_message_at' => $message->sent_at]);
        $table->update(['status' => 'sent', 'updated_at' => now()]);
        \App\Events\MessageReceived::dispatch($message);
        \App\Events\ConversationUpdated::dispatch($conversation);
    }
}
