<?php

namespace App\Services\Commerce;

use App\Models\WhatsappTemplate;

class RecoveryTemplate
{
    public function button(WhatsappTemplate $template): ?array
    {
        $component = collect($template->components ?? [])->first(fn ($c) => strtoupper($c['type'] ?? '') === 'BUTTONS');

        return $component['buttons'][0] ?? null;
    }

    public function valid(WhatsappTemplate $template): bool
    {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $template->body, $matches);
        $button = $this->button($template);
        if ($button && (strtoupper($button['type'] ?? '') !== 'URL' || ($button['url'] ?? '') !== url('/api/r/').'{{1}}')) {
            return false;
        }
        if (! $button && $matches[1] !== ['1']) {
            return false;
        }
        if ($button && ! in_array($matches[1], [[], ['1']], true)) {
            return false;
        }
        foreach ($template->components ?? [] as $c) {
            if (! in_array(strtoupper($c['type'] ?? ''), ['BODY', 'FOOTER', 'BUTTONS']) || (strtoupper($c['type'] ?? '') === 'BUTTONS' && count($c['buttons'] ?? []) !== 1)) {
                return false;
            }
        }

        return true;
    }

    public function components(WhatsappTemplate $template, string $value, ?string $token): array
    {
        $components = [];
        if (preg_match('/\{\{\s*1\s*\}\}/', $template->body)) {
            $components[] = ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $value]]];
        }
        if ($this->button($template)) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $token]]];
        }

        return $components;
    }
}
