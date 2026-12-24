<?php

namespace App\Services\Productivity;

use App\Models\CommerceSetting;
use App\Models\SalesQuote;
use Illuminate\Support\Facades\Http;

class SalesPayments
{
    private const BASE = 'https://api.razorpay.com/v1/payment_links';

    public function prepare(SalesQuote $quote): void
    {
        if ($quote->payment_link_id) {
            $this->refresh($quote);
            return;
        }
        $http = $this->client($quote->company_id);
        try {
            // The stable reference prevents duplicate links after ambiguous failures.
            $response = $http->post(self::BASE, [
                'amount' => $quote->requested_amount, 'currency' => 'INR',
                'description' => $quote->title, 'reference_id' => $quote->reference,
                'accept_partial' => false, 'notify' => ['sms' => false, 'email' => false],
                'reminder_enable' => false,
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(502, 'Razorpay did not confirm the link. Recover it using the quote reference before sending.');
        }
        abort_unless($response->successful(), 422, 'Razorpay rejected the link. Check the configured account or recover the existing link by reference.');
        $this->apply($quote, $response->json() ?? []);
    }

    public function refresh(SalesQuote $quote, ?string $providerId = null): void
    {
        $id = $providerId ?? $quote->payment_link_id;
        abort_unless($id && preg_match('/^plink_[A-Za-z0-9]+$/D', $id), 422, 'Enter a valid Razorpay Payment Link ID.');
        $response = $this->client($quote->company_id)->get(self::BASE.'/'.$id);
        abort_unless($response->successful() && $response->json('id') === $id, 422, 'Razorpay could not verify this payment link.');
        $this->apply($quote, $response->json() ?? []);
    }

    private function apply(SalesQuote $quote, array $link): void
    {
        $id = $link['id'] ?? '';
        $url = $link['short_url'] ?? '';
        abort_unless(($link['reference_id'] ?? null) === $quote->reference
            && ($link['currency'] ?? null) === 'INR' && (int) ($link['amount'] ?? 0) === $quote->requested_amount
            && preg_match('/^plink_[A-Za-z0-9]+$/D', $id)
            && (! $quote->payment_link_id || $quote->payment_link_id === $id)
            && preg_match('~^https://(?:rzp\.io|razorpay\.com)/[A-Za-z0-9/_-]+$~D', $url), 422, 'Razorpay returned a link that does not match the quote.');
        $state = $link['status'] ?? '';
        $paid = $state === 'paid' && (int) ($link['amount_paid'] ?? 0) === $quote->requested_amount;
        $status = $paid ? ($quote->requested_amount === $quote->total ? 'paid' : 'deposit_paid')
            : (in_array($state, ['cancelled', 'expired'], true) ? 'payment_closed' : 'payment_pending');
        if (in_array($quote->status, ['paid', 'deposit_paid'], true) && ! $paid) {
            return;
        }
        SalesQuote::whereKey($quote->id)->whereNull('paid_at')->update([
            'payment_link_id' => $id, 'payment_url' => $url, 'status' => $status,
            'paid_at' => $paid ? now() : null,
        ]);
        $quote->refresh();
    }

    private function client(int $companyId): \Illuminate\Http\Client\PendingRequest
    {
        $settings = CommerceSetting::where('company_id', $companyId)->first();
        abort_unless($settings?->razorpay_key_id && $settings->razorpay_key_secret, 422, 'Configure Razorpay in Commerce settings first.');

        return Http::withBasicAuth($settings->razorpay_key_id, $settings->razorpay_key_secret)
            ->acceptJson()->connectTimeout(5)->timeout(15);
    }
}
