<?php

use App\Models\ChatMenuFlow;
use App\Models\Chatbot;
use App\Models\Company;
use App\Models\Message;
use Database\Seeders\PipelineStagesSeeder;

beforeEach(function () {
    $this->seed(PipelineStagesSeeder::class);
});

function createWidgetChatbot(array $attributes = []): Chatbot
{
    return Chatbot::factory()->create(array_merge(
        ['company_id' => Company::factory()->create()->id],
        $attributes
    ));
}

it('starts a chat menu flow and returns its buttons when the widget message matches the trigger keyword', function () {
    $chatbot = createWidgetChatbot();
    ChatMenuFlow::factory()->create([
        'company_id' => $chatbot->company_id,
        'channel' => 'both',
        'status' => 'active',
        'trigger_keyword' => 'services',
    ]);

    $this->postJson('/api/widget/profile', ['name' => 'Asha', 'phone' => '+919876543210'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor',
    ])->assertOk();

    $response = $this->postJson('/api/widget/messages', ['text' => 'services'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor',
    ]);

    $response->assertCreated();
    expect($response->json('data.reply'))->toBe('What are you looking for?');
    expect($response->json('data.message.buttons'))->toHaveCount(2);
});

it('advances the flow when the widget submits a button id as plain text', function () {
    $chatbot = createWidgetChatbot();
    $flow = ChatMenuFlow::factory()->create([
        'company_id' => $chatbot->company_id,
        'channel' => 'both',
        'status' => 'active',
        'trigger_keyword' => 'services',
    ]);

    $this->postJson('/api/widget/profile', ['name' => 'Asha', 'phone' => '+919876543210'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-2',
    ])->assertOk();

    $this->postJson('/api/widget/messages', ['text' => 'services'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-2',
    ])->assertCreated();

    $rootNode = collect($flow->nodes)->firstWhere('id', $flow->entry_node_id);
    $cateringButton = collect($rootNode['buttons'])->firstWhere('label', 'Catering');

    $response = $this->postJson('/api/widget/messages', ['text' => $cateringButton['id']], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-2',
    ]);

    $response->assertCreated();
    expect($response->json('data.reply'))->toContain('catering');

    $inboundClick = Message::query()
        ->where('direction', 'inbound')
        ->where('text', $cateringButton['id'])
        ->first();
    expect($inboundClick)->not->toBeNull();
});

it('stores the button label as the visible text instead of the raw button id when the widget submits buttonLabel', function () {
    $chatbot = createWidgetChatbot();
    $flow = ChatMenuFlow::factory()->create([
        'company_id' => $chatbot->company_id,
        'channel' => 'both',
        'status' => 'active',
        'trigger_keyword' => 'services',
    ]);

    $this->postJson('/api/widget/profile', ['name' => 'Asha', 'phone' => '+919876543210'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-3',
    ])->assertOk();

    $this->postJson('/api/widget/messages', ['text' => 'services'], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-3',
    ])->assertCreated();

    $rootNode = collect($flow->nodes)->firstWhere('id', $flow->entry_node_id);
    $cateringButton = collect($rootNode['buttons'])->firstWhere('label', 'Catering');

    $response = $this->postJson('/api/widget/messages', [
        'text' => $cateringButton['id'],
        'buttonLabel' => $cateringButton['label'],
    ], [
        'X-Widget-Key' => $chatbot->widget_key,
        'X-Visitor-Id' => 'widget-flow-visitor-3',
    ]);

    $response->assertCreated();
    expect($response->json('data.reply'))->toContain('catering');

    $inboundClick = Message::query()
        ->where('direction', 'inbound')
        ->where('interactive_reply_id', $cateringButton['id'])
        ->first();

    expect($inboundClick)->not->toBeNull();
    expect($inboundClick->text)->toBe($cateringButton['label']);
});
