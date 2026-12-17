<?php

namespace App\Services\Flows;

use App\Models\ApiConnection;
use App\Models\WhatsappFlow;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class NativeFlowForms
{
    public function compile(array $screens): array
    {
        $prior = [];
        $result = [];
        foreach ($screens as $index => $screen) {
            $id = 'SCREEN_'.$index;
            $terminal = $index === count($screens) - 1;
            $children = [];
            $payload = [];
            foreach ($prior as $key => $type) {
                $payload[$key] = '${data.'.$key.'}';
            }
            $data = [];
            foreach ($prior as $key => $type) {
                $data[$key] = ['type' => $type, '__example__' => $type === 'boolean' ? true : 'Example'];
            }
            foreach ($screen['fields'] as $field) {
                $key = $field['name'];
                $component = ['type' => $field['type'], 'name' => $key, 'label' => $field['label'], 'required' => $field['required'] ?? false];
                if ($field['type'] === 'TextInput') {
                    $component['input-type'] = $field['inputType'] ?? 'text';
                }
                if ($field['type'] === 'Dropdown') {
                    $component['data-source'] = array_map(fn ($option) => ['id' => $option, 'title' => $option], $field['options'] ?? []);
                }
                $children[] = $component;
                $payload[$key] = '${form.'.$key.'}';
                $prior[$key] = $field['type'] === 'OptIn' ? 'boolean' : 'string';
            }
            $action = $terminal ? ['name' => 'complete', 'payload' => $payload]
                : ['name' => 'navigate', 'next' => ['type' => 'screen', 'name' => 'SCREEN_'.($index + 1)], 'payload' => $payload];
            $children[] = ['type' => 'Footer', 'label' => $terminal ? 'Submit' : 'Continue', 'on-click-action' => $action];
            $result[] = array_filter(['id' => $id, 'title' => $screen['title'], 'terminal' => $terminal ?: null,
                'success' => $terminal ?: null, 'data' => (object) $data,
                'layout' => ['type' => 'SingleColumnLayout', 'children' => [['type' => 'Form', 'name' => 'form_'.$index, 'children' => $children]]]], fn ($v) => $v !== null);
        }

        return ['version' => '7.1', 'screens' => $result];
    }

    public function upload(ApiConnection $connection, WhatsappFlow $flow): void
    {
        $json = $this->compile($flow->definition);
        $response = Http::withToken($connection->access_token)->timeout(30)
            ->attach('file', json_encode($json, JSON_THROW_ON_ERROR), 'flow.json', ['Content-Type' => 'application/json'])
            ->post($this->url($flow->meta_flow_id.'/assets'), ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON'])->throw();
        if ($response->json('validation_errors')) {
            throw ValidationException::withMessages(['screens' => json_encode($response->json('validation_errors'))]);
        }
    }

    public function url(string $path): string
    {
        return 'https://graph.facebook.com/'.config('services.meta.graph_version', 'v25.0').'/'.$path;
    }
}
