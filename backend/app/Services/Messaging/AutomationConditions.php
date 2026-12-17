<?php

namespace App\Services\Messaging;

use App\Models\Conversation;

class AutomationConditions
{
    public function matches(array $conditions, Conversation $conversation): bool
    {
        foreach ($conditions as $condition) {
            $field = $condition['field'] ?? '';
            $value = (string) ($condition['value'] ?? '');
            if ($field === 'tag') {
                $matches = $conversation->contact->tags()->where('name', $value)->exists();
            } else {
                $actual = match ($field) {
                    'pipelineStage' => $conversation->contact->pipeline_stage_id,
                    'messageContains' => $conversation->messages()->where('direction', 'inbound')->latest('id')->value('text'),
                    default => null,
                };
                $matches = $actual !== null && (($condition['operator'] ?? 'is') === 'contains'
                    ? str_contains(mb_strtolower((string) $actual), mb_strtolower($value))
                    : strcasecmp((string) $actual, $value) === 0);
            }
            if (! $matches) {
                return false;
            }
        }

        return true;
    }
}
