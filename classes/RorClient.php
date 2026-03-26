<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/RorClient.php
 *
 * @brief ROR API v2 client for institution resolution.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use APP\plugins\generic\editorialAnalytics\EditorialAnalyticsPlugin;
use GuzzleHttp\Client;

class RorClient
{
    private const BASE_URL = 'https://api.ror.org/v2/organizations';
    private const MIN_SCORE = 0.5;
    private Client $http;

    public function __construct()
    {
        $this->http = new Client(['timeout' => 10]);
    }

    /**
     * Resolve a raw affiliation string to a structured institution.
     *
     * @return array{name: string, ror_id: string, country_code: string, country_name: string, score: float}|null
     */
    public function resolve(string $rawAffiliation): ?array
    {
        if (empty(trim($rawAffiliation))) {
            return null;
        }

        try {
            $response = $this->http->get(self::BASE_URL, [
                'query' => ['affiliation' => $rawAffiliation],
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            $items = $data['items'] ?? [];

            if (empty($items)) {
                return null;
            }

            $best = $items[0];
            $score = ($best['score'] ?? 0) / 100;

            if ($score < self::MIN_SCORE) {
                return null;
            }

            $org = $best['organization'] ?? [];
            $countryCode = $org['locations'][0]['geonames_details']['country_code'] ?? null;
            $countryName = $org['locations'][0]['geonames_details']['country_name'] ?? null;

            // Get English name
            $name = $org['names'][0]['value'] ?? $rawAffiliation;
            foreach ($org['names'] ?? [] as $n) {
                if (in_array('ror_display', $n['types'] ?? [])) {
                    $name = $n['value'];
                    break;
                }
            }

            return [
                'name'         => $name,
                'ror_id'       => $org['id'] ?? null,
                'country_code' => $countryCode,
                'country_name' => $countryName,
                'score'        => $score,
            ];
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('ROR lookup failed: ' . $e->getMessage());
            return null;
        }
    }
}
