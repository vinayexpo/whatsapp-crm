<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\SalesQuote;
use App\Models\WhatsappTemplate;
use App\Services\Commerce\CommerceMessageSender;
use App\Services\Productivity\SalesPayments;
use App\Services\Productivity\SalesWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SalesWorkflowController extends Controller
{
    public function fields(Request $request)
    {
        $this->authorize('viewAny', \App\Models\Contact::class);
        abort_unless($request->user()->company_id, 403);

        return response()->json(['data' => $request->user()->company?->sales_settings['fields'] ?? []]);
    }

    public function settings(Request $request)
    {
        $company = $this->manager($request);
        $templates = WhatsappTemplate::where('company_id', $company->id)->where('status', 'approved')->where('category', 'utility')
            ->orderBy('name')->get()->filter(SalesWorkflow::templateAllowed(...))->values()->map->only(['uuid', 'name', 'language']);

        return response()->json(['data' => [
            'fields' => $company->sales_settings['fields'] ?? [], 'reminders' => $company->sales_settings['reminders'] ?? [],
            'templates' => $templates,
        ]]);
    }

    public function updateSettings(Request $request)
    {
        $company = $this->manager($request);
        $data = $request->validate([
            'fields' => 'present|array|list|max:8',
            'fields.*' => 'required|array:key,label,question',
            'fields.*.key' => ['required', 'distinct', 'regex:/^[a-z][a-z0-9_]{0,39}$/D'],
            'fields.*.label' => 'required|string|max:60',
            'fields.*.question' => 'required|string|max:180',
            'reminders' => 'present|array:quote,booking,payment',
            'reminders.*' => 'required|array:template,hours',
            'reminders.*.template' => 'required|uuid',
            'reminders.*.hours' => 'required|integer|min:1|max:168',
        ]);
        foreach ($data['reminders'] as $rule) {
            $template = WhatsappTemplate::where('company_id', $company->id)->where('uuid', $rule['template'])->first();
            abort_unless($template && SalesWorkflow::templateAllowed($template), 422, 'Select an approved utility template without variables, media or buttons.');
        }
        $company->forceFill(['sales_settings' => $data])->save();

        return $this->settings($request);
    }

    public function index(Request $request, Conversation $conversation)
    {
        $this->access($request, $conversation);
        $quotes = SalesQuote::where('company_id', $conversation->company_id)->where('conversation_id', $conversation->id)->latest('id')->limit(25)->get();
        $settings = $conversation->company?->sales_settings ?? [];

        return response()->json(['data' => [
            'quotes' => $quotes,
            'canRequestPayment' => $request->user()->can('payments.manage'),
            'reminders' => \Illuminate\Support\Facades\DB::table('sales_reminders')->where('company_id', $conversation->company_id)
                ->where('conversation_id', $conversation->id)->latest('id')->limit(8)->get(['id', 'kind', 'status', 'due_at']),
            'fields' => $settings['fields'] ?? [],
            'requirements' => $conversation->contact?->sales_requirements ?? [],
        ]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, Conversation $conversation)
    {
        $this->access($request, $conversation);
        abort_unless($conversation->channel === 'whatsapp', 422, 'Quotes are available in WhatsApp conversations.');
        $data = $request->validate([
            'title' => 'required|string|max:120', 'terms' => 'required|string|max:1200',
            'total' => 'required|integer|min:100|max:10000000000',
            'requestedAmount' => 'required|integer|min:100|lte:total',
            'validDays' => 'required|integer|min:1|max:90',
        ]);
        SalesQuote::create([
            'company_id' => $conversation->company_id, 'conversation_id' => $conversation->id,
            'reference' => 'Q-'.strtoupper(Str::random(12)), 'title' => $data['title'], 'terms' => $data['terms'],
            'total' => $data['total'], 'requested_amount' => $data['requestedAmount'], 'expires_at' => now()->addDays($data['validDays']),
        ]);

        return $this->index($request, $conversation);
    }

    public function quoteAction(Request $request, Conversation $conversation, string $quote, CommerceMessageSender $sender, SalesPayments $payments, SalesWorkflow $sales)
    {
        $this->access($request, $conversation);
        $data = $request->validate(['action' => 'required|in:send,payment,refresh', 'providerId' => 'nullable|string|max:80']);
        $row = SalesQuote::where('company_id', $conversation->company_id)->where('conversation_id', $conversation->id)->where('uuid', $quote)->firstOrFail();
        Cache::lock('sales-quote:'.$row->id, 60)->block(2, function () use ($request, $conversation, $row, $data, $sender, $payments, $sales): void {
            $row->refresh();
            if ($data['action'] === 'refresh') {
                abort_unless($request->user()->can('payments.manage') && $row->accepted_at, 403);
                $payments->refresh($row, $data['providerId'] ?? null);
                return;
            }

            $connection = $conversation->apiConnection;
            abort_unless($conversation->channel === 'whatsapp' && $connection?->company_id === $conversation->company_id
                && $connection->channel === 'whatsapp' && $connection->status === 'connected' && $connection->access_token, 422, 'Connect the WhatsApp sender for this conversation.');
            abort_unless($conversation->messages()->where('direction', 'inbound')->whereNotNull('external_message_id')
                ->where('sent_at', '>', now()->subHours(24))->exists(), 422, 'A recent customer WhatsApp message is required before sending quote or payment details.');
            if ($data['action'] === 'send') {
                abort_unless($row->status === 'draft' && $row->expires_at->isFuture(), 422, 'Only an unexpired draft can be sent.');
                $row->update(['status' => 'sending']);
                $total = $this->amount($row->total);
                $payment = $this->amount($row->requested_amount);
                $message = $sender->send($conversation, "{$row->reference}: {$row->title}\n{$row->terms}\nTotal {$total}. Requested payment {$payment}.\nValid until {$row->expires_at->toIso8601String()}.\nReply ACCEPT {$row->reference} to approve.", origin: 'sales-quote');
                $row->update(['status' => 'sent']);
                $sales->schedule($conversation, 'quote', (string) $row->id, $message->id, $row);
                return;
            }

            abort_unless($request->user()->can('payments.manage'), 403);
            abort_unless(in_array($row->status, ['accepted', 'payment_pending'], true) && ! $row->payment_sent_at, 422, 'This quote must be accepted and await its first payment request.');
            $payments->prepare($row);
            abort_unless($row->status === 'payment_pending', 422, 'This payment link is no longer open.');
            // Claim before delivery to prevent duplicate requests after an ambiguous send.
            $row->update(['payment_sent_at' => now()]);
            $message = $sender->send($conversation, 'Payment for '.$row->reference.' ('.$this->amount($row->requested_amount).'): '.$row->payment_url, origin: 'sales-payment');
            $sales->schedule($conversation, 'payment', (string) $row->id, $message->id, $row);
        });

        return $this->index($request, $conversation);
    }

    private function access(Request $request, Conversation $conversation): void
    {
        $user = $request->user();
        abort_unless($user->company_id && $conversation->company_id === $user->company_id, 404);
        abort_unless($user->can('conversations.reply') && ($user->role() !== 'agent' || $conversation->assigned_to === $user->id), 403);
    }

    private function manager(Request $request): Company
    {
        abort_unless($request->user()->company_id && $request->user()->can('team.manage'), 403);

        return Company::findOrFail($request->user()->company_id);
    }

    private function amount(int $minor): string
    {
        return 'INR '.number_format($minor / 100, 2);
    }
}
