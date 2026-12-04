<?php

use App\Jobs\SendCampaignMessage;
use App\Models\WhatsappTemplate;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

it('includes Flow actions alongside media and body parameters using original button indexes', function () {
    $template = new WhatsappTemplate(['name' => 'school', 'language' => 'en', 'body' => 'Hello {{1}}', 'components' => [
        ['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Hello {{1}}'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => 'https://example.com'], ['type' => 'FLOW', 'flow_id' => '123']]],
    ]]);
    $job = new SendCampaignMessage(77);
    $payload = (new ReflectionMethod($job, 'buildTemplatePayload'))->invoke($job, $template, ['1' => 'School'], 'https://example.com/image.jpg');
    expect($payload['components'][0]['parameters'][0]['type'])->toBe('image')
        ->and($payload['components'][1]['parameters'][0]['text'])->toBe('School')
        ->and($payload['components'][2])->toBe(['type' => 'button', 'sub_type' => 'flow', 'index' => '1', 'parameters' => [['type' => 'action', 'action' => ['flow_token' => 'campaign-77-button-1']]]]);
});

it('retains complete structured Meta error details instead of the truncated exception summary', function () {
    $details = str_repeat('The Flow parameter needs attention. ', 30);
    $response = new Response(new PsrResponse(400, [], json_encode(['error' => ['code' => 131009, 'message' => 'Parameter value is not valid', 'error_data' => ['details' => $details]]])));
    $job = new SendCampaignMessage(77);
    $reason = (new ReflectionMethod($job, 'describeSendFailure'))->invoke($job, new RequestException($response), null);
    expect($reason)->toStartWith('Meta 131009:')->toContain($details)->not->toContain('(truncated');
});
