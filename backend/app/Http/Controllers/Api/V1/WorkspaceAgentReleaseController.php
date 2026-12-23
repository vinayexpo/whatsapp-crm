<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BookingService;
use App\Models\Company;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Ai\WorkspaceAgents;
use App\Services\Operations\BookingEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkspaceAgentReleaseController extends Controller
{
    public function index(Request $request)
    {
        $company = $this->company($request);
        $cases = DB::table('workspace_agent_scenarios')->where('company_id', $company)->latest('id')->limit(30)->get();
        $revisions = DB::table('workspace_agent_releases')->where('company_id', $company)->latest('id')->limit(20)->get(['id', 'created_at', 'settings']);

        return response()->json(['data' => [
            'scenarios' => $cases->map(fn ($case) => ['id' => $case->id, 'name' => $case->name, 'role' => $case->role, 'steps' => json_decode(Crypt::decryptString($case->steps), true)]),
            'releases' => $revisions->map(fn ($row) => [
                'id' => $row->id, 'time' => $row->created_at, 'roles' => json_decode($row->settings, true)['roles'] ?? [],
            ]),
        ]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $company = $this->company($request);
        $data = $request->validate(['name' => 'required|string|max:120', ...$this->stepsRules()]);
        DB::transaction(function () use ($company, $data): void {
            Company::query()->lockForUpdate()->findOrFail($company);
            abort_if(DB::table('workspace_agent_scenarios')->where('company_id', $company)->count() >= 30, 422, 'Delete a scenario before adding more.');
            DB::table('workspace_agent_scenarios')->insert([
                'company_id' => $company, 'name' => $data['name'], 'role' => $data['role'],
                'steps' => Crypt::encryptString(json_encode($data['steps'], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->index($request);
    }

    public function destroy(Request $request, int $scenario)
    {
        abort_unless(DB::table('workspace_agent_scenarios')->where('company_id', $this->company($request))->where('id', $scenario)->delete(), 404);

        return $this->index($request);
    }

    public function step(Request $request, WorkspaceAgents $agents, BookingEngine $bookings)
    {
        $company = $this->company($request);
        $data = $request->validate([
            'role' => ['required', Rule::in(array_keys(WorkspaceAgents::ACTIONS))],
            'message' => 'required|string|max:1000', 'expected' => ['required', Rule::in($this->actions())],
            'history' => 'sometimes|array|list|max:5', 'history.*' => 'required|string|max:500',
        ]);
        $services = BookingService::where('company_id', $company)->where('active', true)->limit(30)->get();
        $plan = $agents->plan($company, [$data['role']], $data['message'], $data['history'] ?? [], $services->pluck('name')->all());
        $actual = $plan['action'];
        if ($actual === 'availability' && ! empty($plan['date'])) {
            $service = $services->first(fn ($row) => strcasecmp($row->name, $plan['service'] ?? '') === 0)
                ?? ($services->count() === 1 ? $services->first() : null);
            if ($service && ! collect($bookings->slots($service, $plan['date']))->contains(fn ($slot) => $slot['label'] >= ($plan['timeAfter'] ?? ''))) {
                $actual = 'no_availability';
            }
        }
        $available = empty($plan['providerUnavailable']);

        return response()->json(['data' => ['actual' => $actual, 'passed' => $available && $actual === $data['expected'], 'providerAvailable' => $available]]);
    }

    public function restore(Request $request, int $revision)
    {
        $id = $this->company($request);
        DB::transaction(function () use ($id, $revision, $request): void {
            $company = Company::query()->lockForUpdate()->findOrFail($id);
            $row = DB::table('workspace_agent_releases')->where('company_id', $id)->where('id', $revision)->first();
            abort_unless($row, 404);
            $settings = json_decode($row->settings, true, flags: JSON_THROW_ON_ERROR);
            if (! empty($settings['roles']) || ! empty($settings['voice_context'])) {
                abort_unless(User::where('company_id', $id)->where('status', 'active')->permission('conversations.reply')->whereKey($settings['owner_id'] ?? null)->exists(), 422, 'The previous handoff owner is no longer available.');
            }
            if (! empty($settings['stage_id'])) {
                abort_unless(PipelineStage::where('company_id', $id)->whereKey($settings['stage_id'])->exists(), 422, 'The previous lead stage is no longer available.');
            }
            self::record($company, $settings, $request->user()->id);
        });

        return $this->index($request);
    }

    public static function record(Company $company, array $settings, int $user): void
    {
        $previous = $company->agent_settings ?? [];
        if ($previous === $settings) {
            return;
        }
        if (! DB::table('workspace_agent_releases')->where('company_id', $company->id)->exists()) {
            self::snapshot($company->id, $previous, $user);
        }
        $company->forceFill(['agent_settings' => $settings])->save();
        self::snapshot($company->id, $settings, $user);
    }

    private static function snapshot(int $company, array $settings, int $user): void
    {
        DB::table('workspace_agent_releases')->insert([
            'company_id' => $company, 'user_id' => $user, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function company(Request $request): int
    {
        abort_unless($request->user()->company_id && $request->user()->can('chatbots.manage'), 403);

        return $request->user()->company_id;
    }

    private function stepsRules(): array
    {
        return [
            'role' => ['required', Rule::in(array_keys(WorkspaceAgents::ACTIONS))],
            'steps' => 'required|array|list|max:5',
            'steps.*' => 'required|array:message,expected',
            'steps.*.message' => 'required|string|max:1000',
            'steps.*.expected' => ['required', Rule::in($this->actions())],
        ];
    }

    private function actions(): array
    {
        return ['pass', 'handoff', 'qualify', 'order_status', 'manage_appointment', 'availability', 'no_availability', 'catalog_search', 'checkout'];
    }
}
