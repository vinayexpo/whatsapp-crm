<?php

namespace App\Services\Messaging;

use App\Models\Contact;
use App\Models\Conversation;
use App\Services\Commerce\CartRecovery;

class MarketingConsent
{
    public function suppressed(Contact $contact): bool
    {
        if ($contact->marketing_opted_out_at) {
            return true;
        }
        $digits = preg_replace('/\D/', '', $contact->phone ?: $contact->handle);
        if ($digits === '') {
            return false;
        }

        return Contact::withTrashed()->where('company_id', $contact->company_id)->where('channel', $contact->channel)
            ->whereNotNull('marketing_opted_out_at')->where(fn ($q) => $q->whereIn('phone', [$digits, '+'.$digits])->orWhereIn('handle', [$digits, '+'.$digits]))->exists();
    }

    public function receive(Conversation $conversation, string $text): bool
    {
        $command = mb_strtolower(trim($text, " \t\n\r\0\x0B.!"));
        if (! in_array($command, ['stop', 'unsubscribe', 'opt out', 'stop marketing', 'start', 'subscribe'], true)) {
            return false;
        }
        $out = ! in_array($command, ['start', 'subscribe'], true);
        $contact = $conversation->contact;
        // A phone can have duplicate imported contact records. Suppression must
        // cover each record in this company, never another company's contacts.
        Contact::withTrashed()->where('company_id', $conversation->company_id)
            ->where(function ($query) use ($contact) {
                $query->whereKey($contact->id);
                if ($contact->phone) {
                    $digits = preg_replace('/\D/', '', $contact->phone);
                    $query->orWhereIn('phone', [$digits, '+'.$digits]);
                }
                if ($contact->handle) {
                    $query->orWhere('handle', $contact->handle);
                }
            })->update($out
                ? ['marketing_opted_out_at' => now()]
                : ['marketing_opted_out_at' => null, 'marketing_consented_at' => now()]);
        if ($out) {
            app(CartRecovery::class)->optOut($conversation);
        }

        return $out;
    }
}
