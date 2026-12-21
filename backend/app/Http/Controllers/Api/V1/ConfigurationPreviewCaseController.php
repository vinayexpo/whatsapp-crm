<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chatbot;
use App\Models\ChatMenuFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConfigurationPreviewCaseController extends Controller
{
    public function chatbot(Request $request, Chatbot $chatbot, ?string $caseId = null): JsonResponse
    {
        return $this->cases($request, $chatbot, $caseId, [
            'message' => 'required|string|max:2000',
            'channel' => 'required|in:website,whatsapp,instagram',
            'expected' => 'required|string|max:400',
        ]);
    }

    public function menu(Request $request, ChatMenuFlow $chatMenuFlow, ?string $caseId = null): JsonResponse
    {
        return $this->cases($request, $chatMenuFlow, $caseId, [
            'steps' => 'present|array|list|max:49',
            'steps.*' => 'required|string|max:100',
            'expectedNode' => 'required|string|max:100',
            'expected' => 'present|nullable|string|max:4096',
        ]);
    }

    private function cases(Request $request, Chatbot|ChatMenuFlow $configuration, ?string $caseId, array $rules): JsonResponse
    {
        abort_unless($request->user()->company_id && $configuration->company_id === $request->user()->company_id, 404);
        $this->authorize($request->isMethod('GET') ? 'view' : 'update', $configuration);

        if ($request->isMethod('GET')) {
            return response()->json(['data' => $configuration->preview_cases ?? []])->header('Cache-Control', 'no-store');
        }

        $cases = DB::transaction(function () use ($request, $configuration, $caseId, $rules) {
            $configuration = $configuration->newQuery()->lockForUpdate()->findOrFail($configuration->id);
            $cases = collect($configuration->preview_cases ?? []);
            if ($request->isMethod('DELETE')) {
                abort_unless($cases->contains('id', $caseId), 404);
                $cases = $cases->reject(fn ($case) => $case['id'] === $caseId);
            } else {
                abort_if($cases->count() >= 25, 422, 'A configuration can hold up to 25 saved tests. Delete a test to make room.');
                $case = $request->validate(['name' => 'required|string|max:120', ...$rules]);
                if ($configuration instanceof Chatbot) {
                    abort_unless(in_array($case['channel'], $configuration->channels ?? [], true), 422, 'Enable this test channel first.');
                }
                $cases->push(['id' => (string) Str::uuid(), ...$case]);
            }
            $configuration->forceFill(['preview_cases' => $cases->values()->all()])->save();

            return $configuration->preview_cases;
        });

        return response()->json(['data' => $cases])->header('Cache-Control', 'no-store');
    }
}
