<?php

namespace App\Services\Messaging;

use App\Models\ApiConnection;
use App\Models\Message;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

class GraphApiMessagingService implements OutboundMessageServiceInterface
{
    public function send(Message $message, ApiConnection $connection, ?array $template = null, ?UploadedFile $attachmentFile = null): string
    {
        $conversation = $message->conversation()->with('contact')->first();

        if ($conversation->channel === 'instagram') {
            if ($template) {
                throw ValidationException::withMessages(['message' => 'WhatsApp templates cannot be sent on Instagram.']);
            }

            if ($connection->channel !== 'instagram' || (int) $connection->company_id !== (int) $conversation->company_id) {
                throw ValidationException::withMessages(['message' => 'Select an Instagram connection belonging to this company.']);
            }

            if ($connection->status !== 'connected' || ! $connection->access_token || ! $connection->instagram_account_id) {
                throw ValidationException::withMessages(['message' => 'Connect your Instagram account before sending messages.']);
            }

            return $this->sendInstagramMessage($message, $connection, Str::after($conversation->contact->handle, '@ig_'));
        }

        $senderId = $connection->phone_number_id;

        $recipient = $conversation->contact->handle;

        $payload = [
            'messaging_product' => $conversation->channel,
            'to' => $recipient,
        ];

        // Meta's Messaging-accounts model: a business phone number can be
        // attached to more than one Messaging account (e.g. the client's own
        // WABA plus a partner/system-user account), and each has its own
        // isolated template library. The send resolves the account from the
        // access token, so when the token can reach several accounts Meta may
        // pick one that has no templates and answer 132001 even though the
        // template is approved on the number's WABA. Naming the account
        // explicitly removes that ambiguity.
        if ($conversation->channel === 'whatsapp' && $connection->waba_id) {
            $payload['messaging_account_id'] = (string) $connection->waba_id;
        }

        if ($template) {
            // Only a real Meta template message (not free-form text) is
            // allowed to reach a contact outside the 24-hour customer
            // service window, so this must use Meta's "template" message
            // type rather than sending the rendered body as plain text.
            $payload['type'] = 'template';
            $payload['template'] = [
                'name' => $template['name'],
                'language' => ['code' => $template['language']],
            ];

            if (! empty($template['components'])) {
                $payload['template']['components'] = $conversation->channel === 'whatsapp'
                    ? $this->resolveTemplateHeaderMedia($template['components'], $senderId, $connection)
                    : $template['components'];
            }
        } elseif ($message->interactive_flow && $conversation->channel === 'whatsapp') {
            $payload['type'] = 'interactive';
            $payload['interactive'] = ['type' => 'flow', 'body' => ['text' => $message->text], 'action' => ['name' => 'flow', 'parameters' => $message->interactive_flow]];
        } elseif (! empty($message->buttons) && $conversation->channel === 'whatsapp') {
            // Chat menu flow nodes attach up to 3 buttons (rendered as Meta's
            // interactive "button" type) or up to 10 items grouped into a
            // "list" type -- Meta rejects more than 3 inline reply buttons,
            // so anything larger must use the list format instead. The flow
            // engine resolves and stores the style + list label on the
            // message; older messages fall back to deciding by count.
            $style = $message->interactive_style ?? (count($message->buttons) > 3 ? 'list' : 'button');

            $payload['type'] = 'interactive';
            $payload['interactive'] = $style === 'list'
                ? [
                    'type' => 'list',
                    'body' => ['text' => $message->text],
                    'action' => [
                        'button' => $message->list_button_label ?: 'Choose an option',
                        'sections' => [[
                            'title' => 'Options',
                            'rows' => array_map(
                                fn (array $button) => ['id' => $button['id'], 'title' => $button['label']],
                                $message->buttons,
                            ),
                        ]],
                    ],
                ]
                : [
                    'type' => 'button',
                    'body' => ['text' => $message->text],
                    'action' => [
                        'buttons' => array_map(
                            fn (array $button) => ['type' => 'reply', 'reply' => ['id' => $button['id'], 'title' => $button['label']]],
                            $message->buttons,
                        ),
                    ],
                ];
        } elseif ($attachmentFile && $message->attachment_type && $conversation->channel === 'whatsapp') {
            // Uploading the raw bytes to Meta and referencing the returned
            // media id (instead of passing our own storage URL as a "link")
            // means delivery never depends on our backend being reachable
            // over the public internet -- our own storage disk is ephemeral
            // on this host and was the actual cause of media never arriving.
            $mediaId = $this->uploadMedia($attachmentFile, $senderId, $connection);
            $payload['type'] = $message->attachment_type;
            $payload[$message->attachment_type] = array_filter([
                'id' => $mediaId,
                'caption' => $message->attachment_type === 'document' || $message->attachment_type === 'image' || $message->attachment_type === 'video'
                    ? $message->text
                    : null,
                'filename' => $message->attachment_type === 'document' ? $attachmentFile->getClientOriginalName() : null,
            ]);
        } elseif ($message->attachment_url && $message->attachment_type && $conversation->channel === 'whatsapp') {
            // Campaign sends only ever have a stored URL, not an UploadedFile
            // (the file was uploaded once at campaign-creation time, sends
            // happen later via a queued job) -- fetch the bytes ourselves and
            // upload them to Meta's /media endpoint instead of handing Meta a
            // "link", so delivery doesn't depend on that URL still being
            // reachable (our own storage disk is ephemeral without S3, and
            // even with S3, a bad/stale link would otherwise silently fail
            // every recipient the same way this campaign did).
            $mediaId = $this->uploadMediaFromUrl($message->attachment_url, $senderId, $connection);
            $payload['type'] = $message->attachment_type;
            $payload[$message->attachment_type] = array_filter([
                'id' => $mediaId,
                'caption' => in_array($message->attachment_type, ['document', 'image', 'video'], true) ? $message->text : null,
            ]);
        } else {
            $payload['text'] = ['body' => $message->text];
        }

        $response = Http::withToken($connection->access_token)
            ->post("https://graph.facebook.com/v20.0/{$senderId}/messages", $payload)
            ->throw();

        return $response->json('messages.0.id');
    }

    private function sendInstagramMessage(Message $message, ApiConnection $connection, string $recipient): string
    {
        $content = ['text' => $message->text];

        if ($message->attachment_url) {
            $type = $message->attachment_type;
            if (! in_array($type, ['image', 'video', 'audio'], true)) {
                throw ValidationException::withMessages(['message' => 'Instagram attachments must be an image, video, or audio file.']);
            }

            $content = ['attachment' => ['type' => $type, 'payload' => ['url' => $message->attachment_url]]];
        }

        // This integration uses Facebook Login and a Page access token. The
        // token identifies the linked Page; the Instagram profile ID is used
        // for inbound routing, not as the Page's Send API endpoint.
        $version = config('services.meta.graph_version', 'v25.0');
        $response = Http::withToken($connection->access_token)
            ->connectTimeout(5)
            ->timeout(30)
            ->post("https://graph.facebook.com/{$version}/me/messages", [
                'recipient' => ['id' => $recipient],
                'message' => $content,
            ])
            ->throw();

        $messageId = $response->json('message_id');
        if (! is_string($messageId) || $messageId === '') {
            throw new UnexpectedValueException('Meta did not return an Instagram message ID.');
        }

        return $messageId;
    }

    private function uploadMedia(UploadedFile $file, string $phoneNumberId, ApiConnection $connection): string
    {
        $response = Http::withToken($connection->access_token)
            ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName(), [
                'Content-Type' => $file->getMimeType(),
            ])
            ->post("https://graph.facebook.com/v20.0/{$phoneNumberId}/media", [
                'messaging_product' => 'whatsapp',
            ])
            ->throw();

        return $response->json('id');
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, array<string, mixed>>
     */
    private function resolveTemplateHeaderMedia(array $components, string $phoneNumberId, ApiConnection $connection): array
    {
        foreach ($components as $componentIndex => $component) {
            if (($component['type'] ?? null) === 'carousel') {
                foreach ($component['cards'] ?? [] as $cardIndex => $card) {
                    $components[$componentIndex]['cards'][$cardIndex]['components'] = $this->resolveTemplateHeaderMedia($card['components'], $phoneNumberId, $connection);
                }
            }
            if (($component['type'] ?? null) !== 'header') {
                continue;
            }

            foreach ($component['parameters'] ?? [] as $parameterIndex => $parameter) {
                $format = $parameter['type'] ?? null;

                if (! in_array($format, ['image', 'video', 'document'], true)) {
                    continue;
                }

                $link = $parameter[$format]['link'] ?? null;

                if (! $link) {
                    continue;
                }

                // Meta's servers must fetch a "link" header parameter
                // themselves at send time, so it fails with a 403 the moment
                // that URL becomes unreachable (stale local-disk path,
                // private bucket, expired signed URL, etc). Uploading the
                // bytes ourselves and referencing the returned media id
                // removes that dependency entirely, matching how free-form
                // image/video attachments are already sent.
                $mediaId = $this->uploadMediaFromUrl($link, $phoneNumberId, $connection);
                $components[$componentIndex]['parameters'][$parameterIndex][$format] = ['id' => $mediaId];
            }
        }

        return $components;
    }

    private function uploadMediaFromUrl(string $url, string $phoneNumberId, ApiConnection $connection): string
    {
        $file = Http::get($url)->throw();

        $response = Http::withToken($connection->access_token)
            ->attach('file', $file->body(), basename(parse_url($url, PHP_URL_PATH) ?? 'attachment'), [
                'Content-Type' => $file->header('Content-Type') ?: 'application/octet-stream',
            ])
            ->post("https://graph.facebook.com/v20.0/{$phoneNumberId}/media", [
                'messaging_product' => 'whatsapp',
            ])
            ->throw();

        return $response->json('id');
    }
}
