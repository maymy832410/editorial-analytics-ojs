<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/EnrichedAuthorDAO.php
 *
 * @brief DAO for enriched author profiles.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use Illuminate\Support\Facades\DB;
use PKP\db\DAO;

class EnrichedAuthorDAO extends DAO
{
    /**
     * Insert or update an enriched author.
     */
    public function upsert(int $contextId, array $data): void
    {
        $existing = null;

        if (!empty($data['ojs_author_id'])) {
            $existing = DB::table('ea_enriched_authors')
                ->where('context_id', $contextId)
                ->where('ojs_author_id', $data['ojs_author_id'])
                ->where('ojs_submission_id', $data['ojs_submission_id'])
                ->first();
        }

        $row = [
            'context_id'            => $contextId,
            'ojs_submission_id'     => $data['ojs_submission_id'],
            'ojs_author_id'         => $data['ojs_author_id'] ?? null,
            'given_name'            => $data['given_name'] ?? null,
            'family_name'           => $data['family_name'] ?? null,
            'full_name'             => $data['full_name'] ?? null,
            'email'                 => $data['email'] ?? null,
            'orcid'                 => $data['orcid'] ?? null,
            'raw_affiliation'       => $data['raw_affiliation'] ?? null,
            'parsed_institution'    => $data['parsed_institution'] ?? null,
            'parsed_country_code'   => $data['parsed_country_code'] ?? null,
            'parsed_country_name'   => $data['parsed_country_name'] ?? null,
            'institution_source'    => $data['institution_source'] ?? 'unknown',
            'ror_id'                => $data['ror_id'] ?? null,
            'openalex_author_id'    => $data['openalex_author_id'] ?? null,
            'openalex_match_status' => $data['openalex_match_status'] ?? 'not_searched',
            'confidence_score'      => $data['confidence_score'] ?? null,
            'h_index'               => $data['h_index'] ?? null,
            'works_count'           => $data['works_count'] ?? null,
            'cited_by_count'        => $data['cited_by_count'] ?? null,
            'openalex_concepts_json' => is_array($data['openalex_concepts_json'] ?? null) ? json_encode($data['openalex_concepts_json']) : ($data['openalex_concepts_json'] ?? null),
            'openalex_keywords_json' => is_array($data['openalex_keywords_json'] ?? null) ? json_encode($data['openalex_keywords_json']) : ($data['openalex_keywords_json'] ?? null),
            'enriched_at'           => $data['enriched_at'] ?? date('Y-m-d H:i:s'),
            'created_at'            => $data['created_at'] ?? date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            unset($row['created_at']);
            DB::table('ea_enriched_authors')->where('id', $existing->id)->update($row);
        } else {
            DB::table('ea_enriched_authors')->insert($row);
        }
    }

    /**
     * Get authors for a submission.
     */
    public function getBySubmission(int $contextId, int $ojsSubmissionId): array
    {
        return DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('ojs_submission_id', $ojsSubmissionId)
            ->get()
            ->toArray();
    }

    /**
     * Get all authors for a context.
     */
    public function getByContext(int $contextId): array
    {
        return DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->get()
            ->toArray();
    }

    /**
     * Get pending disambiguation authors.
     */
    public function getPending(int $contextId): array
    {
        return DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('openalex_match_status', 'pending')
            ->get()
            ->toArray();
    }

    /**
     * Get pending authors for a specific submission.
     */
    public function getPendingBySubmission(int $contextId, int $ojsSubmissionId): array
    {
        return DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('ojs_submission_id', $ojsSubmissionId)
            ->where('openalex_match_status', 'pending')
            ->get()
            ->toArray();
    }

    /**
     * Confirm a match.
     */
    public function confirmMatch(int $contextId, int $ojsAuthorId, string $openalexId): void
    {
        DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->update([
                'openalex_author_id'    => $openalexId,
                'openalex_match_status' => 'confirmed',
                'enriched_at'           => date('Y-m-d H:i:s'),
            ]);

        // Also update the mapping table
        DB::table('ea_author_openalex_map')
            ->where('context_id', $contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->update([
                'openalex_id'  => $openalexId,
                'match_status' => 'confirmed',
                'matched_at'   => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Update enrichment data after confirming a match.
     * Fetches full profile data from OpenAlex and stores all fields.
     */
    public function updateEnrichmentData(int $contextId, int $ojsAuthorId, array $data): void
    {
        $update = [];
        $fields = [
            'h_index', 'works_count', 'cited_by_count',
            'parsed_institution', 'parsed_country_code', 'parsed_country_name',
            'institution_source', 'ror_id',
            'openalex_keywords_json', 'openalex_concepts_json',
            'confidence_score',
        ];
        foreach ($fields as $f) {
            if (array_key_exists($f, $data)) {
                $update[$f] = $data[$f];
            }
        }
        if (!empty($update)) {
            $update['enriched_at'] = date('Y-m-d H:i:s');
            DB::table('ea_enriched_authors')
                ->where('context_id', $contextId)
                ->where('ojs_author_id', $ojsAuthorId)
                ->update($update);
        }
    }

    /**
     * Reject all candidates.
     */
    public function rejectMatch(int $contextId, int $ojsAuthorId): void
    {
        DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->update([
                'openalex_match_status' => 'not_found',
                'enriched_at'           => date('Y-m-d H:i:s'),
            ]);

        DB::table('ea_author_openalex_map')
            ->where('context_id', $contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->update([
                'match_status' => 'not_found',
                'matched_at'   => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Aggregate: distinct countries.
     */
    public function getDistinctCountries(int $contextId): array
    {
        return DB::table('ea_enriched_authors')
            ->select('parsed_country_code', 'parsed_country_name', DB::raw('COUNT(*) as author_count'))
            ->where('context_id', $contextId)
            ->whereNotNull('parsed_country_code')
            ->groupBy('parsed_country_code', 'parsed_country_name')
            ->orderByDesc('author_count')
            ->get()
            ->toArray();
    }

    /**
     * Aggregate: distinct institutions.
     * Groups by ror_id when available (canonical), falls back to parsed_institution.
     */
    public function getDistinctInstitutions(int $contextId): array
    {
        // Tier 1: authors WITH ror_id — group by canonical ROR identifier
        $withRor = DB::table('ea_enriched_authors')
            ->select(
                'ror_id',
                DB::raw('MIN(parsed_institution) as parsed_institution'),
                DB::raw('COUNT(*) as author_count')
            )
            ->where('context_id', $contextId)
            ->whereNotNull('ror_id')
            ->where('ror_id', '!=', '')
            ->groupBy('ror_id')
            ->get();

        // Tier 2: authors WITHOUT ror_id — group by raw string
        $withoutRor = DB::table('ea_enriched_authors')
            ->select(
                DB::raw('NULL as ror_id'),
                'parsed_institution',
                DB::raw('COUNT(*) as author_count')
            )
            ->where('context_id', $contextId)
            ->whereNotNull('parsed_institution')
            ->where('parsed_institution', '!=', '')
            ->where(function ($q) {
                $q->whereNull('ror_id')->orWhere('ror_id', '=', '');
            })
            ->groupBy('parsed_institution')
            ->get();

        // Merge and sort by author_count descending
        return $withRor->concat($withoutRor)
            ->sortByDesc('author_count')
            ->values()
            ->toArray();
    }

    /**
     * Aggregate: h-index distribution.
     */
    public function getHIndexDistribution(int $contextId): array
    {
        $authors = DB::table('ea_enriched_authors')
            ->select('h_index')
            ->where('context_id', $contextId)
            ->whereNotNull('h_index')
            ->get()
            ->toArray();

        $buckets = ['0-5' => 0, '6-10' => 0, '11-20' => 0, '21-40' => 0, '41+' => 0];
        $total = 0;
        $sum = 0;

        foreach ($authors as $a) {
            $h = (int) $a->h_index;
            $sum += $h;
            $total++;
            if ($h <= 5) $buckets['0-5']++;
            elseif ($h <= 10) $buckets['6-10']++;
            elseif ($h <= 20) $buckets['11-20']++;
            elseif ($h <= 40) $buckets['21-40']++;
            else $buckets['41+']++;
        }

        return [
            'buckets'     => $buckets,
            'avg_h_index' => $total > 0 ? round($sum / $total, 1) : 0,
        ];
    }

    /**
     * Get how many distinct submissions each author appears in across the journal.
     * Returns an array keyed by "full_name||email" with the count.
     */
    public function getAuthorFrequency(int $contextId): array
    {
        $rows = DB::table('ea_enriched_authors')
            ->select('full_name', 'email', DB::raw('COUNT(DISTINCT ojs_submission_id) as submission_count'))
            ->where('context_id', $contextId)
            ->groupBy('full_name', 'email')
            ->having(DB::raw('COUNT(DISTINCT ojs_submission_id)'), '>', 1)
            ->orderByDesc('submission_count')
            ->get()
            ->toArray();

        $freq = [];
        foreach ($rows as $r) {
            $key = mb_strtolower(trim($r->full_name)) . '||' . mb_strtolower(trim($r->email ?? ''));
            $freq[$key] = (int) $r->submission_count;
        }
        return $freq;
    }

    /**
     * Get author frequency for a single author by name/email.
     */
    public function getAuthorSubmissionCount(int $contextId, string $fullName, ?string $email = null): int
    {
        $query = DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->where('full_name', $fullName);

        return (int) $query->distinct('ojs_submission_id')->count('ojs_submission_id');
    }

    /**
     * Summary counts.
     */
    public function getSummary(int $contextId): array
    {
        $totalAuthors = DB::table('ea_enriched_authors')->where('context_id', $contextId)->count();
        $totalCountries = DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->whereNotNull('parsed_country_code')
            ->distinct('parsed_country_code')
            ->count('parsed_country_code');
        $totalInstitutions = DB::table('ea_enriched_authors')
            ->where('context_id', $contextId)
            ->whereNotNull('parsed_institution')
            ->where('parsed_institution', '!=', '')
            ->distinct('parsed_institution')
            ->count('parsed_institution');

        return [
            'total_authors'      => $totalAuthors,
            'total_countries'    => $totalCountries,
            'total_institutions' => $totalInstitutions,
        ];
    }
}
