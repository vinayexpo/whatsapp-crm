<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\WhatsappTemplate;
use App\Services\Operations\BookingEngine;
use App\Services\Productivity\AppointmentCare;
use Illuminate\Http\Request;

class AppointmentCareController extends Controller
{
    private function company(Request $r): int
    {
        abort_unless($r->user()?->can('team.manage'), 403);
        abort_unless($r->user()->company_id, 422);

        return $r->user()->company_id;
    }

    public function index(Request $r)
    {
        $id = $this->company($r);

        return response()->json(['data' => ['services' => BookingService::where('company_id', $id)->get(), 'appointments' => Appointment::where('company_id', $id)->where('starts_at', '>=', now()->subDay())->orderBy('starts_at')->limit(100)->get(), 'templates' => WhatsappTemplate::where('company_id', $id)->where('status', 'approved')->where('category', 'utility')->get(['id', 'name', 'body', 'components'])]]);
    }

    public function settings(Request $r, BookingService $bookingService)
    {
        abort_unless($bookingService->company_id === $this->company($r), 404);
        $d = $r->validate(['enabled' => 'required|boolean', 'hours' => 'required|integer|min:1|max:168', 'templateId' => 'nullable|integer']);
        if ($d['enabled']) {
            $t = WhatsappTemplate::where('company_id', $bookingService->company_id)->whereKey($d['templateId'] ?? null)->where('status', 'approved')->firstOrFail();
            abort_unless(strtolower($t->category) === 'utility', 422, 'Select an approved utility template.');
            preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $t->body, $m);
            $keys = array_unique($m[1]);
            sort($keys);
            abort_unless($keys === ['1', '2', '3', '4'], 422, 'Use body variables 1: customer name, 2: service, 3: appointment time, 4: management link.');
            foreach ($t->components ?? [] as $part) {
                abort_unless(in_array($part['type'], ['BODY', 'FOOTER'], true), 422, 'Use a text-only reminder template without headers or buttons. Put the management link in variable 4.');
            }
        }
        $bookingService->forceFill(['reminders_enabled' => $d['enabled'], 'reminder_hours' => $d['hours'], 'reminder_template_id' => $d['templateId'] ?? null])->save();

        return response()->json(['data' => $bookingService]);
    }

    public function manage(Request $r, Appointment $appointment, AppointmentCare $care)
    {
        abort_unless($appointment->company_id === $this->company($r), 404);

        return response()->json(['data' => ['url' => $care->link($appointment)]]);
    }

    public function consent(Request $r, Appointment $appointment)
    {
        abort_unless($appointment->company_id === $this->company($r), 404);
        $d = $r->validate(['consented' => 'required|boolean']);
        $appointment->reminder_consented_at = $d['consented'] ? now() : null;
        $appointment->save();

        return response()->json(['data' => $appointment]);
    }

    public function change(Request $r, Appointment $appointment, AppointmentCare $care)
    {
        abort_unless($appointment->company_id === $this->company($r), 404);
        $d = $r->validate(['action' => 'required|in:confirm,cancel,reschedule', 'startsAt' => 'required_if:action,reschedule|nullable|date']);

        return response()->json(['data' => $care->change($appointment, $d['action'], $d['startsAt'] ?? null)]);
    }

    public function publicShow(Request $r, string $token, AppointmentCare $care, BookingEngine $engine)
    {
        $a = $care->resolve($token);
        $s = BookingService::withoutGlobalScopes()->where('company_id', $a->company_id)->whereKey($a->booking_service_id)->firstOrFail();
        $d = $r->validate(['date' => 'sometimes|date_format:Y-m-d']);

        return response()->json(['data' => ['service' => $s->name, 'timezone' => $s->timezone, 'startsAt' => $a->starts_at->toIso8601String(), 'status' => $a->status, 'confirmed' => (bool) $a->confirmed_at, 'reminderConsent' => (bool) $a->reminder_consented_at, 'slots' => isset($d['date']) && $a->status === 'confirmed' ? $engine->slots($s, $d['date']) : []]])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function publicChange(Request $r, string $token, AppointmentCare $care)
    {
        $a = $care->resolve($token);
        $d = $r->validate(['action' => 'required|in:confirm,cancel,reschedule,reminder-consent', 'startsAt' => 'required_if:action,reschedule|nullable|date', 'consented' => 'required_if:action,reminder-consent|boolean']);
        if ($d['action'] === 'reminder-consent') {
            $a->reminder_consented_at = $d['consented'] ? now() : null;
            $a->save();
        } else {
            $care->change($a, $d['action'], $d['startsAt'] ?? null);
        }

        return response()->json(['data' => ['saved' => true]])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
