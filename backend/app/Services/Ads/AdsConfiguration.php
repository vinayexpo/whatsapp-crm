<?php

namespace App\Services\Ads;

use App\Models\PaidAdAccount;
use Illuminate\Validation\ValidationException;

class AdsConfiguration
{
    private array $assetCache = [];

    private array $productSetCache = [];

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

    public static function identityFingerprint(PaidAdAccount $a): string
    {
        return hash('sha256', json_encode([$a->meta_account_id, $a->page_id, $a->instagram_id, $a->whatsapp_number]));
    }

    public static function campaignPayload(string $name, array $s): array
    {
        $p = ['name' => $name, 'objective' => self::objective($s), 'status' => 'PAUSED', 'special_ad_categories' => $s['specialCategories'], 'is_adset_budget_sharing_enabled' => false];
        if ($s['destination'] === 'catalog') {
            $p['promoted_object'] = ['product_catalog_id' => $s['catalogId']];
        }
        if ($s['destination'] === 'app' && $s['appPlatform'] === 'IOS') {
            $p['is_skadnetwork_attribution'] = true;
            $p['promoted_object'] = ['application_id' => $s['appId'], 'object_store_url' => $s['storeUrl']];
        }

        return $p;
    }

    public function validate(PaidAdAccount $a, array $s, bool $assets = false): void
    {
        foreach ($s['additionalAdSets'] ?? [] as $child) {
            $merged = array_replace($s, $child);
            unset($merged['additionalAdSets']);
            $this->validate($a, $merged, $assets);
        }
        if (! empty($s['specialCategories']) && ($s['ageMin'] !== 18 || $s['ageMax'] !== 65)) {
            $this->invalid('Special-category ad sets require broad adult ages (18–65+).');
        }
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
        if ($s['destination'] === 'app') {
            if ($goal !== 'app_promotion' || empty($s['appId']) || empty($s['storeUrl']) || empty($s['appPlatform'])) {
                $this->invalid('App promotion requires an application, store URL and mobile platform.');
            }
            $host = strtolower(parse_url($s['storeUrl'], PHP_URL_HOST) ?? '');
            if (($s['appPlatform'] === 'ANDROID' && $host !== 'play.google.com') || ($s['appPlatform'] === 'IOS' && $host !== 'apps.apple.com')) {
                $this->invalid('Use the selected platform’s official Google Play or Apple App Store URL.');
            }
        } elseif ($goal === 'app_promotion') {
            $this->invalid('Choose the app destination for app promotion.');
        }
        if ($s['destination'] === 'catalog' && ($goal !== 'sales' || empty($s['catalogId']) || empty($s['productSetId']) || empty($s['pixelId']) || empty($s['websiteUrl']))) {
            $this->invalid('Catalog sales requires an accessible catalog, product set, Pixel and website URL.');
        }
        if ($s['destination'] === 'catalog' && ($s['format'] ?? 'image') !== 'image') {
            $this->invalid('Catalog ads use the selected product set’s dynamic creative. Choose the catalog format instead of a static video or carousel.');
        }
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
        if ($s['destination'] === 'app' && ! collect($this->assets($a, 'apps'))->contains(fn ($row) => (string) $row['id'] === $s['appId'])) {
            $this->invalid('This app is not advertisable by the selected account.');
        }
        if ($s['destination'] === 'catalog') {
            if (! collect($this->assets($a, 'catalogs'))->contains(fn ($row) => (string) $row['id'] === $s['catalogId'])) {
                $this->invalid('This catalog is not accessible to the selected account.');
            }
            $sets = $this->productSetCache[$a->id.':'.$s['catalogId']] ??= $this->client->pages($a, $s['catalogId'].'/product_sets', ['fields' => 'id,name']);
            if (! collect($sets)->contains(fn ($row) => (string) $row['id'] === $s['productSetId'])) {
                $this->invalid('This product set does not belong to the selected catalog.');
            }
        }
        foreach (['pixelId' => 'pixels', 'videoId' => 'videos', 'leadFormId' => 'forms'] as $field => $kind) {
            $needed = match ($field) {
                'pixelId' => in_array($s['destination'], ['website', 'catalog']) && in_array($goal, ['sales', 'leads']), 'videoId' => ($s['format'] ?? 'image') === 'video', default => $s['destination'] === 'leadform'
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
        $cacheKey = $a->id.':'.$kind;
        if (array_key_exists($cacheKey, $this->assetCache)) {
            return $this->assetCache[$cacheKey];
        }
        if ($kind === 'catalogs') {
            $account = $this->client->request($a, 'GET', 'act_'.$a->meta_account_id, ['fields' => 'business']);
            $business = data_get($account, 'business.id');
            if (! preg_match('/^\d+$/', (string) $business)) {
                $this->invalid('Connect an ad account owned by a Meta business to use catalogs.');
            }

            return $this->assetCache[$cacheKey] = collect(array_merge($this->client->pages($a, $business.'/owned_product_catalogs', ['fields' => 'id,name']), $this->client->pages($a, $business.'/client_product_catalogs', ['fields' => 'id,name'])))->unique('id')->values()->all();
        }
        [$path, $fields] = match ($kind) {
            'videos' => ['act_'.$a->meta_account_id.'/advideos', 'id,title,status,length'],
            'pixels' => ['act_'.$a->meta_account_id.'/adspixels', 'id,name'],
            'audiences' => ['act_'.$a->meta_account_id.'/customaudiences', 'id,name,subtype'],
            'forms' => [$a->page_id.'/leadgen_forms', 'id,name,status,is_optimized_for_quality'],
            'apps' => ['act_'.$a->meta_account_id.'/advertisable_applications', 'id,name'],
            'images' => ['act_'.$a->meta_account_id.'/adimages', 'hash,name,url'],
        };

        $rows = $this->client->pages($a, $path, ['fields' => $fields]);

        return $this->assetCache[$cacheKey] = $kind === 'images' ? array_map(fn ($row) => $row + ['id' => $row['hash']], $rows) : $rows;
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
        if ($s['destination'] === 'app') {
            $t['device_platforms'] = ['mobile'];
            $t['user_os'] = [$s['appPlatform']];
        }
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
        if ($s['destination'] === 'app') {
            return ['optimization_goal' => 'APP_INSTALLS', 'destination_type' => 'APP', 'promoted_object' => ['application_id' => $s['appId'], 'object_store_url' => $s['storeUrl']]];
        }
        if ($s['destination'] === 'catalog') {
            return ['optimization_goal' => 'OFFSITE_CONVERSIONS', 'destination_type' => 'WEBSITE', 'promoted_object' => ['product_set_id' => $s['productSetId'], 'pixel_id' => $s['pixelId'], 'custom_event_type' => 'PURCHASE']];
        }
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
        $link = $s['destination'] === 'app' ? $s['storeUrl'] : ($s['destination'] === 'whatsapp' ? 'https://wa.me/'.$a->whatsapp_number : $s['websiteUrl']);
        $cta = $s['destination'] === 'whatsapp' ? ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP', 'link' => $link]] : ['type' => $s['cta'], 'value' => ['link' => $link]];
        if ($s['destination'] === 'leadform') {
            $cta = ['type' => 'SIGN_UP', 'value' => ['lead_gen_form_id' => $s['leadFormId']]];
        }
        if ($s['destination'] === 'app') {
            $cta = ['type' => 'INSTALL_MOBILE_APP', 'value' => ['link' => $link, 'application' => $s['appId']]];
        }
        $story = ['page_id' => $a->page_id];
        if (($s['format'] ?? 'image') === 'video') {
            $story['video_data'] = ['video_id' => $s['videoId'], 'image_url' => $s['imageUrl'], 'title' => $s['headline'], 'message' => $s['message'], 'call_to_action' => $cta];
        } else {
            $story['link_data'] = ['message' => $s['message'], 'name' => $s['headline'], 'link' => $link, 'picture' => $s['imageUrl'] ?? '', 'call_to_action' => $cta];
            if (($s['format'] ?? 'image') === 'carousel') {
                unset($story['link_data']['picture']);
                $story['link_data']['child_attachments'] = array_map(fn ($card) => ['name' => $card['headline'], 'picture' => $card['imageUrl'], 'link' => $link, 'call_to_action' => $cta], $s['cards']);
                $story['link_data']['multi_share_optimized'] = false;
            }
        }
        if ($a->instagram_id) {
            $story['instagram_user_id'] = $a->instagram_id;
        }
        if ($s['destination'] === 'catalog') {
            unset($story['link_data'], $story['video_data']);
            $story['template_data'] = ['message' => $s['message'], 'name' => '{{product.name}}', 'link' => $link, 'call_to_action' => ['type' => 'SHOP_NOW', 'value' => ['link' => $link]]];
        }
        $payload = ['name' => $s['name'].' · Creative', 'object_story_spec' => $story];
        if ($s['destination'] === 'catalog') {
            $payload['product_set_id'] = $s['productSetId'];
        }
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
