<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\WhatsappFlow;
use App\Services\Operations\BookingEngine;
use App\Services\Productivity\AppointmentCare;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BookingController extends Controller
{
    private function company(Request $r): int
    {
        abort_unless($r->user()?->can('team.manage'), 403);
        abort_unless($r->user()->company_id, 422, 'Select a company workspace.');

        return $r->user()->company_id;
    }

    public function index(Request $r)
    {
        $id = $this->company($r);

        return response()->json(['data' => ['services' => BookingService::where('company_id', $id)->get(), 'appointments' => Appointment::where('company_id', $id)->orderByDesc('starts_at')->limit(100)->get(), 'flows' => WhatsappFlow::where('company_id', $id)->get(['id', 'name', 'meta_flow_id'])]]);
    }

    public function save(Request $r, ?BookingService $bookingService = null)
    {
        $company = $this->company($r);
        if ($bookingService) {
            abort_unless($bookingService->company_id === $company, 404);
        }
        $d = $r->validate(['name' => 'required|string|max:160', 'timezone' => 'required|timezone:all', 'duration_minutes' => 'required|integer|min:5|max:480', 'notice_minutes' => 'required|integer|min:0|max:43200', 'hours' => 'present|array|max:7', 'hours.*.open' => 'required|date_format:H:i', 'hours.*.close' => 'required|date_format:H:i|after:hours.*.open', 'holidays' => 'present|array|max:366', 'holidays.*' => 'date_format:Y-m-d', 'active' => 'required|boolean', 'whatsapp_flow_id' => 'nullable|integer', 'date_field' => 'required|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', 'time_field' => 'required|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', 'name_field' => 'required|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/']);
        foreach (array_keys($d['hours']) as $day) {
            abort_unless(in_array((int) $day, range(1, 7), true), 422, 'Use weekdays 1 through 7.');
        }
        if ($d['whatsapp_flow_id'] ?? null) {
            abort_unless(WhatsappFlow::where('company_id', $company)->whereKey($d['whatsapp_flow_id'])->exists(), 422);
            abort_if(BookingService::where('company_id', $company)->where('whatsapp_flow_id', $d['whatsapp_flow_id'])->when($bookingService, fn ($q) => $q->where('id', '!=', $bookingService->id))->exists(), 422, 'This form already maps to another service.');
        }
        $service = $bookingService ?? new BookingService;
        $service->fill($d);
        $service->company_id = $company;
        $service->save();

        return response()->json(['data' => $service]);
    }

    public function slots(Request $r, BookingService $bookingService, BookingEngine $engine)
    {
        abort_unless($bookingService->company_id === $this->company($r), 404);
        $d = $r->validate(['date' => 'required|date_format:Y-m-d']);

        return response()->json(['data' => $engine->slots($bookingService, $d['date'])]);
    }

    public function reserve(Request $r, BookingService $bookingService, BookingEngine $engine)
    {
        abort_unless($bookingService->company_id === $this->company($r), 404);

        return response()->json(['data' => $engine->reserve($bookingService, $this->bookingData($r))], 201);
    }

    public function cancel(Request $r, Appointment $appointment)
    {
        abort_unless($appointment->company_id === $this->company($r), 404);
        app(AppointmentCare::class)->change($appointment, 'cancel');

        return response()->json(['data' => $appointment]);
    }

    public function key(Request $r, BookingService $bookingService)
    {
        abort_unless($bookingService->company_id === $this->company($r), 404);
        $secret = Str::random(64);
        $bookingService->api_secret = $secret;
        $bookingService->save();

        return response()->json(['data' => ['secret' => $secret, 'endpoint' => url('/api/booking/'.$bookingService->uuid)]]);
    }

    private function bookingData(Request $r): array
    {
        return $r->validate(['reminderConsent' => 'sometimes|boolean', 'customerName' => 'required|string|max:160', 'phone' => 'required|regex:/^\+?[0-9]{7,15}$/', 'startsAt' => 'required|date', 'idempotencyKey' => 'required|string|max:100']);
    }

    public function external(Request $r, string $uuid, BookingEngine $engine)
    {
        $s = BookingService::withoutGlobalScopes()->where('uuid', $uuid)->where('active', true)->firstOrFail();
        $timestamp = $r->header('X-Booking-Timestamp', '');
        $signature = $r->header('X-Booking-Signature', '');
        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300 && $s->api_secret, 401);
        $expected = hash_hmac('sha256', $timestamp.'.'.$r->method().'.'.$r->getRequestUri().'.'.$r->getContent(), $s->api_secret);
        abort_unless(hash_equals($expected, $signature), 401);
        if ($r->isMethod('GET')) {
            $d = $r->validate(['date' => 'required|date_format:Y-m-d']);

            return response()->json(['data' => $engine->slots($s, $d['date'])]);
        }
        if ($r->isMethod('DELETE')) {
            $d = $r->validate(['appointmentId' => 'required|uuid']);
            $a = Appointment::withoutGlobalScopes()->where('booking_service_id', $s->id)->where('uuid', $d['appointmentId'])->firstOrFail();
            app(AppointmentCare::class)->change($a, 'cancel');

            return response()->json(['data' => ['status' => 'cancelled']]);
        }

        return response()->json(['data' => $engine->reserve($s, $this->bookingData($r), 'website')], 201);
    }
}
