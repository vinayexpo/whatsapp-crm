<?php

namespace App\Jobs;

use App\Events\ConversationCreated;
use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Events\MessageStatusUpdated;
use App\Events\WhatsappCallStatusUpdated;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Jobs\Concerns\NotifiesOnFailure;
use App\Models\ActivityLog;
use App\Models\ApiConnection;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Payment;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappCall;
use App\Models\WhatsappTemplate;
use App\Scopes\CompanyScope;
use App\Services\ChatFlow\ChatMenuFlowEngine;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Commerce\CommerceOrderEngine;
use App\Services\Commerce\NativeCatalogCart;
use App\Services\Commerce\Payments\WhatsAppPayPaymentService;
use App\Services\Messaging\CampaignDeliveryFailure;
use App\Services\Messaging\DripEngine;
use App\Services\Messaging\MarketingConsent;
use App\Services\Messaging\TeamOperations;
use App\Services\Messaging\WhatsAppMediaDownloader;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Productivity\CustomerFeedback;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessInboundWhatsAppMessage implements ShouldQueue
{
    use NotifiesOnFailure, Queueable;

    public function __construct(public int $webhookEventId) {}

    public function handle(): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);

        if (! $event) {
            return;
        }

        foreach (data_get($event->payload, 'entry', []) as $entry) {
            foreach (data_get($entry, 'changes', []) as $change) {
                $value = data_get($change, 'value', []);
                $healthConnection = ApiConnection::where('channel', 'whatsapp')->where('phone_number_id', data_get($value, 'metadata.phone_number_id'))->first();
                if ($healthConnection) {
                    $healthConnection->forceFill(['last_webhook_at' => now(), ...(empty($value['messages']) ? [] : ['last_inbound_at' => now()])])->save();
                }

                if (($change['field'] ?? null) === 'message_template_status_update') {
                    $this->applyTemplateStatusUpdate((string) ($entry['id'] ?? ''), $value);

                    continue;
                }

                foreach (data_get($value, 'messages', []) as $inboundMessage) {
                    $this->storeInboundMessage($value, $inboundMessage);
                }

                foreach (data_get($value, 'statuses', []) as $status) {
                    if (($status['type'] ?? null) === 'payment' && data_get($status, 'payment.reference_id')) {
                        $connection = ApiConnection::query()->where('phone_number_id', data_get($value, 'metadata.phone_number_id'))->where('channel', 'whatsapp')->first();
                        $payment = Payment::query()->where('company_id', $connection?->company_id)->where('provider_reference', data_get($status, 'payment.reference_id'))->where('method', 'gateway:whatsapp')->first();
                        if ($connection && $payment) {
                            app(WhatsAppPayPaymentService::class)->verify($payment);
                        }

                        continue;
                    }
                    $this->applyStatusUpdate($status);
                }
            }
        }

        $event->update(['processed_at' => now(), 'status' => 'processed']);
    }

    private function applyTemplateStatusUpdate(string $wabaId, array $value): void
    {
        $templateId = $value['message_template_id'] ?? null;
        $status = strtolower((string) ($value['event'] ?? ''));

        if ($wabaId === '' || ! $templateId || ! in_array($status, ['approved', 'rejected', 'pending'], true)) {
            return;
        }

        WhatsappTemplate::query()
            ->where('meta_template_id', (string) $templateId)
            ->whereHas('apiConnection', fn ($query) => $query->where('channel', 'whatsapp')->where('waba_id', $wabaId))
            ->each(function (WhatsappTemplate $template) use ($status, $value) {
                $reason = $value['reason'] ?? null;
                $template->update([
                    'status' => $status,
                    'rejection_reason' => $status === 'rejected' && $reason !== 'NONE' ? $reason : null,
                ]);
            });
    }

    private function storeInboundMessage(array $value, array $inboundMessage): void
    {
        $waId = $inboundMessage['from'] ?? null;

        if (! $waId) {
            return;
        }

        // Meta can deliver the same webhook event more than once (retries,
        // overlapping subscriptions). Skip it before touching any state:
        // otherwise the unique index on external_message_id throws and the
        // whole job fails, re-running every other message in the batch.
        $inboundId = $inboundMessage['id'] ?? null;

        if ($inboundId && Message::query()->where('external_message_id', $inboundId)->exists()) {
            return;
        }

        $profileName = collect(data_get($value, 'contacts', []))
            ->firstWhere('wa_id', $waId)['profile']['name'] ?? $waId;

        $phoneNumberId = data_get($value, 'metadata.phone_number_id');
        $connection = ApiConnection::findWhatsAppByPhoneNumberId($phoneNumberId);

        if (! $connection) {
            return;
        }

        $companyId = $connection->company_id;
        $connectionId = $connection->id;

        $attachment = $this->resolveInboundAttachment($inboundMessage, $connection);

        [$conversation, $message, $isNewContact, $isNewConversation] = DB::transaction(function () use ($waId, $profileName, $inboundMessage, $companyId, $connectionId, $attachment) {
            $contact = Contact::withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $companyId)
                ->where('handle', $waId)
                ->where('channel', 'whatsapp')
                ->first();

            if (! $contact) {
                $contact = new Contact([
                    'name' => $profileName,
                    'channel' => 'whatsapp',
                    'handle' => $waId,
                    'phone' => $waId,
                    'pipeline_stage_id' => 'new-lead',
                    'last_interaction_at' => now(),
                    'notes' => [],
                    'purchases' => [],
                ]);
                $contact->company_id = $companyId;
                $contact->save();
            }

            $isNewContact = $contact->wasRecentlyCreated;

            $conversation = Conversation::withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $companyId)
                ->where('contact_id', $contact->id)
                ->where('channel', 'whatsapp')
                ->where(function ($query) use ($connectionId) {
                    $query->whereNull('api_connection_id')->orWhere('api_connection_id', $connectionId);
                })
                ->first();

            $isNewConversation = ! $conversation;

            if ($conversation && $conversation->api_connection_id === null) {
                $conversation->api_connection_id = $connectionId;
                $conversation->save();
            }

            if (! $conversation) {
                $conversation = new Conversation([
                    'contact_id' => $contact->id,
                    'channel' => 'whatsapp',
                    'status' => 'open',
                    'unread_count' => 0,
                    'api_connection_id' => $connectionId,
                ]);
                $conversation->company_id = $companyId;
                $conversation->save();
            }

            $type = $inboundMessage['type'] ?? 'text';
            $text = data_get($inboundMessage, 'text.body') ?? data_get($inboundMessage, "{$type}.caption", '');
            if ($type === 'order') {
                $text = 'Catalog cart received ('.count(data_get($inboundMessage, 'order.product_items', [])).' items).';
            }
            $sentAt = isset($inboundMessage['timestamp'])
                ? now()->createFromTimestamp((int) $inboundMessage['timestamp'])
                : now();

            $interactiveReplyId = null;

            if ($type === 'button') {
                $interactiveReplyId = data_get($inboundMessage, 'button.payload');
                $text = data_get($inboundMessage, 'button.text', $text);
            }

            if ($type === 'interactive') {
                $interactiveType = data_get($inboundMessage, 'interactive.type');
                $reply = data_get($inboundMessage, "interactive.{$interactiveType}");

                if ($reply) {
                    $interactiveReplyId = $reply['id'] ?? null;
                    $text = $interactiveType === 'nfm_reply' ? 'Form response: '.($reply['response_json'] ?? '{}') : ($reply['title'] ?? $text);
                }
            }

            $locationLat = null;
            $locationLng = null;

            if ($type === 'location') {
                $locationLat = data_get($inboundMessage, 'location.latitude');
                $locationLng = data_get($inboundMessage, 'location.longitude');
                $text = data_get($inboundMessage, 'location.address') ?? data_get($inboundMessage, 'location.name') ?? $text;
            }

            // WhatsApp Pay (Meta) payment status updates arrive inline as an
            // "order_status" inbound message. Shape follows Meta's public
            // WhatsApp Payments (India) docs but is unverified against a live
            // WABA/PSP account -- confirm against a real payload before relying
            // on this in production.
            if ($type === 'order_status') {
                $referenceId = data_get($inboundMessage, 'order_status.reference_id');

                if ($referenceId) {
                    app(PaymentController::class)->handleWhatsAppPayStatus($referenceId, [
                        'payment_status' => [
                            'status' => data_get($inboundMessage, 'order_status.order.status'),
                            'description' => data_get($inboundMessage, 'order_status.description'),
                        ],
                    ]);
                }
            }

            if ($type === 'reaction') {
                $text = 'Reacted '.data_get($inboundMessage, 'reaction.emoji', '').' to a message';
            }

            if ($type === 'unsupported') {
                $rawType = data_get($inboundMessage, 'unsupported.raw_type') ?? 'unknown';
                $text = "Unsupported message type ({$rawType}) — its content can't be displayed by the WhatsApp Cloud API.";
            } elseif ($text === '' && $attachment === null && $locationLat === null && $interactiveReplyId === null && ! isset($inboundMessage['buttons'])) {
                $text = "This message content isn't supported and can't be displayed.";
            }

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'text' => $text,
                'status' => 'delivered',
                'external_message_id' => $inboundMessage['id'] ?? null,
                'sent_at' => $sentAt,
                'attachment_url' => $attachment['url'] ?? null,
                'attachment_type' => $attachment['type'] ?? null,
                'attachment_name' => $attachment['name'] ?? null,
                'interactive_reply_id' => $interactiveReplyId,
                'location_lat' => $locationLat,
                'location_lng' => $locationLng,
            ]);

            $conversation->update([
                'last_message_at' => $sentAt,
                'unread_count' => $conversation->unread_count + 1,
                'no_reply_notified_at' => null,
            ]);

            $contact->update(['last_interaction_at' => $sentAt]);

            return [$conversation, $message, $isNewContact, $isNewConversation];
        });

        if (data_get($inboundMessage, 'interactive.type') === 'nfm_reply') {
            $bookingResponse = json_decode(data_get($inboundMessage, 'interactive.nfm_reply.response_json', '{}'), true);
            if (is_array($bookingResponse)) {
                ProcessBookingForm::dispatch($message->id, $bookingResponse)->afterCommit();
            }
        }
        $optedOut = app(MarketingConsent::class)->receive($conversation, $message->text ?? '');
        $feedbackHandled = app(CustomerFeedback::class)->receive($conversation, $message);
        if (! $feedbackHandled) {
            app(TeamOperations::class)->inbound($conversation, $message);
        }
        if (! $feedbackHandled) {
            app(DripEngine::class)->inbound($conversation, $message, $optedOut);
        }
        if (! $feedbackHandled) {
            CampaignRecipient::markMostRecentAsRepliedForContact($conversation->contact_id);
        }

        if ($isNewContact) {
            $this->logActivity($companyId, 'contact', "New contact added: {$profileName}", 'whatsapp');
        }

        $this->logActivity($companyId, 'message', "New WhatsApp message from {$profileName}", 'whatsapp');

        MessageReceived::dispatch($message->load('conversation'));

        // A brand-new conversation has no agent subscribed to its per-conversation
        // broadcast channel yet -- the inbox only learns about conversations it
        // already knows about, so announce it on the company-wide channel instead.
        if ($isNewConversation) {
            ConversationCreated::dispatch($conversation);
        } else {
            ConversationUpdated::dispatch($conversation);
        }

        $dispatchService = app(NotificationDispatchService::class);

        User::query()
            ->where('company_id', $companyId)
            ->permission('conversations.reply')
            ->each(fn (User $user) => $dispatchService->notify(
                $user,
                'new_message',
                'New WhatsApp message',
                "New message from {$profileName}",
                ['conversationId' => $conversation->uuid],
            ));

        if ($feedbackHandled) {
            return;
        }
        if ($optedOut) {
            app(CommerceMessageSender::class)->send($conversation, 'Marketing messages and cart reminders stopped. Reply START to subscribe to marketing again.');

            return;
        }

        if (app(\App\Services\Productivity\SalesWorkflow::class)->accept($conversation, $message)) {
            return;
        }

        $handledByCommerce = ($inboundMessage['type'] ?? '') === 'order'
            ? app(NativeCatalogCart::class)->receive($conversation, $inboundMessage['order'] ?? [])
            : app(CommerceOrderEngine::class)->handle($conversation, $message);

        if (! $handledByCommerce) {
            if ($conversation->agent_paused_at) {
                return;
            }
            $handledByChatFlow = app(ChatMenuFlowEngine::class)->handle($conversation, $message);

            if (! $handledByChatFlow) {
                EvaluateAutomationFlows::dispatch($conversation->id, $message->id, $isNewContact, routeReply: true);

                return;
            }
        }

        if ($handledByCommerce) {
            $message->update(['reply_routing' => ['name' => 'Commerce', 'reason' => 'An order or checkout step handled this message.']]);
        }
        MessageReceived::dispatch($message);
    }

    private function logActivity(?int $companyId, string $type, string $description, string $channel): void
    {
        $activityLog = new ActivityLog([
            'type' => $type,
            'description' => $description,
            'channel' => $channel,
            'occurred_at' => now(),
        ]);
        $activityLog->company_id = $companyId;
        $activityLog->save();
    }

    /**
     * @return array{url: string, type: string}|null
     */
    private function resolveInboundAttachment(array $inboundMessage, ?ApiConnection $connection): ?array
    {
        $type = $inboundMessage['type'] ?? 'text';
        $media = $inboundMessage[$type] ?? null;

        if (! $connection || ! $media || ! isset($media['id']) || ! in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            return null;
        }

        return app(WhatsAppMediaDownloader::class)->download(
            $media['id'],
            $media['mime_type'] ?? 'application/octet-stream',
            $connection,
            $media['filename'] ?? null,
        );
    }

    private function applyStatusUpdate(array $status): void
    {
        $externalId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;

        Log::info('Received WhatsApp status webhook', ['status' => $status]);

        if (! $externalId || ! in_array($newStatus, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $message = Message::query()->where('external_message_id', $externalId)->first();

        if (! $message) {
            $this->applyPermissionRequestStatusUpdate($externalId, $newStatus, $status);

            return;
        }

        // A message can be accepted by the initial API call (getting a real
        // external_message_id) and still be rejected asynchronously via this
        // status webhook -- e.g. error 131047 when the recipient falls
        // outside the 24-hour window. Propagate that failure back onto the
        // campaign recipient so it doesn't keep showing a stale "sent".
        if ($newStatus === 'failed') {
            app(CampaignDeliveryFailure::class)->record($message, $status);
        } else {
            // A delayed "sent" acknowledgement must not hide a recorded failure.
            if ($message->status === 'failed') {
                return;
            }
            $message->update(['status' => $newStatus]);
            if (in_array($newStatus, ['delivered', 'read'], true)) {
                $this->applyCampaignRecipientStatus($message->id, $newStatus);
            }
        }

        MessageStatusUpdated::dispatch($message->fresh()->load('conversation'));
    }

    private function applyCampaignRecipientStatus(int $messageId, string $newStatus): void
    {
        $recipient = CampaignRecipient::query()->where('message_id', $messageId)->first();

        if (! $recipient || $recipient->status === 'failed') {
            return;
        }

        // Meta redelivers status webhooks, and delivered can arrive after read
        // out of order -- only move the recipient forward, and only increment
        // each campaign counter the first time that status is reached.
        $rank = ['pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'replied' => 4];

        if (($rank[$newStatus] ?? 0) <= ($rank[$recipient->status] ?? 0)) {
            return;
        }

        $previousRank = $rank[$recipient->status] ?? 0;

        $recipient->update([
            'status' => $newStatus,
            'delivered_at' => $newStatus === 'delivered' ? now() : $recipient->delivered_at,
            'read_at' => $newStatus === 'read' ? now() : $recipient->read_at,
        ]);

        // If "read" arrives without a prior "delivered" webhook (Meta doesn't
        // guarantee ordering), the recipient skips the delivered rank -- credit
        // delivered_count too, since a read message was necessarily delivered.
        if ($newStatus === 'read' && $previousRank < $rank['delivered']) {
            $recipient->campaign?->increment('delivered_count');
        }

        if ($newStatus === 'delivered') {
            $recipient->campaign?->increment('delivered_count');
        } elseif ($newStatus === 'read') {
            $recipient->campaign?->increment('read_count');
        }
    }

    private function applyPermissionRequestStatusUpdate(string $externalId, string $newStatus, array $status): void
    {
        $whatsappCall = WhatsappCall::withoutGlobalScope(CompanyScope::class)
            ->where('permission_request_message_id', $externalId)
            ->first();

        if (! $whatsappCall) {
            if ($newStatus === 'failed') {
                Log::warning('Received a failed status webhook for an unmatched message', [
                    'external_id' => $externalId,
                    'status' => $status,
                ]);
            }

            return;
        }

        $update = ['permission_request_status' => $newStatus];

        if ($newStatus === 'failed') {
            $errors = $status['errors'] ?? [];
            $reason = $errors[0]['message'] ?? $errors[0]['title'] ?? null;
            $details = $errors[0]['error_data']['details'] ?? null;
            $update['permission_request_failure_reason'] = trim(($reason ?? 'Message delivery failed.').($details ? " {$details}" : ''));
        }

        Log::info('Matched permission-request status webhook to a WhatsappCall', [
            'whatsapp_call_id' => $whatsappCall->id,
            'external_id' => $externalId,
            'new_status' => $newStatus,
            'update' => $update,
        ]);

        $whatsappCall->update($update);

        WhatsappCallStatusUpdated::dispatch($whatsappCall->fresh());
    }

    public function failed(Throwable $e): void
    {
        $payload = WebhookEvent::query()->find($this->webhookEventId)?->payload;
        $phoneNumberId = data_get($payload, 'entry.0.changes.0.value.metadata.phone_number_id');
        $companyId = ApiConnection::findWhatsAppByPhoneNumberId($phoneNumberId)?->company_id;

        $this->recordFailure($e, $companyId, $this->webhookEventId);
    }
}
