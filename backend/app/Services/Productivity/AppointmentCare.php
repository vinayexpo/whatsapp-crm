<?php

namespace App\Services\Productivity;

use App\Jobs\SendCampaignMessage;
use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Company;
use App\Models\Contact;
use App\Models\WhatsappTemplate;
use App\Services\Operations\BookingEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AppointmentCare
{
    public function link(Appointment $a): string
    {
        if (! $a->manage_token) {
            $a->manage_token = Str::random(64);
            $a->save();
        }

        return rtrim(config('app.frontend_url', config('app.url')), '/').'/appointment/'.$a->uuid.'.'.$a->manage_token;
    }

    public function resolve(string $token): Appointment
    {
        $parts = explode('.', $token, 2);
        abort_unless(count($parts) === 2 && Str::isUuid($parts[0]) && strlen($parts[1]) === 64, 404);
        $a = Appointment::withoutGlobalScopes()->where('uuid', $parts[0])->first();
        abort_unless($a && $a->manage_token && hash_equals($a->manage_token, $parts[1]) && $a->ends_at->gte(now()->subDays(7)), 404);

        return $a;
    }

    public function change(Appointment $a, string $action, ?string $startsAt = null): Appointment
    {
        return DB::transaction(function () use ($a, $action, $startsAt) {
            // Same resource lock as reservation creation: two reschedules cannot claim one slot.
            $s = BookingService::withoutGlobalScopes()->where('company_id', $a->company_id)->whereKey($a->booking_service_id)->lockForUpdate()->firstOrFail();
            $a = Appointment::withoutGlobalScopes()->where('company_id', $a->company_id)->whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($action === 'cancel' && $a->status === 'cancelled') {
                return $a;
            }
            abort_unless($a->status === 'confirmed' && $a->starts_at->gt(now()), 422, 'This appointment can no longer be changed. Contact the business.');
            if ($action === 'confirm') {
                $a->confirmed_at = now();
                $a->save();

                return $a;
            }
            if ($action === 'reschedule') {
                $start = CarbonImmutable::parse($startsAt)->utc();
                if ($start->equalTo($a->starts_at)) {
                    return $a;
                }
                $slots = app(BookingEngine::class)->slots($s, $start->timezone($s->timezone)->toDateString());
                abort_unless(collect($slots)->contains(fn ($slot) => CarbonImmutable::parse($slot['startsAt'])->equalTo($start)), 409, 'This slot is no longer available. Choose another time.');
                $a->starts_at = $start;
                $a->ends_at = $start->addMinutes($s->duration_minutes);
                $a->confirmed_at = null;
            } else {
                $a->status = 'cancelled';
            }
            if ($a->reminder_recipient_id) {
                CampaignRecipient::whereKey($a->reminder_recipient_id)->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => 'Appointment changed before reminder submission.']);
            }
            $a->reminder_queued_at = null;
            $a->reminder_recipient_id = null;
            $a->save();

            return $a;
        });
    }

    public function remind(): void
    {
        BookingService::where('active', true)->where('reminders_enabled', true)->eachById(function ($s) {
            Appointment::where('booking_service_id', $s->id)->where('status', 'confirmed')->whereNull('reminder_queued_at')->whereNotNull('reminder_consented_at')->where('starts_at', '>', now())->where('starts_at', '<=', now()->addHours($s->reminder_hours))->eachById(fn ($a) => $this->queue($a));
        });
    }

    public function queue(Appointment $a): void
    {
        DB::transaction(function () use ($a) {
            $a = Appointment::withoutGlobalScopes()->where('company_id', $a->company_id)->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $s = BookingService::find($a->booking_service_id);
            if (Company::find($a->company_id)?->status !== 'active') {
                return;
            }
            if (! $s?->reminders_enabled || ! $s->active || $a->reminder_queued_at || $a->status !== 'confirmed' || $a->starts_at->lte(now())) {
                return;
            }
            $t = WhatsappTemplate::where('company_id', $a->company_id)->whereKey($s->reminder_template_id)->where('status', 'approved')->first();
            if (! $t || strtolower($t->category) !== 'utility') {
                return;
            }
            $digits = preg_replace('/\D/', '', $a->phone);
            $c = $a->contact_id ? Contact::where('company_id', $a->company_id)->whereKey($a->contact_id)->first() : Contact::where('company_id', $a->company_id)->where('channel', 'whatsapp')->whereIn('phone', [$digits, '+'.$digits])->first();
            // Reservation phone is supplied by the customer. Utility reminder consent is explicit per appointment.
            if (! $a->reminder_consented_at) {
                return;
            }
            if (! $c) {
                $c = new Contact(['name' => $a->customer_name, 'phone' => $digits, 'handle' => $digits, 'channel' => 'whatsapp']);
                $c->company_id = $a->company_id;
                $c->save();
                $a->contact_id = $c->id;
            }
            if ($c->channel !== 'whatsapp') {
                return;
            }
            $link = $this->link($a);
            $campaign = new Campaign(['name' => 'Appointment reminder: '.$s->name, 'channel' => 'whatsapp', 'status' => 'active', 'message' => $t->body, 'whatsapp_template_id' => $t->id, 'template_variables' => ['1' => $a->customer_name, '2' => $s->name, '3' => $a->starts_at->timezone($s->timezone)->format('d M Y H:i').' '.$s->timezone, '4' => $link], 'recipient_count' => 1, 'scheduled_at' => now(), 'dispatched_at' => now()]);
            $campaign->company_id = $a->company_id;
            $campaign->appointment_id = $a->id;
            $campaign->save();
            $r = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $c->id, 'status' => 'pending', 'idempotency_key' => 'appointment:'.$a->uuid.':'.$a->starts_at->timestamp.':'.$campaign->uuid]);
            $a->reminder_queued_at = now();
            $a->reminder_recipient_id = $r->id;
            $a->save();
            SendCampaignMessage::dispatch($r->id)->afterCommit();
        });
    }
}
