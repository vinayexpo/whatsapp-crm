<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Conversation;
use App\Services\Ai\ConversationLanguage;
use App\Services\Ai\MultilingualQuality;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConversationLanguageController extends Controller
{
    public function show(Request $request, Conversation $conversation)
    {
        $this->authorizeConversation($request, $conversation, 'view');

        return response()->json(['data' => [
            'languages' => ConversationLanguage::LANGUAGES,
            'preferredLanguage' => $conversation->contact?->preferred_language,
        ]]);
    }

    public function preference(Request $request, Conversation $conversation)
    {
        $this->authorizeConversation($request, $conversation, 'reply');
        $data = $request->validate(['language' => ['present', 'nullable', Rule::in(array_keys(ConversationLanguage::LANGUAGES))]]);
        $contact = $conversation->contact()->where('company_id', $conversation->company_id)->firstOrFail();
        $contact->forceFill(['preferred_language' => $data['language']])->save();

        return response()->json(['data' => ['preferredLanguage' => $contact->preferred_language]]);
    }

    public function translate(Request $request, Conversation $conversation, ConversationLanguage $language)
    {
        $isMessage = $request->has('messageId');
        $this->authorizeConversation($request, $conversation, $isMessage ? 'view' : 'reply');
        $targets = array_keys(ConversationLanguage::LANGUAGES);
        $data = $request->validate([
            'messageId' => ['required_without:draft', 'prohibits:draft', 'uuid'],
            'draft' => ['required_without:messageId', 'prohibits:messageId', 'string', 'max:4000'],
            'target' => ['required', Rule::in($isMessage ? $targets : [...$targets, 'customer'])],
        ]);
        $text = $isMessage
            ? $conversation->messages()->where('direction', 'inbound')->where('uuid', $data['messageId'])->firstOrFail()->text
            : $data['draft'];
        abort_unless(is_string($text) && trim($text) !== '' && mb_strlen($text) <= 4000, 422, 'Choose a text message up to 4,000 characters.');

        abort_if($isMessage && $conversation->channel === 'whatsapp'
            && preg_match('/^Unsupported message type \([^)]*\).*WhatsApp Cloud API\.$/s', $text), 422, 'The original WhatsApp content is unavailable.');

        try {
            $translation = $language->translate($conversation, $text, $data['target'], $isMessage);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['translation' => 'A translation is already in progress. Try again shortly.']);
        }

        return response()->json(['data' => ['text' => $translation]])->header('Cache-Control', 'no-store');
    }

    public function quality(Request $request, MultilingualQuality $quality)
    {
        $company = $this->settingsCompany($request);
        $scenario = $request->validate(['scenario' => 'required|in:telugu,hindi,mixed'])['scenario'];

        return response()->json(['data' => $quality->run($company->id, $scenario)]);
    }

    public function settings(Request $request)
    {
        $company = $this->settingsCompany($request);

        return response()->json(['data' => ['enabled' => (bool) ($company->productivity_settings['matchCustomerLanguage'] ?? false)]]);
    }

    public function updateSettings(Request $request)
    {
        $company = $this->settingsCompany($request);
        $enabled = $request->validate(['enabled' => 'required|boolean'])['enabled'];
        DB::transaction(function () use ($company, $enabled) {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $locked->productivity_settings = array_replace($locked->productivity_settings ?? [], ['matchCustomerLanguage' => (bool) $enabled]);
            $locked->save();
        });

        return response()->json(['data' => ['enabled' => (bool) $enabled]]);
    }

    private function authorizeConversation(Request $request, Conversation $conversation, string $ability): void
    {
        abort_unless($request->user()->company_id && $conversation->company_id === $request->user()->company_id, 404);
        abort_unless(in_array($conversation->channel, ['whatsapp', 'instagram'], true), 404);
        $this->authorize($ability, $conversation);
    }

    private function settingsCompany(Request $request): Company
    {
        abort_unless($request->user()->can('team.manage'), 403);

        return Company::findOrFail($request->user()->company_id);
    }
}
