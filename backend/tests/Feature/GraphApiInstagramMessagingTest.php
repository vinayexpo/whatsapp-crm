<?php

use App\Models\ApiConnection;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Messaging\GraphApiMessagingService;
use Database\Seeders\PipelineStagesSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(PipelineStagesSeeder::class);
    config(['services.meta.graph_version' => 'v25.0']);
    $company = Company::factory()->create();
    $contact = Contact::factory()->create(['company_id' => $company->id, 'channel' => 'instagram', 'handle' => '@ig_customer-123']);
    $conversation = Conversation::factory()->create(['company_id' => $company->id, 'contact_id' => $contact->id, 'channel' => 'instagram']);
    $this->message = Message::factory()->create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'text' => 'Hello from the company']);
    $this->connection = ApiConnection::factory()->connected()->create(['company_id' => $company->id, 'channel' => 'instagram', 'instagram_account_id' => 'company-ig', 'access_token' => 'page-token']);
    Http::fake(['graph.facebook.com/*' => Http::response(['recipient_id' => 'customer-123', 'message_id' => 'instagram-mid'], 200)]);
});

it('uses the page token endpoint and instagram text payload and response', function () {
    $id = (new GraphApiMessagingService)->send($this->message, $this->connection);
    expect($id)->toBe('instagram-mid');
    Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v25.0/me/messages'
        && $request->hasHeader('Authorization', 'Bearer page-token')
        && $request->data() === ['recipient' => ['id' => 'customer-123'], 'message' => ['text' => 'Hello from the company']]);
    Http::assertSentCount(1);
});

it('uses instagram attachment objects instead of whatsapp media fields', function (string $type) {
    $this->message->update(['attachment_url' => 'https://example.com/media', 'attachment_type' => $type]);
    (new GraphApiMessagingService)->send($this->message, $this->connection);
    Http::assertSent(fn ($request) => $request->data() === [
        'recipient' => ['id' => 'customer-123'],
        'message' => ['attachment' => ['type' => $type, 'payload' => ['url' => 'https://example.com/media']]],
    ]);
})->with(['image', 'video', 'audio']);

it('does not send through another company connection', function () {
    $this->connection->update(['company_id' => Company::factory()->create()->id]);
    try {
        (new GraphApiMessagingService)->send($this->message, $this->connection);
        $this->fail('Expected a company ownership validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('message');
    }
    Http::assertNothingSent();
});

it('does not send through a disconnected instagram connection', function () {
    $this->connection->update(['status' => 'disconnected']);
    try {
        (new GraphApiMessagingService)->send($this->message, $this->connection);
        $this->fail('Expected a disconnected account validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('message');
    }
    Http::assertNothingSent();
});

it('does not treat a whatsapp-shaped response as an instagram delivery acknowledgement', function () {
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wrong-shape']]], 200)]);
    (new GraphApiMessagingService)->send($this->message, $this->connection);
})->throws(UnexpectedValueException::class, 'Meta did not return an Instagram message ID.');
