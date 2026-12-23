<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\Contact;
use App\Models\CustomerSegment;
use App\Models\WhatsappTemplate;
use App\Services\Ai\ConversationLanguage;
use App\Services\Messaging\MarketingConsent;
use App\Services\Productivity\SegmentAudience;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CampaignPreflight
{
    public const RULES = [
        'preflightEnabled' => 'sometimes|boolean',
        'languageTemplates' => 'sometimes|array|max:19',
        'languageTemplates.*' => 'required|uuid',
        'languageFallback' => 'sometimes|boolean',
        'excludedContacts' => 'sometimes|array|max:100',
        'excludedContacts.*' => 'required|uuid|distinct',
    ];

    public function configure(int $companyId, array $data, ?WhatsappTemplate $base): array
    {
        $mapping = $data['languageTemplates'] ?? [];
        $ids = [];
        if ($mapping) {
            if (($data['channel'] ?? null) !== 'whatsapp' || ! $base || ! $this->compatible($base, $base)) {
                $this->reject();
            }
            $templates = WhatsappTemplate::where('company_id', $companyId)->whereIn('uuid', array_values($mapping))->get()->keyBy('uuid');
            foreach ($mapping as $language => $uuid) {
                $template = $templates->get($uuid);
                if (! isset(ConversationLanguage::LANGUAGES[$language]) || ! $template || $this->locale($template) !== $language || ! $this->compatible($base, $template)) {
                    $this->reject();
                }
                $ids[$language] = $template->id;
            }
        }

        return ['templates' => $ids, 'requiresTemplate' => $base !== null, 'fallback' => (bool) ($data['languageFallback'] ?? false), 'excluded' => $data['excludedContacts'] ?? []];
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['languageTemplates' => 'Choose approved WhatsApp text templates for the matching language, on the same account and with the same category and variables as the base template.']);
    }

    private function locale(WhatsappTemplate $template): string
    {
        return strtolower(explode('_', str_replace('-', '_', $template->language ?? ''))[0]);
    }

    private function compatible(WhatsappTemplate $base, WhatsappTemplate $variant): bool
    {
        return strtolower($variant->status) === 'approved'
            && $base->api_connection_id === $variant->api_connection_id
            && strtolower($base->category) === strtolower($variant->category)
            && $this->variables($base) === $this->variables($variant)
            && collect($variant->components ?? [])->every(fn ($part) => in_array($part['type'] ?? '', ['BODY', 'FOOTER'], true));
    }

    public function variables(WhatsappTemplate $template): array
    {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $template->body ?? '', $matches);
        $keys = array_map('strval', [...($template->variables ?? []), ...$matches[1]]);
        foreach ($template->components ?? [] as $part) {
            foreach (($part['type'] ?? '') === 'BUTTONS' ? ($part['buttons'] ?? []) : [] as $index => $button) {
                if (($button['type'] ?? '') === 'URL' && str_contains($button['url'] ?? '', '{{1}}')) {
                    $keys[] = 'button_'.$index;
                }
            }
            foreach (($part['type'] ?? '') === 'CAROUSEL' ? ($part['cards'] ?? []) : [] as $index => $card) {
                $keys[] = 'card_'.$index.'_media';
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    public function audience(Campaign $campaign)
    {
        if ($campaign->customer_segment_id) {
            $segment = CustomerSegment::where('company_id', $campaign->company_id)->find($campaign->customer_segment_id);
            if (! $segment) {
                return null;
            }
            $query = app(SegmentAudience::class)->query($segment);
        } elseif ($campaign->phonebook_folder_id) {
            $folder = $campaign->phonebookFolder;
            if (! $folder || $folder->company_id !== $campaign->company_id) {
                return null;
            }
            $query = $folder->contacts()->where('contacts.company_id', $campaign->company_id);
        } else {
            $query = Contact::where('company_id', $campaign->company_id)
                ->whereHas('tags', fn ($query) => $query->where('name', $campaign->audience_tag));
        }

        return $query->when(! $campaign->voice_agent_id && ! $campaign->whatsapp_call_flow_id && $campaign->channel !== 'both', fn ($query) => $query->where('contacts.channel', $campaign->channel))
            ->when($campaign->whatsappTemplate, fn ($query) => $query->with(['conversations' => fn ($threads) => $threads
                ->where('company_id', $campaign->company_id)->where('channel', 'whatsapp')
                ->orderBy('id')->select(['id', 'contact_id', 'api_connection_id'])]));
    }

    private function hasOpenServiceWindow(Contact $contact): bool
    {
        return DB::table('messages')->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.contact_id', $contact->id)
            ->where('conversations.company_id', $contact->company_id)
            ->where('messages.direction', 'inbound')
            ->where('messages.sent_at', '>', now()->subHours(24))
            ->exists();
    }

    public function decisions(Campaign $campaign, iterable $contacts): \Generator
    {
        $checks = $campaign->audience_checks;
        $mapping = $checks['templates'] ?? [];
        $base = $campaign->whatsappTemplate;
        $templates = $mapping ? WhatsappTemplate::where('company_id', $campaign->company_id)->whereIn('id', array_values($mapping))->get()->keyBy('id') : collect();
        $excluded = array_fill_keys($checks['excluded'] ?? [], true);
        $seen = [];
        foreach ($contacts as $contact) {
            $handle = $contact->channel === 'whatsapp'
                ? (preg_match('/^[1-9][0-9]{7,14}$/D', $contact->handle ?? '') ? $contact->handle : '')
                : trim($contact->handle ?? '');
            $destination = $contact->channel.':'.$handle;
            $phone = $contact->channel === 'whatsapp' ? preg_replace('/\D/', '', $contact->phone ?? '') : '';
            $phoneKey = $phone !== '' ? 'whatsapp:'.$phone : $destination;
            $language = $contact->preferred_language;
            $fallback = false;
            $template = $base;
            $reason = match (true) {
                isset($excluded[$contact->uuid]) => 'excluded',
                $handle === '' => 'missing_destination',
                isset($seen[$destination]) || isset($seen[$phoneKey]) => 'duplicate',
                (! $base || strtolower($base->category) === 'marketing') && app(MarketingConsent::class)->suppressed($contact) => 'opted_out',
                (($checks['requiresTemplate'] ?? false) && ! $base) || ($base && strtolower($base->status) !== 'approved') => 'template_unavailable',
                ! $base && ! $mapping && ! $this->hasOpenServiceWindow($contact) => 'outside_window',
                default => null,
            };
            if (! $reason && $mapping) {
                $template = isset($mapping[$language]) ? $templates->get($mapping[$language]) : null;
                if (! isset($mapping[$language]) && $base) {
                    if ($language === $this->locale($base)) {
                        $template = $base;
                    } elseif ($checks['fallback'] ?? false) {
                        $template = $base;
                        $fallback = true;
                    }
                }
                if (! $base || ! $template || ! $this->compatible($base, $template)) {
                    $reason = 'missing_language';
                }
            }
            if (! $reason && $template && $template->api_connection_id && $contact->channel === 'whatsapp') {
                $connection = $contact->relationLoaded('conversations')
                    ? $contact->conversations->first()?->api_connection_id
                    : $contact->conversations()->where('company_id', $campaign->company_id)
                        ->where('channel', 'whatsapp')->orderBy('id')->value('api_connection_id');
                if ($connection && (int) $connection !== (int) $template->api_connection_id) {
                    $reason = 'sender_mismatch';
                }
            }
            if (! $reason && $template) {
                foreach ($this->variables($template) as $key) {
                    $value = trim($campaign->template_variables[$key] ?? '');
                    if ($value === '' || (str_starts_with($key, 'card_') && ! str_starts_with($value, 'https://'))) {
                        $reason = 'missing_values';
                        break;
                    }
                }
            }
            if (! $reason) {
                $seen[$destination] = $seen[$phoneKey] = true;
            }
            yield [$contact, $reason, $template, ! $reason && $fallback];
        }
    }
}
