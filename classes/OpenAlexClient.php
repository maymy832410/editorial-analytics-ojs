<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/OpenAlexClient.php
 *
 * @brief OpenAlex API client for author enrichment.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use APP\plugins\generic\editorialAnalytics\EditorialAnalyticsPlugin;
use GuzzleHttp\Client;

class OpenAlexClient
{
    private const BASE_URL = 'https://api.openalex.org';
    private Client $http;
    private ?string $email;

    public function __construct(?string $email = null)
    {
        $this->email = $email;
        $this->http = new Client([
            'base_uri' => self::BASE_URL,
            'timeout'  => 15,
            'headers'  => ['Accept' => 'application/json'],
        ]);
    }

    /**
     * Search author by ORCID.
     */
    public function findByOrcid(string $orcid): ?array
    {
        try {
            $response = $this->http->get('/authors', [
                'query' => $this->buildQuery(['filter' => 'orcid:' . $orcid]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            return $data['results'][0] ?? null;
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex ORCID lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Search author by name, optional affiliation, and optional ORCID.
     * Strategy: ORCID-first (most accurate), then combined name+affiliation search, then name-only fallback.
     */
    public function searchAuthor(string $name, ?string $affiliation = null, ?string $orcid = null): array
    {
        try {
            // Priority 1: ORCID-based lookup (most precise)
            if ($orcid) {
                $cleanOrcid = preg_replace('#^https?://orcid\.org/#', '', trim($orcid));
                if (preg_match('/^\d{4}-\d{4}-\d{4}-[\dX]{3,4}$/', $cleanOrcid)) {
                    $response = $this->http->get('/authors', [
                        'query' => $this->buildQuery([
                            'filter' => 'orcid:' . $cleanOrcid,
                            'per_page' => 5,
                        ]),
                    ]);
                    $data = json_decode($response->getBody()->getContents(), true);
                    $results = $data['results'] ?? [];
                    if (!empty($results)) {
                        return $results;
                    }
                }
            }

            // Priority 2: Combined name + affiliation in search string
            $searchTerm = trim($name);
            if ($affiliation) {
                $searchTerm .= ' ' . trim($affiliation);
            }
            $response = $this->http->get('/authors', [
                'query' => $this->buildQuery([
                    'search' => $searchTerm,
                    'per_page' => 10,
                ]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            $results = $data['results'] ?? [];

            // Priority 3: Name-only fallback if combined returned nothing
            if (empty($results) && $affiliation) {
                $response = $this->http->get('/authors', [
                    'query' => $this->buildQuery([
                        'search' => trim($name),
                        'per_page' => 10,
                    ]),
                ]);
                $data = json_decode($response->getBody()->getContents(), true);
                $results = $data['results'] ?? [];
            }

            return $results;
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex author search failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get author works/keywords.
     */
    public function getAuthorWorks(string $openalexId, int $limit = 50): array
    {
        try {
            $response = $this->http->get('/works', [
                'query' => $this->buildQuery([
                    'filter' => 'authorships.author.id:' . $openalexId,
                    'per_page' => $limit,
                    'sort' => 'cited_by_count:desc',
                ]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            return $data['results'] ?? [];
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex works fetch failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get full author record by OpenAlex ID.
     */
    public function getAuthor(string $openalexId): ?array
    {
        try {
            $response = $this->http->get('/authors/' . $openalexId, [
                'query' => $this->buildQuery([]),
            ]);
            return json_decode($response->getBody()->getContents(), true);
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex author fetch failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Search works by title — used for article cross-matching.
     */
    public function searchWorksByTitle(string $title, int $limit = 5): array
    {
        try {
            $response = $this->http->get('/works', [
                'query' => $this->buildQuery([
                    'search' => $title,
                    'per_page' => $limit,
                ]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            return $data['results'] ?? [];
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex works search failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get titles of an author's works (lightweight — just titles + co-author names).
     */
    public function getAuthorWorkTitles(string $openalexId, int $limit = 25): array
    {
        try {
            $response = $this->http->get('/works', [
                'query' => $this->buildQuery([
                    'filter'   => 'authorships.author.id:' . $openalexId,
                    'select'   => 'title,authorships',
                    'per_page' => $limit,
                    'sort'     => 'cited_by_count:desc',
                ]),
            ]);
            $data = json_decode($response->getBody()->getContents(), true);
            return $data['results'] ?? [];
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('OpenAlex author work-titles failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Extract keywords from OpenAlex concepts/topics.
     */
    public function extractKeywords(array $author): array
    {
        $keywords = [];

        foreach ($author['topics'] ?? [] as $topic) {
            $keywords[] = $topic['display_name'] ?? '';
        }

        foreach ($author['x_concepts'] ?? [] as $concept) {
            if (($concept['score'] ?? 0) > 30) {
                $keywords[] = $concept['display_name'] ?? '';
            }
        }

        return array_unique(array_filter($keywords));
    }

    private function buildQuery(array $params): array
    {
        if ($this->email) {
            $params['mailto'] = $this->email;
        }
        return $params;
    }
}
