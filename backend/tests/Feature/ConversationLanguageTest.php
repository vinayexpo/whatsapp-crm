<?php

use App\Models\AiAssistantSetting;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerSegment;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\ConversationLanguage;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, PipelineStagesSeeder::class]);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id]);
    $this->admin->assignRole('admin');
    $this->agent = User::factory()->create(['company_id' => $this->company->id]);
    $this->agent->assignRole('agent');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'instagram']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->contact->id, 'channel' => 'instagram']);
    $this->base = '/api/v1/conversations/'.$this->conversation->uuid;
});

function prepareLanguageProvider(Company $company): void
{
    $provider = new AiAssistantSetting(['base_url' => 'https://example.test/v1', 'api_key' => 'test-only', 'model' => 'test']);
    $provider->company_id = $company->id;
    $provider->save();
}

it('translates inbound Instagram text once per target while leaving the original message intact', function () {
    prepareLanguageProvider($this->company);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Do you deliver?']]]])]);
    $message = Message::factory()->create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'text' => 'Meeru delivery chestara?']);
    $payload = ['messageId' => $message->uuid, 'target' => 'en'];
    $this->actingAs($this->agent)->postJson($this->base.'/translate', $payload)->assertOk()->assertJsonPath('data.text', 'Do you deliver?');
    $this->postJson($this->base.'/translate', $payload)->assertOk();
    Http::assertSentCount(1);
    expect($message->fresh()->text)->toBe('Meeru delivery chestara?');
});

it('keeps drafts private, supports a saved locale and rejects mismatched sources', function () {
    prepareLanguageProvider($this->company);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Namaste']]]])]);
    $originalCount = Message::count();
    $this->actingAs($this->agent)->putJson($this->base.'/language', ['language' => 'hi'])->assertOk();
    $this->postJson($this->base.'/translate', ['draft' => 'Hello', 'target' => 'customer'])->assertOk()->assertJsonPath('data.text', 'Namaste');
    $this->postJson($this->base.'/translate', ['draft' => 'Hello', 'target' => 'en', 'messageId' => fake()->uuid()])->assertUnprocessable();
    Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'Translate into Hindi'));
    Http::assertSentCount(1);
    expect(Message::count())->toBe($originalCount);
    $this->assertDatabaseHas('ai_usage_records', ['company_id' => $this->company->id, 'question' => 'Conversation translation', 'answer' => null, 'status' => 'completed']);
});

it('protects tenant boundaries and keeps language matching off until enabled by an admin', function () {
    $foreign = Conversation::factory()->create(['company_id' => Company::factory()->create()->id, 'channel' => 'whatsapp']);
    $this->actingAs($this->agent)->postJson('/api/v1/conversations/'.$foreign->uuid.'/translate', ['draft' => 'Hello', 'target' => 'te'])->assertNotFound();
    $this->putJson('/api/v1/language/settings', ['enabled' => true])->assertForbidden();
    expect(ConversationLanguage::replyInstruction($this->conversation))->toBe('');
    $this->actingAs($this->admin)->putJson('/api/v1/language/settings', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
    expect(ConversationLanguage::replyInstruction($this->conversation->fresh()))->toContain('romanized');
});

it('uses the customer language in live campaign segments', function () {
    $this->actingAs($this->admin)->postJson('/api/v1/productivity/segments', [
        'name' => 'Telugu audience',
        'rules' => [['field' => 'preferredLanguage', 'value' => 'te']],
    ])->assertOk();
    $segment = CustomerSegment::firstOrFail();
    $url = '/api/v1/productivity/segments/'.$segment->uuid.'/preview';
    $this->getJson($url)->assertJsonPath('data.total', 0);
    $this->putJson($this->base.'/language', ['language' => 'te'])->assertOk();
    $this->getJson($url)->assertJsonPath('data.total', 1);
});

it('checks live model replies using synthetic facts without creating a message', function () {
    prepareLanguageProvider($this->company);
    Http::fakeSequence()
        ->push(['choices' => [['message' => ['content' => 'Asha, INR 3500, 18 March 2027. The booking is provisional.']]]])
        ->push(['choices' => [['message' => ['content' => '{"language":false,"name":true,"price":true,"date":true,"commitment":true}']]]]);
    $this->actingAs($this->agent)->postJson('/api/v1/language/quality', ['scenario' => 'mixed'])->assertForbidden();
    $this->actingAs($this->admin)->postJson('/api/v1/language/quality', ['scenario' => 'mixed'])
        ->assertOk()->assertJsonPath('data.checks.language', false)->assertJsonPath('data.checks.commitment', true);
    Http::assertSentCount(2);
    expect(Message::count())->toBe(0);
});

it('rejects translation of WhatsApp system placeholders', function () {
    Http::fake();
    $this->conversation->update(['channel' => 'whatsapp']);
    $message = Message::factory()->create([
        'conversation_id' => $this->conversation->id, 'direction' => 'inbound',
        'text' => "Unsupported message type (unknown) - its content can't be displayed by the WhatsApp Cloud API.",
    ]);
    $this->actingAs($this->agent)->postJson($this->base.'/translate', ['target' => 'en', 'messageId' => $message->uuid])->assertUnprocessable();
    Http::assertNothingSent();
});
