<?php

namespace App\Services\Ads;

use App\Models\PaidAdAccount;
use Illuminate\Validation\ValidationException;

class AdsConfiguration
{
    public const POSITIONS = [
        'facebook_feed' => ['facebook', 'feed'], 'facebook_story' => ['facebook', 'story'],
        'facebook_reels' => ['facebook', 'facebook_reels'], 'instagram_feed' => ['instagram', 'stream'],
        'instagram_story' => ['instagram', 'story'], 'instagram_reels' => ['instagram', 'reels'],
        'whatsapp_status' => ['whatsapp', 'status'],
    ];

    public function __construct(private MetaAdsClient $client) {}

    public static function positions(array $s): array
    {
        return $s['positions'] ?? array_map(fn ($p) => $p === 'whatsapp' ? 'whatsapp_status' : $p.'_feed', $s['placements']);
    }

    public static function goal(array $s): string
    {
        return $s['goal'] ?? ($s['destination'] === 'whatsapp' ? 'engagement' : ($s['destination'] === 'leadform' ? 'leads' : 'traffic'));
    }

    public static function objective(array $s): string
    {
        return 'OUTCOME_'.strtoupper(self::goal($s));
    }

    public function validate(PaidAdAccount $a, array $s, bool $assets = false): void
    {
        $positions = self::positions($s);
        $platforms = array_values(array_unique(array_map(fn ($p) => self::POSITIONS[$p][0], $positions)));
        $provided = $s['placements'];
        sort($provided);
        $expected = $platforms;
        sort($expected);
        if ($provided !== $expected) {
            $this->invalid('Selected platforms and placements do not match. Review placement selection.');
        }
        if (in_array('instagram', $platforms) && ! $a->instagram_id) {
            $this->invalid('Connect the linked Instagram account first.');
        }
        if ($s['destination'] === 'whatsapp' && ! $a->whatsapp_number) {
            $this->invalid('Connect the Page-linked WhatsApp number first.');
        }
        $goal = self::goal($s);
        if (($s['destination'] === 'whatsapp' && $goal !== 'engagement') || ($s['destination'] === 'leadform' && $goal !== 'leads') || ($s['destination'] === 'website' && $goal === 'engagement')) {
            $this->invalid('This goal is not supported for the selected destination.');
        }
        if ($s['destination'] === 'website' && in_array($goal, ['sales', 'leads']) && empty($s['pixelId'])) {
            $this->invalid('Select an accessible Meta Pixel for website conversion campaigns.');
        }
        if ($s['destination'] === 'leadform' && empty($s['leadFormId'])) {
            $this->invalid('Select a published Page lead form.');
        }
        if (($s['format'] ?? 'image') === 'video' && empty($s['videoId'])) {
            $this->invalid('Select a video from this Meta ad account.');
        }
        if (($s['format'] ?? 'image') === 'carousel' && count($s['cards'] ?? []) < 2) {
            $this->invalid('Add between 2 and 10 carousel cards.');
        }
        if (in_array('facebook_story', $positions) && ! in_array('facebook_feed', $positions) && ! in_array('instagram_story', $positions)) {
            $this->invalid('Facebook Stories requires Facebook Feed or Instagram Stories alongside it.');
        }
        if (in_array('whatsapp_status', $positions)) {
            if (! in_array('instagram_story', $positions)) {
                $this->invalid('WhatsApp Status requires Instagram Stories. Standalone Status campaigns are not supported by Meta.');
            }
            if ($s['specialCategories']) {
                $this->invalid('WhatsApp Status does not support special ad categories.');
            }
            $blocked = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'IR', 'CU', 'SY', 'RU', 'KP'];
            if (array_intersect($s['countries'], $blocked)) {
                $this->invalid('WhatsApp Status is unavailable in one or more selected countries. Remove Status or change the countries.');
            }
            if (empty($s['statusPolicyConfirmed'])) {
                $this->invalid('Confirm that this Status ad is outside Meta’s excluded sensitive and regulated categories.');
            }
        }
        if (array_intersect($s['customAudienceIds'] ?? [], $s['excludedAudienceIds'] ?? [])) {
            $this->invalid('An audience cannot be both included and excluded.');
        }
        if (! $assets) {
            return;
        }
        foreach (['pixelId' => 'pixels', 'videoId' => 'videos', 'leadFormId' => 'forms'] as $field => $kind) {
            $needed = match ($field) {
                'pixelId' => $s['destination'] === 'website' && in_array($goal, ['sales', 'leads']), 'videoId' => ($s['format'] ?? 'image') === 'video', default => $s['destination'] === 'leadform'
            };
            if ($needed) {
                $row = collect($this->assets($a, $kind))->first(fn ($row) => (string) $row['id'] === (string) $s[$field]);
                if (! $row) {
                    $this->invalid('The selected '.$kind.' asset is unavailable for this account. Refresh the asset library.');
                }
                if ($kind === 'videos' && data_get($row, 'status.video_status') !== 'ready') {
                    $this->invalid('The selected video is not confirmed ready. Wait for Meta processing and reload the video library.');
                }
                if ($kind === 'forms' && ($row['status'] ?? '') !== 'ACTIVE') {
                    $this->invalid('Choose an active published lead form.');
                }
                if ($kind === 'forms' && in_array('whatsapp_status', $positions) && ($row['is_optimized_for_quality'] ?? true) !== false) {
                    $this->invalid('WhatsApp Status requires a More volume lead form. Higher intent or unconfirmed form types cannot be used here.');
                }
            }
        }
        $ids = array_merge($s['customAudienceIds'] ?? [], $s['excludedAudienceIds'] ?? []);
        if ($ids && array_diff($ids, array_column($this->assets($a, 'audiences'), 'id'))) {
            $this->invalid('One or more audiences are not accessible to this ad account.');
        }
    }

    public function assets(PaidAdAccount $a, string $kind): array
    {
        [$path, $fields] = match ($kind) {
            'videos' => ['act_'.$a->meta_account_id.'/advideos', 'id,title,status,length'],
            'pixels' => ['act_'.$a->meta_account_id.'/adspixels', 'id,name'],
            'audiences' => ['act_'.$a->meta_account_id.'/customaudiences', 'id,name,subtype'],
            'forms' => [$a->page_id.'/leadgen_forms', 'id,name,status,is_optimized_for_quality'],
        };

        return $this->client->pages($a, $path, ['fields' => $fields]);
    }

    public static function targeting(array $s): array
    {
        $t = ['geo_locations' => ['countries' => $s['countries']], 'age_min' => $s['ageMin'], 'age_max' => $s['ageMax'], 'publisher_platforms' => [], 'targeting_automation' => ['advantage_audience' => 0]];
        foreach (self::positions($s) as $position) {
            [$platform, $value] = self::POSITIONS[$position];
            $t['publisher_platforms'][] = $platform;
            $t[$platform.'_positions'][] = $value;
        }
        $t['publisher_platforms'] = array_values(array_unique($t['publisher_platforms']));
        if (in_array('facebook_story', self::positions($s))) {
            $t['device_platforms'] = ['mobile'];
        }
        if (in_array('whatsapp_status', self::positions($s))) {
            $t['user_age_unknown'] = false;
        }
        foreach (['customAudienceIds' => 'custom_audiences', 'excludedAudienceIds' => 'excluded_custom_audiences'] as $key => $field) {
            if (! empty($s[$key])) {
                $t[$field] = array_map(fn ($id) => ['id' => $id], $s[$key]);
            }
        }

        return $t;
    }

    public static function delivery(PaidAdAccount $a, array $s): array
    {
        if ($s['destination'] === 'whatsapp') {
            return ['optimization_goal' => 'CONVERSATIONS', 'destination_type' => 'WHATSAPP', 'promoted_object' => ['page_id' => $a->page_id]];
        }
        if ($s['destination'] === 'leadform') {
            return ['optimization_goal' => 'LEAD_GENERATION', 'destination_type' => 'ON_AD', 'promoted_object' => ['page_id' => $a->page_id]];
        }
        if (in_array(self::goal($s), ['sales', 'leads'])) {
            return ['optimization_goal' => 'OFFSITE_CONVERSIONS', 'destination_type' => 'WEBSITE', 'promoted_object' => ['pixel_id' => $s['pixelId'], 'custom_event_type' => $s['conversionEvent'] ?? (self::goal($s) === 'sales' ? 'PURCHASE' : 'LEAD')]];
        }

        return ['optimization_goal' => self::goal($s) === 'awareness' ? 'REACH' : 'LINK_CLICKS', 'destination_type' => 'WEBSITE'];
    }

    public static function creative(PaidAdAccount $a, array $s): array
    {
        $link = $s['destination'] === 'whatsapp' ? 'https://wa.me/'.$a->whatsapp_number : $s['websiteUrl'];
        $cta = $s['destination'] === 'whatsapp' ? ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP', 'link' => $link]] : ['type' => $s['cta'], 'value' => ['link' => $link]];
        if ($s['destination'] === 'leadform') {
            $cta = ['type' => 'SIGN_UP', 'value' => ['lead_gen_form_id' => $s['leadFormId']]];
        }
        $story = ['page_id' => $a->page_id];
        if (($s['format'] ?? 'image') === 'video') {
            $story['video_data'] = ['video_id' => $s['videoId'], 'image_url' => $s['imageUrl'], 'title' => $s['headline'], 'message' => $s['message'], 'call_to_action' => $cta];
        } else {
            $story['link_data'] = ['message' => $s['message'], 'name' => $s['headline'], 'link' => $link, 'picture' => $s['imageUrl'], 'call_to_action' => $cta];
            if (($s['format'] ?? 'image') === 'carousel') {
                unset($story['link_data']['picture']);
                $story['link_data']['child_attachments'] = array_map(fn ($card) => ['name' => $card['headline'], 'picture' => $card['imageUrl'], 'link' => $link, 'call_to_action' => $cta], $s['cards']);
                $story['link_data']['multi_share_optimized'] = false;
            }
        }
        if ($a->instagram_id) {
            $story['instagram_user_id'] = $a->instagram_id;
        }
        $payload = ['name' => $s['name'].' · Creative', 'object_story_spec' => $story];
        if (in_array('whatsapp_status', self::positions($s))) {
            $payload['wamo_whatsapp_identity_spec'] = $a->whatsapp_number ? ['whatsapp_phone_number' => '+'.$a->whatsapp_number] : ['wamo_whatsapp_identity_id' => $a->page_id];
        }

        return $payload;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['configuration' => $message]);
    }
}
