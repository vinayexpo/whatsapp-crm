<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAdAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id && $this->user()->can('ads.manage');
    }

    public function rules(): array
    {
        return [
            'requestKey' => 'required|uuid', 'confirm' => 'required|accepted',
            'kind' => 'required|in:image,video,pixel,form,website_audience,lookalike,product_set',
            'name' => 'required|string|max:150',
            'bytes' => 'required_if:kind,image|string|max:5592408',
            'url' => 'required_if:kind,video|url:https|max:2000',
            'privacyUrl' => 'required_if:kind,form|url:https|max:2000',
            'locale' => 'required_if:kind,form|in:en_US,en_GB,hi_IN',
            'questions' => 'required_if:kind,form|array|min:1|max:3',
            'questions.*' => 'in:FULL_NAME,EMAIL,PHONE|distinct',
            'pixelId' => ['required_if:kind,website_audience', 'regex:/^\d+$/'],
            'retentionDays' => 'required_if:kind,website_audience|integer|min:1|max:180',
            'audienceId' => ['required_if:kind,lookalike', 'regex:/^\d+$/'],
            'country' => ['required_if:kind,lookalike', 'regex:/^[A-Z]{2}$/'],
            'ratio' => 'required_if:kind,lookalike|numeric|min:0.01|max:0.20',
            'catalogId' => ['required_if:kind,product_set', 'regex:/^\d+$/'],
            'retailerIds' => 'required_if:kind,product_set|array|min:1|max:100',
            'retailerIds.*' => 'required|string|max:100|distinct',
        ];
    }
}
