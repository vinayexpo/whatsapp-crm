<?php

use App\Models\ApiConnection;
use App\Models\CommerceSetting;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SalesQuote;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\Ai\OpenAiCompletionClient;
use App\Services\Ai\WorkspaceAgents;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Messaging\MessagingDriverResolver;
use App\Services\Productivity\SalesWorkflow;
use Database\Seeders\PipelineStagesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PipelineStagesSeeder::class);
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'status' => 'active']);
    $this->admin->assignRole('admin');
    $this->contact = Contact::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp']);
    $this->connection = ApiConnection::factory()->connected()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp', 'access_token' => 'test-token']);
    $this->conversation = Conversation::factory()->create(['company_id' => $this->company->id, 'channel' => 'whatsapp',
        'contact_id' => $this->contact->id, 'api_connection_id' => $this->connection->id]);
    $this->path = '/api/v1/conversations/'.$this->conversation->uuid.'/sales';
});

function salesMessage(Conversation $conversation, string $text): Message
{
    return Message::create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'text' => $text,
        'status' => 'delivered', 'external_message_id' => fake()->uuid(), 'sent_at' => now()]);
}

it('captures configured sales answers and waits for required details before handing off', function () {
    $this->company->forceFill(['agent_settings' => ['roles' => ['sales'], 'channels' => ['whatsapp'], 'owner_id' => $this->admin->id],
        'sales_settings' => ['fields' => [['key' => 'budget', 'label' => 'Budget', 'question' => 'What is your budget?'],
            ['key' => 'visit', 'label' => 'Visit day', 'question' => 'Which day can you visit?']]]])->save();
    $this->mock(OpenAiCompletionClient::class)->shouldReceive('complete')->twice()->andReturn(
        json_encode(['action' => 'qualify', 'requirements' => ['budget' => '70 lakh', 'unknown' => 'ignore']]),
        json_encode(['action' => 'qualify', 'requirements' => ['visit' => 'Sunday']]),
    );
    $sender = $this->mock(CommerceMessageSender::class);
    $sender->shouldReceive('send')->once()->withArgs(fn ($conversation, $message) => $message === 'Which day can you visit?')->andReturn(new Message);
    $sender->shouldReceive('send')->once()->withArgs(fn ($conversation, $message) => str_contains($message, 'handed'))->andReturn(new Message);
    $agents = app(WorkspaceAgents::class);
    $agents->handle($this->conversation, salesMessage($this->conversation, 'I have 70 lakh.'));
    expect($this->contact->fresh()->sales_requirements)->toBe(['budget' => '70 lakh']);
    expect($this->conversation->fresh()->agent_paused_at)->toBeNull();
    $agents->handle($this->conversation, salesMessage($this->conversation, 'Sunday'));
    expect($this->contact->fresh()->sales_requirements)->toBe(['budget' => '70 lakh', 'visit' => 'Sunday']);
    expect($this->conversation->fresh()->agent_paused_at)->not->toBeNull();
    $this->actingAs($this->admin)->getJson('/api/v1/contacts?requirement=budget&requirementValue=70%20lakh')
        ->assertOk()->assertJsonPath('data.0.id', $this->contact->uuid);
});

it('requires customer acceptance and verifies a Razorpay deposit against the quote', function () {
    $this->actingAs($this->admin)->postJson($this->path, ['title' => 'Photography', 'terms' => 'Studio session',
        'total' => 100000, 'requestedAmount' => 25000, 'validDays' => 7])->assertOk();
    $quote = SalesQuote::sole();
    $this->postJson($this->path.'/'.$quote->uuid, ['action' => 'payment'])->assertUnprocessable();
    salesMessage($this->conversation, 'Please send the quote.');
    $this->mock(CommerceMessageSender::class)->shouldReceive('send')->times(3)->andReturn(new Message);
    $this->postJson($this->path.'/'.$quote->uuid, ['action' => 'send'])->assertOk();
    app(SalesWorkflow::class)->accept($this->conversation, salesMessage($this->conversation, 'ACCEPT '.$quote->reference));
    $payload = ['id' => 'plink_TEST', 'reference_id' => $quote->reference, 'currency' => 'INR', 'amount' => 25000,
        'short_url' => 'https://rzp.io/i/sample', 'status' => 'created', 'amount_paid' => 0];
    CommerceSetting::factory()->create(['company_id' => $this->company->id, 'razorpay_key_id' => 'test-key', 'razorpay_key_secret' => 'test-secret']);
    Http::fake(['api.razorpay.com/v1/payment_links' => Http::response($payload),
        'api.razorpay.com/v1/payment_links/plink_TEST' => Http::response([...$payload, 'status' => 'paid', 'amount_paid' => 25000])]);
    $this->postJson($this->path.'/'.$quote->uuid, ['action' => 'payment'])->assertOk()->assertJsonPath('data.quotes.0.status', 'payment_pending');
    $this->postJson($this->path.'/'.$quote->uuid, ['action' => 'refresh'])->assertOk()->assertJsonPath('data.quotes.0.status', 'deposit_paid');
    $this->postJson($this->path.'/'.$quote->uuid, ['action' => 'payment'])->assertUnprocessable();
    Http::assertSentCount(2);
});

it('stops an automatic reminder after the customer replies', function () {
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'api_connection_id' => $this->connection->id,
        'status' => 'approved', 'category' => 'utility', 'body' => 'Your booking enquiry is still open.', 'components' => []]);
    $this->company->forceFill(['sales_settings' => ['reminders' => ['booking' => ['template' => $template->uuid, 'hours' => 1]]]])->save();
    $this->contact->forceFill(['marketing_consented_at' => now()])->save();
    $workflow = app(SalesWorkflow::class);
    $initial = salesMessage($this->conversation, 'Show me a time.');
    $workflow->schedule($this->conversation, 'booking', 'test', $initial->id);
    salesMessage($this->conversation, 'I have booked already.');
    $this->travel(2)->hours();
    $this->mock(MessagingDriverResolver::class)->shouldNotReceive('forConnection');
    $workflow->remind(DB::table('sales_reminders')->value('id'), app(MessagingDriverResolver::class));
    expect(DB::table('sales_reminders')->value('status'))->toBe('customer_replied');
});

it('sends at most one approved reminder for an open booking enquiry', function () {
    $template = WhatsappTemplate::factory()->create(['company_id' => $this->company->id, 'api_connection_id' => $this->connection->id,
        'status' => 'approved', 'category' => 'utility', 'body' => 'Your booking enquiry is open.', 'components' => []]);
    $this->company->forceFill(['sales_settings' => ['reminders' => ['booking' => ['template' => $template->uuid, 'hours' => 1]]]])->save();
    $this->contact->forceFill(['marketing_consented_at' => now()])->save();
    $workflow = app(SalesWorkflow::class);
    $initial = salesMessage($this->conversation, 'Can I book?');
    $workflow->schedule($this->conversation, 'booking', 'test', $initial->id);
    $workflow->schedule($this->conversation, 'booking', 'second', $initial->id);
    expect(DB::table('sales_reminders')->count())->toBe(1);
    $this->travel(2)->hours();
    $outbound = \Mockery::mock(\App\Services\Messaging\OutboundMessageServiceInterface::class);
    $outbound->shouldReceive('send')->once()->andReturn('wamid.sales.reminder');
    $resolver = $this->mock(MessagingDriverResolver::class);
    $resolver->shouldReceive('forConnection')->once()->andReturn($outbound);
    $workflow->remind(DB::table('sales_reminders')->value('id'), $resolver);
    $workflow->remind(DB::table('sales_reminders')->value('id'), $resolver);
    expect(DB::table('sales_reminders')->value('status'))->toBe('sent');
});
