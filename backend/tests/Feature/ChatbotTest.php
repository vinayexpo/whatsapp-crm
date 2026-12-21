<?php

use App\Models\ApiConnection;
use App\Models\Chatbot;
use App\Models\ChatbotTrainingEntry;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Chatbot\OpenAiChatbotReplyService;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function actingAsChatbotRole(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('rejects unauthenticated chatbot listing', function () {
    $this->getJson('/api/v1/chatbots')->assertUnauthorized();
});

it('lists chatbots for any authenticated role with chatbots.view', function () {
    Chatbot::factory()->count(2)->create();
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson('/api/v1/chatbots');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);
});

it('paginates chatbot listing', function () {
    Chatbot::factory()->count(3)->create();
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson('/api/v1/chatbots?per_page=1');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('meta.current_page'))->toBe(1);
    expect($response->json('meta.last_page'))->toBe(3);
    expect($response->json('meta.per_page'))->toBe(1);
    expect($response->json('meta.total'))->toBe(3);
});

it('filters chatbots by status', function () {
    Chatbot::factory()->create(['status' => 'active']);
    Chatbot::factory()->create(['status' => 'inactive']);
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson('/api/v1/chatbots?status=inactive');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.status'))->toBe('inactive');
});

it('filters chatbots by search matching name', function () {
    Chatbot::factory()->create(['name' => 'Support Helper Bot']);
    Chatbot::factory()->create(['name' => 'Sales Assistant Bot']);
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson('/api/v1/chatbots?search=Support');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.name'))->toBe('Support Helper Bot');
});

it('composes chatbot filters with pagination', function () {
    Chatbot::factory()->count(3)->create(['status' => 'active']);
    Chatbot::factory()->count(2)->create(['status' => 'inactive']);
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson('/api/v1/chatbots?status=active&per_page=2');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);
    expect($response->json('meta.total'))->toBe(3);
});

it('forbids an agent from listing chatbots', function () {
    Chatbot::factory()->count(2)->create();
    $user = actingAsChatbotRole('agent');

    $this->actingAs($user)->getJson('/api/v1/chatbots')->assertForbidden();
});

it('allows an admin to create a chatbot with an auto-generated widget key', function () {
    $admin = actingAsChatbotRole('admin');

    $response = $this->actingAs($admin)->postJson('/api/v1/chatbots', [
        'name' => 'Support Bot',
        'welcomeMessage' => 'Hi there!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Support Bot')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.welcomeMessage', 'Hi there!');

    $widgetKey = $response->json('data.widgetKey');
    expect($widgetKey)->not->toBeNull();
    expect(strlen($widgetKey))->toBe(32);

    $this->assertDatabaseHas('chatbots', ['name' => 'Support Bot']);
});

it('allows assigning a chatbot to a whatsapp api connection', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $user->assignRole('admin');

    $connection = ApiConnection::factory()->connected()->create([
        'company_id' => $company->id,
        'channel' => 'whatsapp',
        'phone_number_id' => 'conn-phone-1',
    ]);

    $response = $this->actingAs($user)->postJson('/api/v1/chatbots', [
        'name' => 'Account Two Bot',
        'apiConnectionId' => $connection->uuid,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.apiConnectionId', $connection->uuid)
        ->assertJsonPath('data.apiConnectionName', $connection->label);

    $this->assertDatabaseHas('chatbots', [
        'name' => 'Account Two Bot',
        'api_connection_id' => $connection->id,
    ]);
});

it('allows selecting an instagram account owned by the chatbot company', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $user->assignRole('admin');
    $connection = ApiConnection::factory()->connected()->create(['company_id' => $company->id, 'channel' => 'instagram', 'instagram_account_id' => 'company-ig']);
    $chatbot = Chatbot::factory()->create(['company_id' => $company->id]);

    $this->actingAs($user)->patchJson("/api/v1/chatbots/{$chatbot->uuid}", ['channels' => ['instagram'], 'apiConnectionId' => $connection->uuid])
        ->assertOk()->assertJsonPath('data.apiConnectionId', $connection->uuid);
});

it('rejects another company instagram account on both create and update', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $user->assignRole('admin');
    $connection = ApiConnection::factory()->connected()->create(['company_id' => Company::factory()->create()->id, 'channel' => 'instagram', 'instagram_account_id' => 'foreign-ig']);
    $chatbot = Chatbot::factory()->create(['company_id' => $company->id]);
    $this->actingAs($user)->postJson('/api/v1/chatbots', ['name' => 'Company bot', 'channels' => ['instagram'], 'apiConnectionId' => $connection->uuid])->assertJsonValidationErrors('apiConnectionId');
    $this->actingAs($user)->patchJson("/api/v1/chatbots/{$chatbot->uuid}", ['apiConnectionId' => $connection->uuid])->assertJsonValidationErrors('apiConnectionId');
    expect($chatbot->fresh()->api_connection_id)->toBeNull();

    $this->actingAs($user)->getJson('/api/v1/api-connections')->assertOk()->assertJsonCount(0, 'data');
});

it('rejects assigning a chatbot to another company api connection', function () {
    $user = actingAsChatbotRole('admin');
    $user->update(['company_id' => Company::factory()->create()->id]);

    $otherCompany = Company::factory()->create();

    $connection = ApiConnection::factory()->connected()->create([
        'company_id' => $otherCompany->id,
        'channel' => 'whatsapp',
        'phone_number_id' => 'conn-phone-2',
    ]);

    $this->actingAs($user)->postJson('/api/v1/chatbots', [
        'name' => 'Rogue Bot',
        'apiConnectionId' => $connection->uuid,
    ])->assertJsonValidationErrors('apiConnectionId');
});

it('allows clearing a chatbot api connection assignment', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $user->assignRole('admin');

    $connection = ApiConnection::factory()->connected()->create([
        'company_id' => $company->id,
        'channel' => 'whatsapp',
        'phone_number_id' => 'conn-phone-3',
    ]);

    $chatbot = Chatbot::factory()->create([
        'company_id' => $company->id,
        'api_connection_id' => $connection->id,
    ]);

    $this->actingAs($user)->patchJson("/api/v1/chatbots/{$chatbot->uuid}", [
        'apiConnectionId' => null,
    ])->assertOk()->assertJsonPath('data.apiConnectionId', null);

    $this->assertDatabaseHas('chatbots', ['id' => $chatbot->id, 'api_connection_id' => null]);
});

it('forbids an agent from creating a chatbot', function () {
    $agent = actingAsChatbotRole('agent');

    $this->actingAs($agent)->postJson('/api/v1/chatbots', [
        'name' => 'Support Bot',
    ])->assertForbidden();
});

it('allows a manager to update a chatbot', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create(['name' => 'Old Name']);

    $response = $this->actingAs($manager)->patchJson("/api/v1/chatbots/{$chatbot->uuid}", [
        'name' => 'New Name',
        'status' => 'inactive',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.status', 'inactive');
});

it('forbids an agent from deleting a chatbot', function () {
    $agent = actingAsChatbotRole('agent');
    $chatbot = Chatbot::factory()->create();

    $this->actingAs($agent)->deleteJson("/api/v1/chatbots/{$chatbot->uuid}")->assertForbidden();
});

it('allows an admin to delete a chatbot', function () {
    $admin = actingAsChatbotRole('admin');
    $chatbot = Chatbot::factory()->create();

    $this->actingAs($admin)->deleteJson("/api/v1/chatbots/{$chatbot->uuid}")->assertOk();

    expect(Chatbot::query()->count())->toBe(0);
});

it('scopes chatbots to the caller company', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userA->assignRole('manager');

    Chatbot::factory()->create(['company_id' => $companyA->id]);
    Chatbot::factory()->create(['company_id' => $companyB->id]);

    $response = $this->actingAs($userA)->getJson('/api/v1/chatbots');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
});

it('404s when accessing a chatbot belonging to another company', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userA->assignRole('manager');

    $foreignChatbot = Chatbot::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA)->getJson("/api/v1/chatbots/{$foreignChatbot->uuid}")->assertNotFound();
});

it('allows a manager to add a manual training entry to a chatbot', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();

    $response = $this->actingAs($manager)->postJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries", [
        'question' => 'What are your hours?',
        'answer' => 'We are open 9-5 Mon-Fri.',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.question', 'What are your hours?')
        ->assertJsonPath('data.source', 'manual');

    expect($chatbot->trainingEntries()->count())->toBe(1);
});

it('lists training entries for a chatbot', function () {
    $chatbot = Chatbot::factory()->create();
    ChatbotTrainingEntry::factory()->count(3)->create(['chatbot_id' => $chatbot->id]);
    $user = actingAsChatbotRole('manager');

    $response = $this->actingAs($user)->getJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries");

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(3);
});

it('allows updating a training entry', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();
    $entry = ChatbotTrainingEntry::factory()->create(['chatbot_id' => $chatbot->id]);

    $response = $this->actingAs($manager)->patchJson(
        "/api/v1/chatbots/{$chatbot->uuid}/training-entries/{$entry->uuid}",
        ['answer' => 'Updated answer.']
    );

    $response->assertOk()->assertJsonPath('data.answer', 'Updated answer.');
});

it('allows deleting a training entry', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();
    $entry = ChatbotTrainingEntry::factory()->create(['chatbot_id' => $chatbot->id]);

    $this->actingAs($manager)->deleteJson(
        "/api/v1/chatbots/{$chatbot->uuid}/training-entries/{$entry->uuid}"
    )->assertOk();

    expect(ChatbotTrainingEntry::query()->count())->toBe(0);
});

it('404s when a training entry does not belong to the given chatbot', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbotA = Chatbot::factory()->create();
    $chatbotB = Chatbot::factory()->create();
    $entry = ChatbotTrainingEntry::factory()->create(['chatbot_id' => $chatbotB->id]);

    $this->actingAs($manager)->patchJson(
        "/api/v1/chatbots/{$chatbotA->uuid}/training-entries/{$entry->uuid}",
        ['answer' => 'Nope.']
    )->assertNotFound();
});

it('defaults general_fallback_enabled to false on creation', function () {
    $admin = actingAsChatbotRole('admin');

    $response = $this->actingAs($admin)->postJson('/api/v1/chatbots', [
        'name' => 'Support Bot',
    ]);

    $response->assertCreated()->assertJsonPath('data.generalFallbackEnabled', false);
});

it('allows toggling general_fallback_enabled and it persists', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create(['general_fallback_enabled' => false]);

    $response = $this->actingAs($manager)->patchJson("/api/v1/chatbots/{$chatbot->uuid}", [
        'generalFallbackEnabled' => true,
    ]);

    $response->assertOk()->assertJsonPath('data.generalFallbackEnabled', true);

    $chatbot->refresh();
    expect($chatbot->general_fallback_enabled)->toBeTrue();

    $show = $this->actingAs($manager)->getJson("/api/v1/chatbots/{$chatbot->uuid}");
    $show->assertOk()->assertJsonPath('data.generalFallbackEnabled', true);
});

it('branches the system prompt wording based on general_fallback_enabled', function () {
    $this->seed(PipelineStagesSeeder::class);

    $strictChatbot = Chatbot::factory()->create(['general_fallback_enabled' => false]);
    $permissiveChatbot = Chatbot::factory()->create(['general_fallback_enabled' => true]);
    $conversation = Conversation::factory()->create(['chatbot_id' => $strictChatbot->id]);

    $service = app(OpenAiChatbotReplyService::class);
    $buildMessages = new ReflectionMethod($service, 'buildMessages');
    $buildMessages->setAccessible(true);

    $strictMessages = $buildMessages->invoke($service, $strictChatbot, $conversation, 'Hello', []);
    $permissiveMessages = $buildMessages->invoke($service, $permissiveChatbot, $conversation, 'Hello', []);

    expect($strictMessages[0]['content'])->toContain("don't have that information");
    expect($permissiveMessages[0]['content'])->toContain('answer helpfully and concisely anyway');
});

it('generates candidate training entries from pasted text without persisting them', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();

    $response = $this->actingAs($manager)->postJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries/generate", [
        'text' => 'Our support hours are 9-5 Monday to Friday. We are closed on public holidays.',
    ]);

    $response->assertOk();
    expect($response->json('data'))->not->toBeEmpty();
    expect($chatbot->trainingEntries()->count())->toBe(0);
});

it('generates candidate training entries from an uploaded text file', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();

    $file = UploadedFile::fake()->createWithContent(
        'faq.txt',
        'Our support hours are 9-5 Monday to Friday.'
    );

    $response = $this->actingAs($manager)->post("/api/v1/chatbots/{$chatbot->uuid}/training-entries/generate", [
        'file' => $file,
    ]);

    $response->assertOk();
    expect($response->json('data'))->not->toBeEmpty();
    expect($chatbot->trainingEntries()->count())->toBe(0);
});

it('rejects generate requests with neither file nor text', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();

    $this->actingAs($manager)
        ->postJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries/generate", [])
        ->assertUnprocessable();
});

it('rejects generate requests with both file and text', function () {
    $manager = actingAsChatbotRole('manager');
    $chatbot = Chatbot::factory()->create();

    $file = UploadedFile::fake()->createWithContent('faq.txt', 'Some content.');

    $this->actingAs($manager)
        ->postJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries/generate", [
            'file' => $file,
            'text' => 'Some pasted text.',
        ])
        ->assertUnprocessable();
});

it('forbids an agent from generating training entries', function () {
    $agent = actingAsChatbotRole('agent');
    $chatbot = Chatbot::factory()->create();

    $this->actingAs($agent)
        ->postJson("/api/v1/chatbots/{$chatbot->uuid}/training-entries/generate", [
            'text' => 'Some text.',
        ])
        ->assertForbidden();
});

it('tests saved chatbot training with an isolated transcript and company language settings', function () {
    $company = Company::factory()->create();
    $company->productivity_settings = ['matchCustomerLanguage' => true];
    $company->save();
    $user = User::factory()->create(['company_id' => $company->id]);
    $user->assignRole('admin');
    $chatbot = Chatbot::factory()->create(['company_id' => $company->id, 'channels' => ['whatsapp']]);
    $chatbot->trainingEntries()->create(['question' => 'Hours?', 'answer' => 'Open from 9 AM', 'source' => 'manual']);
    $settings = new \App\Models\AiAssistantSetting(['base_url' => 'https://example.test/v1', 'api_key' => 'mock-ai-key', 'model' => 'mock-model']);
    $settings->company_id = $company->id;
    $settings->save();
    \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['choices' => [['message' => ['content' => 'Open from 9 AM']]]])]);
    $path = '/api/v1/chatbots/'.$chatbot->uuid.'/preview';
    $this->actingAs($user)->postJson($path, [
        'channel' => 'whatsapp', 'message' => 'What time?', 'history' => [['role' => 'user', 'content' => 'Hello']],
    ])->assertOk()->assertJsonPath('data.reply', 'Open from 9 AM');
    \Illuminate\Support\Facades\Http::assertSent(fn ($request) =>
        str_contains($request['messages'][0]['content'], 'Open from 9 AM')
        && str_contains($request['messages'][0]['content'], 'writing script')
        && $request['messages'][1]['content'] === 'Hello');
    $this->assertDatabaseCount('conversations', 0);
    $this->assertDatabaseCount('messages', 0);
    $this->assertDatabaseHas('ai_usage_records', ['question' => 'Chatbot preview', 'answer' => null]);
    $this->postJson($path, ['channel' => 'instagram', 'message' => 'Hello'])->assertUnprocessable();
    $foreign = Chatbot::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->postJson('/api/v1/chatbots/'.$foreign->uuid.'/preview', ['channel' => 'whatsapp', 'message' => 'Hello'])->assertNotFound();
});

it('keeps saved chatbot tests scoped to their configuration and company', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id]);
    $admin->assignRole('admin');
    $bot = Chatbot::factory()->create(['company_id' => $company->id, 'channels' => ['whatsapp']]);
    $other = Chatbot::factory()->create(['company_id' => Company::factory()->create()->id]);
    $path = "/api/v1/chatbots/{$bot->uuid}/preview-cases";
    $case = ['name' => 'Pricing', 'channel' => 'whatsapp', 'message' => 'What is the price?', 'expected' => '500'];

    $id = $this->actingAs($admin)->postJson($path, $case)->assertOk()->json('data.0.id');
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.expected', '500');
    $this->getJson("/api/v1/chatbots/{$other->uuid}/preview-cases")->assertNotFound();
    $this->deleteJson($path.'/'.$id)->assertOk()->assertJsonCount(0, 'data');
});
