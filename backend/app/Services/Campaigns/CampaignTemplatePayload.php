<?php

namespace App\Services\Campaigns;

use App\Models\WhatsappTemplate;

class CampaignTemplatePayload
{
    public function build(WhatsappTemplate $template, array $variables, ?string $attachmentUrl, string $flowToken): array
    {
        $bodyComponent = collect($template->components ?? [])->firstWhere('type', 'BODY');
        $placeholders = $bodyComponent['text'] ?? $template->body;

        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $placeholders, $matches);
        $orderedKeys = $matches[1] ?? [];

        $components = [];

        $headerComponent = collect($template->components ?? [])->firstWhere('type', 'HEADER');
        $headerFormat = strtolower($headerComponent['format'] ?? '');

        if ($headerComponent && in_array($headerFormat, ['image', 'video', 'document'], true) && $attachmentUrl) {
            // Meta rejects the send with error 132012 ("Parameter format does
            // not match format in the created template") if a template
            // declares a media header but the request omits the matching
            // header component. The template's own "example.header_handle"
            // is a Meta-internal, expiring scontent.whatsapp.net preview
            // asset -- Meta's servers 403 when trying to re-fetch it for an
            // actual send, so it can't be reused here; the campaign must
            // supply its own attachment. This still builds a "link" here --
            // GraphApiMessagingService::send() uploads the bytes and swaps
            // it for a media id before the request reaches Meta, so this
            // doesn't depend on the URL staying reachable.
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    ['type' => $headerFormat, $headerFormat => ['link' => $attachmentUrl]],
                ],
            ];
        }

        if ($orderedKeys) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    fn ($key) => ['type' => 'text', 'text' => $variables[$key] ?? ''],
                    $orderedKeys
                ),
            ];
        }

        $carousel = collect($template->components ?? [])->firstWhere('type', 'CAROUSEL');
        if ($carousel) {
            $cards = [];
            foreach ($carousel['cards'] as $index => $card) {
                $format = strtolower(collect($card['components'])->firstWhere('type', 'HEADER')['format'] ?? 'IMAGE');
                $cards[] = ['card_index' => $index, 'components' => [['type' => 'header', 'parameters' => [['type' => $format, $format => ['link' => $variables['card_'.$index.'_media'] ?? '']]]]]];
            }
            $components[] = ['type' => 'carousel', 'cards' => $cards];
        }
        $buttons = collect($template->components ?? [])->firstWhere('type', 'BUTTONS');
        foreach ($buttons['buttons'] ?? [] as $index => $button) {
            if (strtoupper($button['type'] ?? '') === 'URL' && str_contains($button['url'] ?? '', '{{1}}')) {
                $suffix = $variables['button_'.$index] ?? '';
                if ($suffix !== '') {
                    $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $index,
                        'parameters' => [['type' => 'text', 'text' => $suffix]]];
                }
            }
            if (strtoupper($button['type'] ?? '') === 'FLOW') {
                $components[] = [
                    'type' => 'button', 'sub_type' => 'flow', 'index' => (string) $index,
                    'parameters' => [['type' => 'action', 'action' => ['flow_token' => $flowToken.'-button-'.$index]]],
                ];
            }
        }

        return [
            'name' => $template->name,
            'language' => $template->language,
            'components' => $components,
        ];
    }

}
