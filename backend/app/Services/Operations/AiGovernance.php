<?php

namespace App\Services\Operations;

use App\Models\AiAssistantSetting;
use App\Models\Chatbot;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

class AiGovernance
{
    public function settings(int $companyId): object
    {
        DB::table('ai_operations_settings')->insertOrIgnore(['company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('ai_operations_settings')->where('company_id', $companyId)->first();
    }

    public function reserve(AiAssistantSetting $setting, array $messages, array $context): ?array
    {
        if (! $setting->company_id) {
            return ['id' => null, 'maxTokens' => 1000, 'settings' => null];
        }

        return DB::transaction(function () use ($setting, $messages, $context) {
            Company::whereKey($setting->company_id)->lockForUpdate()->firstOrFail();
            $s = $this->settings($setting->company_id);
            // Byte count is a conservative estimate for text, not a provider billing statement.
            $input = strlen(json_encode($messages)) + 256;
            $reserved = ($input * $s->input_rate + $s->max_output_tokens * $s->output_rate) / 1000000;
            $usage = DB::table('ai_usage_records')->where('company_id', $setting->company_id)->where('created_at', '>=', now()->startOfMonth());
            $blocked = ! $s->enabled || (clone $usage)->where('status', '!=', 'blocked')->count() >= $s->monthly_requests || ($s->monthly_budget > 0 && (clone $usage)->sum('estimated_cost') + $reserved > $s->monthly_budget);
            $privatePurpose = match ($context['purpose'] ?? null) {
                'conversation-translation' => 'Conversation translation',
                'chatbot-preview' => 'Chatbot preview',
                default => null,
            };
            $question = $privatePurpose ?? mb_substr((string) (collect($messages)->last(fn ($m) => ($m['role'] ?? '') === 'user')['content'] ?? ''), 0, 4000);
            if ($blocked) {
                DB::table('ai_usage_records')->insert(['company_id' => $setting->company_id, 'model' => $setting->model, 'status' => 'blocked', 'question' => $question, 'created_at' => now(), 'updated_at' => now()]);

                return null;
            }
            $chatbotId = $context['chatbot_id'] ?? null;
            if ($chatbotId && ! Chatbot::where('company_id', $setting->company_id)->whereKey($chatbotId)->exists()) {
                $chatbotId = null;
            }
            $id = DB::table('ai_usage_records')->insertGetId(['company_id' => $setting->company_id, 'chatbot_id' => $chatbotId, 'model' => $setting->model, 'status' => 'reserved', 'input_tokens' => $input, 'estimated_cost' => $reserved, 'question' => $question, 'created_at' => now(), 'updated_at' => now()]);

            return ['id' => $id, 'maxTokens' => $s->max_output_tokens, 'settings' => $s, 'storeAnswer' => $privatePurpose === null];
        });
    }

    public function finish(array $reservation, ?array $usage, ?string $answer): void
    {
        if (! $reservation['id']) {
            return;
        }
        $row = DB::table('ai_usage_records')->where('id', $reservation['id'])->first();
        $s = $reservation['settings'];
        $input = max(0, (int) ($usage['prompt_tokens'] ?? $row->input_tokens));
        $output = max(0, (int) ($usage['completion_tokens'] ?? ($answer ? strlen($answer) : 0)));
        $cost = $answer === null && ! $usage ? $row->estimated_cost : ($input * $s->input_rate + $output * $s->output_rate) / 1000000;
        DB::table('ai_usage_records')->where('id', $row->id)->update(['status' => $answer === null ? 'failed' : 'completed', 'input_tokens' => $input, 'output_tokens' => $output, 'estimated_cost' => $cost, 'answer' => $answer && ($reservation['storeAnswer'] ?? true) ? mb_substr($answer, 0, 8000) : null, 'updated_at' => now()]);
    }
}
