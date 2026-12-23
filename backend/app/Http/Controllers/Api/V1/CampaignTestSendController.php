<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\WhatsappTemplate;
use App\Services\Campaigns\CampaignPreflight;
use App\Services\Campaigns\CampaignTemplatePayload;
use App\Services\Messaging\MarketingConsent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CampaignTestSendController extends Controller
{
    public function __invoke(Request $request, CampaignTemplatePayload $payloads, CampaignPreflight $preflight)
    {
        $this->authorize('create', Campaign::class);
        $company = $request->user()->company_id;
        abort_unless($company, 403);
        $data = $request->validate([
            'phone' => ['required', 'regex:/^[1-9]\d{7,14}$/D'],
            'confirm' => 'accepted',
            'templateId' => 'required|uuid',
            'variables' => 'present|array|max:100',
            'variables.*' => 'nullable|string|max:2000',
            'media' => 'nullable|url:https|max:2000',
        ]);
        $template = WhatsappTemplate::where('company_id', $company)->where('uuid', $data['templateId'])->where('status', 'approved')->firstOrFail();
        if (strtolower($template->category) === 'marketing') {
            $destination = new Contact(['channel' => 'whatsapp', 'handle' => $data['phone']]);
            $destination->company_id = $company;
            abort_if(app(MarketingConsent::class)->suppressed($destination), 422, 'This number has opted out of marketing messages.');
        }
        $connection = $template->apiConnection;
        abort_unless($connection && $connection->company_id === $company && $connection->channel === 'whatsapp'
            && $connection->status === 'connected' && $connection->access_token && preg_match('/^\d+$/D', $connection->phone_number_id), 422, 'Connect the WhatsApp number that owns this approved template.');
        foreach ($preflight->variables($template) as $key) {
            $value = trim($data['variables'][$key] ?? '');
            abort_if($value === '', 422, 'Fill in all required template values first.');
            abort_if(str_starts_with($key, 'card_') && (! str_starts_with($value, 'https://') || ! filter_var($value, FILTER_VALIDATE_URL)), 422, 'Use a public HTTPS URL for every carousel image.');
        }
        $header = collect($template->components)->firstWhere('type', 'HEADER');
        abort_if(in_array($header['format'] ?? null, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && empty($data['media']), 422, 'Enter a public HTTPS URL for the template header to send a test.');
        $templatePayload = $payloads->build($template, $data['variables'], $data['media'] ?? null, 'test-'.Str::uuid());
        $message = ['messaging_product' => 'whatsapp', 'to' => $data['phone'], 'type' => 'template',
            'template' => ['name' => $templatePayload['name'], 'language' => ['code' => $templatePayload['language']]]];
        if ($templatePayload['components']) {
            $message['template']['components'] = $templatePayload['components'];
        }
        if ($connection->waba_id) {
            $message['messaging_account_id'] = (string) $connection->waba_id;
        }
        try {
            $response = Http::withToken($connection->access_token)->connectTimeout(5)->timeout(20)->post(
                'https://graph.facebook.com/'.config('services.meta.graph_version', 'v25.0').'/'.$connection->phone_number_id.'/messages', $message,
            );
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(502, 'Meta did not confirm the test. Check the recipient device before trying again.');
        }
        abort_unless($response->successful() && $response->json('messages.0.id'), 422,
            'Meta rejected the test (code '.(int) $response->json('error.code').'). Open the sending connection and check the template, phone number and parameters.');

        return response()->json(['data' => ['accepted' => true]]);
    }
}
