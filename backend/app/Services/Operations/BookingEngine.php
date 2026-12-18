<?php

namespace App\Services\Operations;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\Contact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BookingEngine
{
    public function slots(BookingService $service, string $date): array
    {
        if (! $service->active) {
            return [];
        }
        $day = CarbonImmutable::parse($date, $service->timezone)->startOfDay();
        if ($day->lt(now()->timezone($service->timezone)->startOfDay()) || $day->gt(now()->timezone($service->timezone)->addDays(90)) || in_array($date, $service->holidays ?? [], true)) {
            return [];
        }
        $range = $service->hours[(string) $day->dayOfWeekIso] ?? null;
        if (! $range) {
            return [];
        }
        $close = $day->setTimeFromTimeString($range['close']);
        $busy = Appointment::withoutGlobalScopes()->where('company_id', $service->company_id)->where('booking_service_id', $service->id)->where('status', 'confirmed')->where('starts_at', '<', $day->addDay()->utc())->where('ends_at', '>', $day->utc())->get(['starts_at', 'ends_at']);
        $slots = [];
        for ($start = $day->setTimeFromTimeString($range['open']); $start->addMinutes($service->duration_minutes)->lte($close); $start = $start->addMinutes($service->duration_minutes)) {
            $end = $start->addMinutes($service->duration_minutes);
            if ($start->lt(now()->addMinutes($service->notice_minutes))) {
                continue;
            }
            if ($busy->contains(fn ($b) => $b->starts_at->lt($end) && $b->ends_at->gt($start))) {
                continue;
            }
            $slots[] = ['startsAt' => $start->utc()->toIso8601String(), 'label' => $start->format('H:i'), 'timezone' => $service->timezone];
        }

        return $slots;
    }

    public function reserve(BookingService $service, array $data, string $source = 'dashboard', ?Contact $contact = null): Appointment
    {
        return DB::transaction(function () use ($service, $data, $source, $contact) {
            $service = BookingService::withoutGlobalScopes()->where('company_id', $service->company_id)->whereKey($service->id)->lockForUpdate()->firstOrFail();
            abort_unless($service->active, 422, 'This appointment service is inactive.');
            $existing = Appointment::withoutGlobalScopes()->where('company_id', $service->company_id)->where('booking_service_id', $service->id)->where('idempotency_key', $data['idempotencyKey'])->first();
            if ($existing) {
                abort_unless($existing->phone === $data['phone'] && $existing->starts_at->equalTo(CarbonImmutable::parse($data['startsAt'])), 409, 'This request key was used for a different reservation.');

                return $existing;
            }
            $start = CarbonImmutable::parse($data['startsAt'])->utc();
            $slots = $this->slots($service, $start->timezone($service->timezone)->toDateString());
            abort_unless(collect($slots)->contains(fn ($s) => CarbonImmutable::parse($s['startsAt'])->equalTo($start)), 409, 'This slot is unavailable. Refresh availability and choose another time.');

            return Appointment::create(['company_id' => $service->company_id, 'booking_service_id' => $service->id, 'contact_id' => $contact?->id, 'customer_name' => $data['customerName'], 'phone' => $data['phone'], 'starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_minutes), 'status' => 'confirmed', 'idempotency_key' => $data['idempotencyKey'], 'source' => $source, 'reminder_consented_at' => ($data['reminderConsent'] ?? false) ? now() : null]);
        });
    }
}
