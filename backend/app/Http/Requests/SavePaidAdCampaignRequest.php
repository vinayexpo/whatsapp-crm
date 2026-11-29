<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePaidAdCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id && $this->user()->can('ads.manage');
    }

    public function rules(): array
    {
        $rules = [
            'accountId' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:150'],
            'destination' => ['required', Rule::in(['website', 'whatsapp', 'leadform', 'app', 'catalog'])],
            'goal' => ['sometimes', Rule::in(['traffic', 'engagement', 'sales', 'leads', 'awareness', 'app_promotion'])],
            'appId' => ['nullable', 'regex:/^\d+$/'],
            'storeUrl' => ['nullable', 'url:https', 'max:2000'],
            'appPlatform' => ['sometimes', Rule::in(['ANDROID', 'IOS'])],
            'catalogId' => ['nullable', 'regex:/^\d+$/'],
            'productSetId' => ['nullable', 'regex:/^\d+$/'],
            'dailyBudget' => ['required', 'integer', 'min:100', 'max:100000000'],
            'countries' => ['required', 'array', 'min:1', 'max:10'], 'countries.*' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', 'distinct'],
            'ageMin' => ['required', 'integer', 'min:18', 'max:65'], 'ageMax' => ['required', 'integer', 'gte:ageMin', 'max:65'],
            'placements' => ['required', 'array', 'min:1', 'max:3'], 'placements.*' => ['required', Rule::in(['facebook', 'instagram', 'whatsapp']), 'distinct'],
            'positions' => ['sometimes', 'array', 'min:1', 'max:7'], 'positions.*' => [Rule::in(['facebook_feed', 'facebook_story', 'facebook_reels', 'instagram_feed', 'instagram_story', 'instagram_reels', 'whatsapp_status']), 'distinct'],
            'format' => ['sometimes', Rule::in(['image', 'video', 'carousel'])],
            'videoId' => ['nullable', 'regex:/^\d+$/'],
            'cards' => ['sometimes', 'array', 'min:2', 'max:10'],
            'cards.*' => ['array:headline,imageUrl'],
            'cards.*.headline' => ['required', 'string', 'max:100'],
            'cards.*.imageUrl' => ['required', 'url:https', 'max:2000'],
            'pixelId' => ['nullable', 'regex:/^\d+$/'],
            'conversionEvent' => ['sometimes', Rule::in(['PURCHASE', 'LEAD', 'COMPLETE_REGISTRATION', 'ADD_TO_CART'])],
            'leadFormId' => ['nullable', 'regex:/^\d+$/'],
            'customAudienceIds' => ['sometimes', 'array', 'max:20'], 'customAudienceIds.*' => ['regex:/^\d+$/', 'distinct'],
            'excludedAudienceIds' => ['sometimes', 'array', 'max:20'], 'excludedAudienceIds.*' => ['regex:/^\d+$/', 'distinct'],
            'statusPolicyConfirmed' => ['sometimes', 'boolean'],
            'startAt' => ['nullable', 'date', 'after:now'], 'endAt' => ['required', 'date', 'after:now'],
            'headline' => ['required', 'string', 'max:100'], 'message' => ['required', 'string', 'max:2000'],
            'imageUrl' => ['nullable', 'required_unless:destination,catalog', 'url:https', 'max:2000'], 'websiteUrl' => ['nullable', 'required_if:destination,website,leadform,catalog', 'url:https', 'max:2000'],
            'cta' => ['required', Rule::in(['LEARN_MORE', 'SHOP_NOW', 'SIGN_UP', 'BOOK_NOW', 'CONTACT_US'])],
            'specialCategories' => ['present', 'array', 'max:3'], 'specialCategories.*' => [Rule::in(['HOUSING', 'EMPLOYMENT', 'CREDIT']), 'distinct'],
        ];
        $keys = ['name', 'dailyBudget', 'countries', 'ageMin', 'ageMax', 'placements', 'positions', 'customAudienceIds', 'excludedAudienceIds', 'headline', 'message', 'imageUrl', 'format', 'videoId', 'cards', 'statusPolicyConfirmed'];
        $rules['additionalAdSets'] = ['sometimes', 'array', 'max:9'];
        $rules['additionalAdSets.*'] = ['array:'.implode(',', $keys)];
        foreach ($rules as $key => $rule) {
            if (in_array(explode('.', $key)[0], $keys)) {
                $rules['additionalAdSets.*.'.$key] = $key === 'ageMax' ? ['required', 'integer', 'gte:additionalAdSets.*.ageMin', 'max:65'] : $rule;
            }
        }

        return $rules;
    }
}
