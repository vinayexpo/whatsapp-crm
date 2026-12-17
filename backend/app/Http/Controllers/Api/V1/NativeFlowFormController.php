<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\WhatsappFlowResource;
use App\Models\ApiConnection;
use App\Models\WhatsappFlow;
use App\Services\Flows\NativeFlowForms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class NativeFlowFormController extends Controller
{
    private function connection(Request $request, ApiConnection $connection): void
    {
        abort_unless($request->user()->can('campaigns.manage'), 403);
        abort_unless($connection->company_id === $request->user()->company_id && $connection->channel === 'whatsapp', 404);
        abort_unless($connection->status === 'connected' && $connection->access_token && $connection->waba_id, 422, 'Connect this WhatsApp account first.');
    }

    public function save(Request $request, ApiConnection $apiConnection, NativeFlowForms $forms, ?WhatsappFlow $whatsappFlow = null)
    {
        $this->connection($request, $apiConnection);
        abort_if($whatsappFlow && ($whatsappFlow->api_connection_id !== $apiConnection->id || $whatsappFlow->status !== 'draft'), 422, 'Only a draft from this number can be edited.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'screens' => ['required', 'array', 'min:1', 'max:10'],
            'screens.*.title' => ['required', 'string', 'max:30'], 'screens.*.fields' => ['required', 'array', 'min:1', 'max:8'],
            'screens.*.fields.*.name' => ['required', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'screens.*.fields.*.label' => ['required', 'string', 'max:60'],
            'screens.*.fields.*.type' => ['required', 'in:TextInput,TextArea,DatePicker,Dropdown,OptIn'],
            'screens.*.fields.*.inputType' => ['sometimes', 'in:text,email,phone,number'],
            'screens.*.fields.*.required' => ['required', 'boolean'],
            'screens.*.fields.*.options' => ['sometimes', 'array', 'max:30'], 'screens.*.fields.*.options.*' => ['string', 'max:30'],
        ]);
        $names = [];
        foreach ($data['screens'] as $screen) {
            foreach ($screen['fields'] as $field) {
                if (in_array($field['name'], $names, true)) {
                    throw ValidationException::withMessages(['screens' => 'Each field key must be unique across all screens.']);
                }
                if ($field['type'] === 'Dropdown' && empty($field['options'])) {
                    throw ValidationException::withMessages(['screens' => 'Dropdown fields need at least one option.']);
                }
                $names[] = $field['name'];
            }
        }
        $flow = $whatsappFlow;
        if (! $flow) {
            $response = Http::withToken($apiConnection->access_token)->timeout(30)->post($forms->url($apiConnection->waba_id.'/flows'), ['name' => $data['name'], 'categories' => ['OTHER']])->throw();
            abort_unless($response->json('id'), 502, 'Meta did not return a Flow identifier.');
            $flow = new WhatsappFlow(['api_connection_id' => $apiConnection->id, 'meta_flow_id' => $response->json('id'), 'name' => $data['name'], 'status' => 'draft', 'categories' => ['OTHER']]);
            $flow->company_id = $apiConnection->company_id;
        }
        $flow->synced_at = now();
        $flow->definition = $data['screens'];
        $flow->name = $data['name'];
        // Persist the remote ID even if asset validation fails, allowing repair.
        $flow->save();
        Http::withToken($apiConnection->access_token)->timeout(30)->post($forms->url($flow->meta_flow_id), ['name' => $data['name']])->throw();
        $forms->upload($apiConnection, $flow);

        return response()->json(['data' => new WhatsappFlowResource($flow->load('apiConnection'))], $whatsappFlow ? 200 : 201);
    }

    public function lifecycle(Request $request, WhatsappFlow $whatsappFlow, NativeFlowForms $forms)
    {
        $connection = $whatsappFlow->apiConnection;
        $this->connection($request, $connection);
        $data = $request->validate(['action' => ['required', 'in:publish,deprecate,delete']]);
        $action = $data['action'];
        abort_if($action === 'publish' && ($whatsappFlow->status !== 'draft' || ! $whatsappFlow->definition), 422, 'Save and validate a form draft before publishing.');
        abort_if($action === 'delete' && $whatsappFlow->status !== 'draft', 422, 'Only draft forms can be deleted. Deprecate published forms instead.');
        abort_if($action === 'deprecate' && $whatsappFlow->status !== 'published', 422, 'Only published forms can be deprecated.');
        if ($action === 'publish') {
            $forms->upload($connection, $whatsappFlow);
        }
        $http = Http::withToken($connection->access_token)->timeout(30);
        $response = $action === 'delete' ? $http->delete($forms->url($whatsappFlow->meta_flow_id))->throw()
            : $http->post($forms->url($whatsappFlow->meta_flow_id.'/'.$action))->throw();
        abort_unless($response->json('success') === true, 502, 'Meta did not confirm this change. Refresh before retrying.');
        if ($action === 'delete') {
            $whatsappFlow->delete();
        } else {
            $whatsappFlow->update(['status' => $action === 'publish' ? 'published' : 'deprecated']);
        }

        return response()->noContent();
    }
}
