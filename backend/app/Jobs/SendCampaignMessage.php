<?php

namespace App\Jobs;

use App\Events\ConversationCreated;
use App\Events\ConversationUpdated;
use App\Jobs\Concerns\NotifiesOnFailure;
use App\Jobs\Middleware\PaceCampaign;
use App\Models\ApiConnection;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Conversation;
use App\Models\DripSequence;
use App\Models\Message;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\MarketingAttribution;
use App\Services\Messaging\DripEngine;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\MessagingDriverResolver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendCampaignMessage implements ShouldBeUnique, ShouldQueue
{
    use NotifiesOnFailure, Queueable;

    public int $uniqueFor = 86400;

    public function uniqueId(): string
    {
        return (string) $this->campaignRecipientId;
    }

    public int $tries = 1500;

    public int $maxExceptions = 4;

    public int $timeout = 60;

    public array $backoff = [60, 300, 900];

    public function middleware(): array
    {
        return [(new WithoutOverlapping('campaign-recipient:'.$this->campaignRecipientId))->releaseAfter(30)->expireAfter(120), new PaceCampaign];
    }

    public function __construct(public int $campaignRecipientId) {}

    public function handle(MessagingDriverResolver $resolver): void
    {
        $recipient = CampaignRecipient::query()->with(['campaign', 'contact'])->find($this->campaignRecipientId);

        if (! $recipient || $recipient->status !== 'pending') {
            return;
        }

        $contact = $recipient->contact;
        $campaign = $recipient->campaign;

        if (! $contact || ! $campaign) {
            return;
        }
        if ($contact->company_id !== $campaign->company_id) {
            $recipient->update(['status' => 'failed', 'failure_reason' => 'The recipient does not belong to this company.']);

            return;
        }

        if ($campaign->appointment_id) {
            $appointment = Appointment::where('company_id', $campaign->company_id)->whereKey($campaign->appointment_id)->first();
            if (! $appointment || $appointment->status !== 'confirmed' || ! $appointment->starts_at->isFuture() || $appointment->reminder_recipient_id !== $recipient->id || ! $appointment->reminder_consented_at) {
                $recipient->update(['status' => 'failed', 'failure_reason' => 'Appointment reminder cancelled or outdated.']);

                return;
            }
        }
        if (in_array($campaign->status, ['cancelled', 'paused', 'failed'], true)) {
            $recipient->update(['status' => 'failed', 'failure_reason' => 'Campaign stopped before submission.']);

            return;
        }
        $template = $recipient->selected_template_id
            ? WhatsappTemplate::where('company_id', $campaign->company_id)->find($recipient->selected_template_id)
            : $campaign->whatsappTemplate;
        if (($recipient->selected_template_id || ! empty($campaign->audience_checks['requiresTemplate']) || ! empty($campaign->audience_checks['templates']))
            && (! $recipient->selected_template_id || ! $template || strtolower($template->status) !== 'approved')) {
            $recipient->update(['status' => 'failed', 'failure_reason' => 'The selected campaign template is no longer approved or available.']);

            return;
        }
        if (app(MarketingConsent::class)->suppressed($contact) && (! $template || strtolower($template->category) === 'marketing')) {
            $recipient->update(['status' => 'failed', 'failure_reason' => 'Suppressed: recipient opted out of marketing.']);

            return;
        }

        $enrollment = DB::table('drip_enrollments')->where('campaign_recipient_id', $recipient->id)->first();
        if ($enrollment) {
            if ($enrollment->status !== 'active') {
                $recipient->update(['status' => 'failed', 'failure_reason' => 'Sequence stopped before submission.']);

                return;
            }
            DB::transaction(fn () => app(DripEngine::class)->advance($enrollment->id));
            $enrollment = DB::table('drip_enrollments')->where('id', $enrollment->id)->first();
            if ($enrollment->status !== 'active') {
                return;
            }
            if (DripSequence::find($enrollment->drip_sequence_id)?->status !== 'active') {
                return;
            }
        }

        $conversation = Conversation::query()->firstOrCreate(
            ['contact_id' => $contact->id],
            [
                'company_id' => $campaign->company_id,
                'channel' => $campaign->channel === 'both' ? $contact->channel : $campaign->channel,
                'status' => 'open',
            ]
        );
        if ($conversation->company_id === null && $campaign->company_id !== null) {
            $conversation->company_id = $campaign->company_id;
            $conversation->save();
        }

        // A brand-new conversation (first-ever message to this contact) has no
        // agent subscribed to its per-conversation broadcast channel yet -- the
        // inbox only learns about conversations it already knows about. Without
        // this, the conversation silently doesn't appear until the page is
        // manually reloaded.
        if ($conversation->wasRecentlyCreated) {
            ConversationCreated::dispatch($conversation);
        }

        $lastInboundAt = $conversation->messages()->where('direction', 'inbound')->max('sent_at');
        $outsideWindow = ! $lastInboundAt || now()->diffInHours($lastInboundAt, absolute: true) >= 24;

        if ($outsideWindow && (! $template || $template->status !== 'approved')) {
            $recipient->update([
                'status' => 'failed',
                'failure_reason' => $template
                    ? "Outside the 24-hour customer messaging window; the attached template is \"{$template->status}\", not approved by Meta."
                    : 'Outside the 24-hour customer messaging window; requires a pre-approved template.',
            ]);

            return;
        }

        if ($template && $this->templateNeedsMediaHeader($template) && ! $campaign->attachment_url) {
            $recipient->update([
                'status' => 'failed',
                'failure_reason' => "The template \"{$template->name}\" requires an image/video header, but this campaign has no attachment. Add one and resend.",
            ]);

            return;
        }

        // Templates are scoped to a single WABA. Sending a template through a
        // different connection makes Meta answer 132001 ("Template name does
        // not exist in the translation"), so the connection is resolved from
        // the template first and a mismatch is reported up front.
        $connection = $this->resolveConnection($conversation, $campaign, $template);

        if ($template && $connection && $template->api_connection_id && (int) $template->api_connection_id !== (int) $connection->id) {
            $recipient->update([
                'status' => 'failed',
                'failure_reason' => "The template \"{$template->name}\" belongs to a different WhatsApp number than this conversation. Create the campaign for the number the template was approved on, or use a template from this conversation's number.",
            ]);

            return;
        }

        if (! $connection) {
            // No connection row (e.g. unit tests / a company without a number
            // yet). Keep the previous behaviour: let the driver produce the
            // error rather than pre-failing here.
            $connection = new ApiConnection;
        }

        $variables = app(MarketingAttribution::class)->trackVariables($campaign, $campaign->template_variables ?? []);
        $carousel = collect($template?->components ?? [])->firstWhere('type', 'CAROUSEL');
        foreach ($carousel['cards'] ?? [] as $index => $card) {
            if (! filter_var($variables['card_'.$index.'_media'] ?? '', FILTER_VALIDATE_URL) || ! str_starts_with($variables['card_'.$index.'_media'] ?? '', 'https://')) {
                $recipient->update(['status' => 'failed', 'failure_reason' => 'Carousel card '.($index + 1).' needs a public HTTPS media URL.']);

                return;
            }
        }
        $text = $template ? $this->renderTemplate($template->body, $variables) : $campaign->message;

        $message = DB::transaction(function () use ($recipient, $conversation, $text, $campaign) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'text' => $text,
                'status' => 'pending',
                'sent_at' => now(),
                'attachment_url' => $campaign->attachment_url,
                'attachment_type' => $campaign->attachment_type,
            ]);

            $conversation->update(['last_message_at' => $message->sent_at]);

            // Leave the recipient in 'pending' until the provider call below
            // actually succeeds. Marking it 'sent' here meant a failed Graph
            // API call still looked "handled" to the pending-status guard
            // above, so a queue retry would just no-op instead of resending.
            $recipient->update(['message_id' => $message->id]);

            return $message;
        });

        $templatePayload = $template ? $this->buildTemplatePayload($template, $variables, $message->attachment_url) : null;

        try {
            $externalId = $resolver->forConnection($connection)->send($message, $connection, $templatePayload);
        } catch (Throwable $e) {
            $message->update(['status' => 'failed']);
            $retryable = $e instanceof RequestException && (
                $e->response->status() === 429 || $e->response->status() >= 500 ||
                in_array((int) $e->response->json('error.code'), [4, 17, 130429, 131000, 131056], true)
            );
            $recipient->update([
                'status' => $retryable ? 'pending' : 'failed',
                'failure_reason' => $this->describeSendFailure($e, $template),
                'failure_kind' => $retryable ? 'transient' : ($e instanceof RequestException ? 'permanent' : 'ambiguous'),
            ]);
            // Timeouts are ambiguous: never blindly duplicate a message Meta
            // might already have accepted. Only explicit provider rejections retry.
            if ($retryable) {
                throw $e;
            }

            return;
        }

        $message->update(['external_message_id' => $externalId, 'status' => 'sent']);
        CampaignRecipient::whereKey($recipient->id)->where('status', 'pending')
            ->update(['status' => 'sent', 'sent_at' => $message->sent_at, 'failure_reason' => null]);

        ConversationUpdated::dispatch($conversation);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function renderTemplate(string $body, array $variables): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($matches) use ($variables) {
            return $variables[$matches[1]] ?? $matches[0];
        }, $body);
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{name: string, language: string, components: array}
     */
    private function buildTemplatePayload(WhatsappTemplate $template, array $variables, ?string $attachmentUrl = null): array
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
                    'parameters' => [['type' => 'action', 'action' => ['flow_token' => 'campaign-'.$this->campaignRecipientId.'-button-'.$index]]],
                ];
            }
        }

        return [
            'name' => $template->name,
            'language' => $template->language,
            'components' => $components,
        ];
    }

    private function templateNeedsMediaHeader(WhatsappTemplate $template): bool
    {
        $headerComponent = collect($template->components ?? [])->firstWhere('type', 'HEADER');

        return $headerComponent
            && in_array(strtolower($headerComponent['format'] ?? ''), ['image', 'video', 'document'], true);
    }

    private function resolveConnection(Conversation $conversation, Campaign $campaign, ?WhatsappTemplate $template): ?ApiConnection
    {
        if ($conversation->api_connection_id) {
            return ApiConnection::query()->where('company_id', $campaign->company_id)->where('channel', $conversation->channel)->find($conversation->api_connection_id);
        }

        if ($template?->api_connection_id) {
            $connection = ApiConnection::query()->where('company_id', $campaign->company_id)->where('channel', $conversation->channel)->find($template->api_connection_id);

            if ($connection) {
                return $connection;
            }
        }

        return ApiConnection::query()
            ->where('company_id', $campaign->company_id)
            ->where('channel', $conversation->channel)
            ->first();
    }

    private function describeSendFailure(Throwable $exception, ?WhatsappTemplate $template): string
    {
        $reason = $exception->getMessage();
        if ($exception instanceof RequestException) {
            $error = $exception->response->json('error');
            if (is_array($error)) {
                $reason = trim('Meta '.($error['code'] ?? $exception->response->status()).': '.($error['message'] ?? 'Request rejected.'));
                $details = data_get($error, 'error_data.details');
                if (is_string($details) && $details !== '') {
                    $reason .= " Details: {$details}";
                }
                if (! empty($error['error_user_msg'])) {
                    $reason .= ' '.$error['error_user_msg'];
                }

                return mb_strcut($reason, 0, 60000, 'UTF-8');
            }
        }
        $templateName = $template?->name ?? 'this template';

        if (str_contains($reason, '132001')) {
            return "Meta could not find \"{$templateName}\" (language: ".($template?->language ?? 'unknown').') on the sending WhatsApp number yet — 132001. This usually means the template is still under review or was created moments ago; open Templates, run Sync and retry once Meta shows it as approved.';
        }

        return $reason;
    }

    public function failed(Throwable $e): void
    {
        CampaignRecipient::whereKey($this->campaignRecipientId)->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => 'Delivery retries exhausted: '.$e->getMessage()]);
        $companyId = CampaignRecipient::query()->find($this->campaignRecipientId)?->campaign?->company_id;

        $this->recordFailure($e, $companyId);
    }
}
