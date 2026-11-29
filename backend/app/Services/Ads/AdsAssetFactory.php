<?php

namespace App\Services\Ads;

use App\Models\PaidAdAccount;
use Illuminate\Validation\ValidationException;

class AdsAssetFactory
{
    public function __construct(private MetaAdsClient $client, private AdsConfiguration $config) {}

    public function payload(PaidAdAccount $a, array $v): array
    {
        $path = 'act_'.$a->meta_account_id;
        $p = ['name' => $v['name']];
        switch ($v['kind']) {
            case 'image':
                $bytes = base64_decode($v['bytes'], true);
                $info = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (! $info || ! in_array($info['mime'], ['image/jpeg', 'image/png']) || strlen($bytes) > 4194304 || $info[0] > 10000 || $info[1] > 10000) {
                    $this->invalid('Choose a JPEG or PNG image up to 4 MB and 10,000 pixels per side.');
                }

                return [$a, $path.'/adimages', $p + ['bytes' => $v['bytes']]];
            case 'video':
                return [$a, $path.'/advideos', ['title' => $v['name'], 'file_url' => $v['url']]];
            case 'pixel':
                return [$a, $path.'/adspixels', $p];
            case 'form':
                // Page operations require a Page token, never expose or persist it.
                $page = $this->client->request($a, 'GET', $a->page_id, ['fields' => 'id,access_token']);
                if (($page['id'] ?? '') !== $a->page_id || empty($page['access_token'])) {
                    $this->invalid('Meta did not return Page advertiser access. Check Page permissions and the connected user token.');
                }
                $pageAccount = clone $a;
                $pageAccount->access_token = $page['access_token'];

                return [$pageAccount, $a->page_id.'/leadgen_forms', $p + ['locale' => $v['locale'], 'questions' => array_map(fn ($q) => ['type' => $q], $v['questions']), 'privacy_policy' => ['url' => $v['privacyUrl'], 'link_text' => 'Privacy policy'], 'follow_up_action_url' => $v['privacyUrl'], 'is_optimized_for_quality' => false]];
            case 'website_audience':
                $this->owned($a, 'pixels', $v['pixelId']);

                return [$a, $path.'/customaudiences', $p + ['subtype' => 'WEBSITE', 'retention_days' => $v['retentionDays'], 'rule' => ['inclusions' => ['operator' => 'or', 'rules' => [['event_sources' => [['id' => $v['pixelId'], 'type' => 'pixel']], 'retention_seconds' => $v['retentionDays'] * 86400, 'filter' => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => 'PageView']]]]]]]]];
            case 'lookalike':
                $this->owned($a, 'audiences', $v['audienceId']);

                return [$a, $path.'/customaudiences', $p + ['subtype' => 'LOOKALIKE', 'origin_audience_id' => $v['audienceId'], 'lookalike_spec' => ['type' => 'similarity', 'country' => $v['country'], 'ratio' => (float) $v['ratio']]]];
            case 'product_set':
                $this->owned($a, 'catalogs', $v['catalogId']);

                return [$a, $v['catalogId'].'/product_sets', $p + ['filter' => ['retailer_id' => ['is_any' => $v['retailerIds']]]]];
        }
        $this->invalid('Unsupported asset type.');
    }

    private function owned(PaidAdAccount $a, string $kind, string $id): void
    {
        if (! collect($this->config->assets($a, $kind))->contains(fn ($row) => (string) $row['id'] === $id)) {
            $this->invalid('This source asset is not accessible to the selected ad account.');
        }
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['asset' => $message]);
    }
}
