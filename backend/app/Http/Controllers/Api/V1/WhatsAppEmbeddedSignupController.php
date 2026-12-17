<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiConnectionResource;
use App\Models\ApiConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class WhatsAppEmbeddedSignupController extends Controller
{
    /**
     * Exchange the Facebook JS SDK's authorization code for a long-lived
     * access token and create a new, separate coexistence ApiConnection —
     * never overwrites an existing manually-connected row for the company.
     */
    public function exchange(Request $request): JsonResponse
    {
        $this->authorize('create', ApiConnection::class);

        $data = $request->validate([
            'code' => ['required', 'string'],
            'wabaId' => ['required', 'string'],
            'phoneNumberId' => ['required', 'string'],
            'waBusinessAppPhoneNumber' => ['nullable', 'string'],
            'coexistence' => ['sometimes', 'boolean'],
            'registrationPin' => ['sometimes', 'nullable', 'digits:6'],
        ]);

        abort_unless($request->user()->company_id, 422, 'Choose a company workspace first.');
        abort_unless(config('services.meta.app_id') && config('services.meta.app_secret'), 422, 'The platform Meta app must be configured before embedded signup can complete.');
        $accessToken = $this->exchangeCodeForToken($data['code']);
        $base = 'https://graph.facebook.com/'.config('services.meta.graph_version', 'v25.0');
        $coexistence = $data['coexistence'] ?? true;
        $pin = $data['registrationPin'] ?? (string) random_int(100000, 999999);
        try {
            // Browser session data is untrusted. Verify the number belongs to
            // the granted account before saving credentials or subscribing.
            $phone = Http::withToken($accessToken)->timeout(30)->get($base.'/'.$data['wabaId'].'/phone_numbers', ['fields' => 'id,display_phone_number,verified_name', 'limit' => 100])->throw();
            $selected = collect($phone->json('data', []))->firstWhere('id', $data['phoneNumberId']);
            if (! $selected) {
                throw ValidationException::withMessages(['phoneNumberId' => 'Meta did not grant this number on the selected WhatsApp account. Select it again in signup.']);
            }
            $existing = ApiConnection::withoutGlobalScopes()->where('channel', 'whatsapp')->where('phone_number_id', $data['phoneNumberId'])->first();
            abort_if($existing && $existing->company_id !== $request->user()->company_id, 422, 'This number is already connected to another workspace.');
            $subscription = Http::withToken($accessToken)->timeout(30)->post($base.'/'.$data['wabaId'].'/subscribed_apps')->throw();
            abort_unless($subscription->json('success') === true, 422, 'Meta did not confirm the webhook subscription. Try signup again.');
            if (! $coexistence) {
                $registration = Http::withToken($accessToken)->timeout(30)->post($base.'/'.$data['phoneNumberId'].'/register', ['messaging_product' => 'whatsapp', 'pin' => $pin])->throw();
                abort_unless($registration->json('success') === true, 422, 'Meta did not confirm number registration. Check the number PIN and try again.');
            }
        } catch (RequestException $e) {
            throw ValidationException::withMessages(['code' => 'Meta could not finish account verification, webhook subscription or number registration: '.($e->response->json('error.message') ?? 'Check the granted permissions and retry.')]);
        }

        $apiConnection = $existing ?? new ApiConnection;
        $apiConnection->fill([
            'channel' => 'whatsapp',
            'label' => $selected['verified_name'] ?? 'WhatsApp Business API',
            'account_name' => $selected['verified_name'] ?? 'WhatsApp Business API',
            'identifier' => $data['wabaId'],
            'status' => 'connected',
            'access_token' => $accessToken,
            'app_secret' => config('services.meta.app_secret'),
            'waba_id' => $data['wabaId'],
            'phone_number_id' => $data['phoneNumberId'],
            'connected_at' => now(),
            'onboarding_type' => $coexistence ? 'coexistence' : 'embedded',
            'smb_app_linked_at' => $coexistence ? now() : null,
            'wa_business_app_phone_number' => $data['waBusinessAppPhoneNumber'] ?? null,
        ]);
        $apiConnection->company_id = $request->user()->company_id;
        if (! $coexistence) {
            $apiConnection->registration_pin = $pin;
        }
        $apiConnection->save();

        return response()->json(['data' => new ApiConnectionResource($apiConnection)], 201);
    }

    private function exchangeCodeForToken(string $code): string
    {
        try {
            $response = Http::asForm()->timeout(30)->get('https://graph.facebook.com/'.config('services.meta.graph_version', 'v25.0').'/oauth/access_token', [
                'client_id' => config('services.meta.app_id'),
                'client_secret' => config('services.meta.app_secret'),
                'code' => $code,
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'code' => "Couldn't reach Meta's servers to complete the signup. Check your network and try again.",
            ]);
        }

        if ($response->failed() || ! $response->json('access_token')) {
            throw ValidationException::withMessages([
                'code' => 'Meta rejected the signup authorization code. Please try connecting again.',
            ]);
        }

        return $response->json('access_token');
    }
}
