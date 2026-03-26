<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/SyncManager.php
 *
 * @brief Synchronises OJS submissions and enriches authors via OpenAlex + ROR.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use APP\core\Application;
use APP\plugins\generic\editorialAnalytics\EditorialAnalyticsPlugin;
use Illuminate\Support\Facades\DB;
use PKP\db\DAORegistry;

class SyncManager
{
    private int $contextId;
    private OpenAlexClient $openAlex;
    private RorClient $ror;
    private AnalyticsSubmissionDAO $subDao;
    private EnrichedAuthorDAO $authorDao;
    private SyncLogDAO $syncDao;

    public function __construct(int $contextId, ?string $openalexEmail = null)
    {
        $this->contextId = $contextId;
        $this->openAlex  = new OpenAlexClient($openalexEmail);
        $this->ror       = new RorClient();
        $this->subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
        $this->authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
        $this->syncDao   = DAORegistry::getDAO('SyncLogDAO');
    }

    /**
     * Run a sync — reads directly from OJS database.
     */
    public function run(bool $full = false, ?int $userId = null): array
    {
        $syncType = $full ? 'full' : 'delta';
        $logId = $this->syncDao->logStart($this->contextId, $syncType, $userId);
        $startTime = microtime(true);

        try {
            // Get submissions directly from OJS tables
            $submissions = $this->fetchSubmissions($full);
            $fetched = count($submissions);
            $enriched = 0;
            $pending = 0;

            foreach ($submissions as $sub) {
                $this->storeSubmission($sub);
                $authorStats = $this->enrichAuthors($sub);
                $enriched += $authorStats['enriched'];
                $pending  += $authorStats['pending'];
            }

            $this->syncDao->logFinish($logId, $fetched, $enriched, $pending);

            EditorialAnalyticsPlugin::log("Sync completed: {$fetched} submissions, {$enriched} authors enriched, {$pending} pending");

            return [
                'success'  => true,
                'synced'   => $fetched,
                'enriched' => $enriched,
                'pending'  => $pending,
                'duration' => round(microtime(true) - $startTime, 2),
            ];
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('Sync failed: ' . $e->getMessage());
            $this->syncDao->logFinish($logId, 0, 0, 0, $e->getMessage());

            return [
                'success' => false,
                'error'   => $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch submissions directly from OJS database tables.
     */
    private function fetchSubmissions(bool $full): array
    {
        $query = DB::table('submissions AS s')
            ->join('publications AS p', function ($join) {
                $join->on('p.submission_id', '=', 's.submission_id')
                     ->whereColumn('p.publication_id', '=', DB::raw(
                         '(SELECT MAX(p2.publication_id) FROM publications p2 WHERE p2.submission_id = s.submission_id)'
                     ));
            })
            ->where('s.context_id', $this->contextId)
            ->select([
                's.submission_id',
                's.status',
                's.date_submitted',
                's.date_last_activity',
                'p.publication_id',
            ]);

        if (!$full) {
            $lastSync = $this->subDao->getLastSyncDate($this->contextId);
            if ($lastSync) {
                $query->where('s.date_last_activity', '>=', $lastSync);
            }
        }

        $rows = $query->get()->toArray();
        $submissions = [];

        foreach ($rows as $row) {
            $pubId = $row->publication_id;

            // Get title
            $titleRow = DB::table('publication_settings')
                ->where('publication_id', $pubId)
                ->where('setting_name', 'title')
                ->first();
            $title = $titleRow ? $titleRow->setting_value : '';

            // Get abstract
            $abstractRow = DB::table('publication_settings')
                ->where('publication_id', $pubId)
                ->where('setting_name', 'abstract')
                ->first();
            $abstract = $abstractRow ? $abstractRow->setting_value : '';

            // Get keywords from controlled vocabulary tables (where OJS actually stores them)
            $keywords = [];
            $kwEntries = DB::table('controlled_vocabs AS cv')
                ->join('controlled_vocab_entries AS cve',
                       'cve.controlled_vocab_id', '=', 'cv.controlled_vocab_id')
                ->join('controlled_vocab_entry_settings AS cves',
                       'cves.controlled_vocab_entry_id', '=', 'cve.controlled_vocab_entry_id')
                ->where('cv.symbolic', 'submissionKeyword')
                ->where('cv.assoc_type', 0x010000c)
                ->where('cv.assoc_id', $pubId)
                ->select('cves.setting_value')
                ->get();
            foreach ($kwEntries as $entry) {
                $kw = trim($entry->setting_value ?? '');
                if ($kw !== '') {
                    $keywords[] = $kw;
                }
            }

            // Get section name
            $sectionRow = DB::table('publications AS pub')
                ->join('sections AS sec', 'sec.section_id', '=', 'pub.section_id')
                ->join('section_settings AS ss', function ($join) {
                    $join->on('ss.section_id', '=', 'sec.section_id')
                         ->where('ss.setting_name', '=', 'title');
                })
                ->where('pub.publication_id', $pubId)
                ->select('ss.setting_value')
                ->first();
            $sectionName = $sectionRow ? $sectionRow->setting_value : null;

            // Get authors
            $authorRows = DB::table('authors AS a')
                ->join('author_settings AS afs', function ($join) {
                    $join->on('afs.author_id', '=', 'a.author_id')
                         ->where('afs.setting_name', '=', 'familyName');
                })
                ->leftJoin('author_settings AS ags', function ($join) {
                    $join->on('ags.author_id', '=', 'a.author_id')
                         ->where('ags.setting_name', '=', 'givenName');
                })
                ->leftJoin('author_settings AS aaf', function ($join) {
                    $join->on('aaf.author_id', '=', 'a.author_id')
                         ->where('aaf.setting_name', '=', 'affiliation');
                })
                ->where('a.publication_id', $pubId)
                ->select([
                    'a.author_id',
                    'a.email',
                    DB::raw("COALESCE(ags.setting_value, '') AS given_name"),
                    DB::raw("COALESCE(afs.setting_value, '') AS family_name"),
                    DB::raw("COALESCE(aaf.setting_value, '') AS affiliation"),
                ])
                ->get()
                ->toArray();

            // Get ORCID from user_settings if available
            $authors = [];
            foreach ($authorRows as $ar) {
                $orcidRow = DB::table('author_settings')
                    ->where('author_id', $ar->author_id)
                    ->where('setting_name', 'orcid')
                    ->first();

                $authors[] = [
                    'author_id'   => $ar->author_id,
                    'given_name'  => $ar->given_name,
                    'family_name' => $ar->family_name,
                    'full_name'   => trim($ar->given_name . ' ' . $ar->family_name),
                    'email'       => $ar->email,
                    'affiliation' => $ar->affiliation,
                    'orcid'       => $orcidRow ? $orcidRow->setting_value : null,
                ];
            }

            $submissions[] = [
                'ojs_submission_id'  => $row->submission_id,
                'ojs_status'         => $row->status,
                'title'              => $title,
                'abstract'           => $abstract,
                'keywords'           => $keywords,
                'section_name'       => $sectionName,
                'date_submitted'     => $row->date_submitted,
                'date_last_activity' => $row->date_last_activity,
                'authors'            => $authors,
            ];
        }

        return $submissions;
    }

    /**
     * Store a submission in the cache table.
     */
    private function storeSubmission(array $sub): void
    {
        $this->subDao->upsert($this->contextId, [
            'ojs_submission_id'  => $sub['ojs_submission_id'],
            'ojs_status'         => $sub['ojs_status'],
            'title'              => $sub['title'],
            'abstract'           => $sub['abstract'],
            'keywords'           => $sub['keywords'],
            'section_name'       => $sub['section_name'],
            'date_submitted'     => $sub['date_submitted'],
            'date_last_activity' => $sub['date_last_activity'],
            'authors_json'       => $sub['authors'],
        ]);
    }

    /**
     * Enrich authors with OpenAlex and ROR data.
     * Uses batched parallel processing for speed.
     */
    private function enrichAuthors(array $sub): array
    {
        $enriched = 0;
        $pending = 0;

        // Build submission context for multi-signal scoring
        $submissionContext = [
            'title'       => $sub['title'] ?? '',
            'authors'     => $sub['authors'] ?? [],
            'section_name'=> $sub['section_name'] ?? '',
            'keywords'    => $sub['keywords'] ?? [],
        ];

        // Process in batches of 5 to stay within OpenAlex rate limits
        $batches = array_chunk($sub['authors'], 5);
        foreach ($batches as $batch) {
            foreach ($batch as $author) {
                $result = $this->enrichSingleAuthor($author, $submissionContext);

                $this->authorDao->upsert($this->contextId, array_merge($result, [
                    'ojs_submission_id' => $sub['ojs_submission_id'],
                ]));

                if ($result['openalex_match_status'] === 'pending') {
                    $pending++;
                } else {
                    $enriched++;
                }
            }
            // 1-second pause between batches to respect rate limits
            if (count($batches) > 1) {
                sleep(1);
            }
        }

        return ['enriched' => $enriched, 'pending' => $pending];
    }

    /**
     * Enrich a single author with OpenAlex + ROR data.
     *
     * @param array $author        OJS author fields
     * @param array $subContext    Submission context for cross-matching:
     *                             'title', 'authors', 'section_name', 'keywords'
     */
    public function enrichSingleAuthor(array $author, array $subContext = []): array
    {
        $result = [
            'ojs_author_id'         => $author['author_id'],
            'given_name'            => $author['given_name'],
            'family_name'           => $author['family_name'],
            'full_name'             => $author['full_name'],
            'email'                 => $author['email'] ?? null,
            'orcid'                 => $author['orcid'] ?? null,
            'raw_affiliation'       => $author['affiliation'] ?? null,
            'parsed_institution'    => null,
            'parsed_country_code'   => null,
            'parsed_country_name'   => null,
            'institution_source'    => 'unknown',
            'ror_id'                => null,
            'openalex_author_id'    => null,
            'openalex_match_status' => 'not_searched',
            'confidence_score'      => null,
            'h_index'               => null,
            'works_count'           => null,
            'cited_by_count'        => null,
            'openalex_concepts_json' => null,
            'openalex_keywords_json' => null,
        ];

        // 1. Try OpenAlex by ORCID — highest confidence
        $oaAuthor = null;
        if (!empty($author['orcid'])) {
            $orcidClean = preg_replace('#^https?://orcid\.org/#', '', $author['orcid']);
            $oaAuthor = $this->openAlex->findByOrcid($orcidClean);
        }

        // 2. Fallback: search by name
        if (!$oaAuthor && !empty($author['full_name'])) {
            $candidates = $this->openAlex->searchAuthor($author['full_name'], $author['affiliation'] ?? null);

            if (count($candidates) === 1) {
                // Single candidate — still score to verify
                $score = $this->scoreCandidate($author, $candidates[0], $subContext);
                if ($score >= 0.50) {
                    $oaAuthor = $candidates[0];
                    $result['openalex_match_status'] = 'auto';
                    $result['confidence_score'] = $score;
                } else {
                    $result['openalex_match_status'] = 'pending';
                    $result['confidence_score'] = $score;
                    // Store best candidate ID for UI display
                    $result['openalex_author_id'] = $candidates[0]['id'] ?? null;
                    $result['h_index']       = $candidates[0]['summary_stats']['h_index'] ?? null;
                    $result['works_count']   = $candidates[0]['works_count'] ?? null;
                    $result['cited_by_count']= $candidates[0]['cited_by_count'] ?? null;
                }
            } elseif (count($candidates) > 1) {
                // Multiple candidates — score each with full verification
                $scored = [];
                foreach ($candidates as $c) {
                    $scored[] = [
                        'candidate' => $c,
                        'score'     => $this->scoreCandidate($author, $c, $subContext),
                    ];
                }
                // Sort by score descending
                usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
                $best = $scored[0];

                // Tiebreaker: among similar scores, prefer highest works_count
                if (count($scored) > 1
                    && abs($best['score'] - $scored[1]['score']) < 0.05) {
                    $w0 = $best['candidate']['works_count'] ?? 0;
                    $w1 = $scored[1]['candidate']['works_count'] ?? 0;
                    if ($w1 > $w0) {
                        $best = $scored[1];
                    }
                }

                if ($best['score'] >= 0.70) {
                    $oaAuthor = $best['candidate'];
                    $result['openalex_match_status'] = 'auto';
                    $result['confidence_score'] = $best['score'];
                } elseif ($best['score'] >= 0.35) {
                    $result['openalex_match_status'] = 'pending';
                    $result['confidence_score'] = $best['score'];
                    // Store best candidate for UI
                    $result['openalex_author_id'] = $best['candidate']['id'] ?? null;
                    $result['h_index']       = $best['candidate']['summary_stats']['h_index'] ?? null;
                    $result['works_count']   = $best['candidate']['works_count'] ?? null;
                    $result['cited_by_count']= $best['candidate']['cited_by_count'] ?? null;
                } else {
                    $result['openalex_match_status'] = 'not_found';
                }
            } else {
                $result['openalex_match_status'] = 'not_found';
            }
        }

        // 3. Populate from OpenAlex result
        if ($oaAuthor) {
            if ($result['openalex_match_status'] === 'not_searched') {
                $result['openalex_match_status'] = 'auto';
                $result['confidence_score'] = 1.0; // ORCID match
            }
            $result['openalex_author_id'] = $oaAuthor['id'] ?? null;
            $result['h_index']            = $oaAuthor['summary_stats']['h_index'] ?? null;
            $result['works_count']        = $oaAuthor['works_count'] ?? null;
            $result['cited_by_count']     = $oaAuthor['cited_by_count'] ?? null;

            $keywords = $this->openAlex->extractKeywords($oaAuthor);
            $result['openalex_keywords_json'] = $keywords;

            // Institution from OpenAlex
            $lastInst = $oaAuthor['last_known_institutions'][0] ?? ($oaAuthor['last_known_institution'] ?? null);
            if ($lastInst) {
                $result['parsed_institution']  = $lastInst['display_name'] ?? null;
                $result['parsed_country_code'] = $lastInst['country_code'] ?? null;
                $result['institution_source']  = 'openalex';
                $result['ror_id']              = $lastInst['ror'] ?? null;
            }
        }

        // 4. ROR fallback for institution, country, OR missing ror_id
        if (!empty($author['affiliation'])) {
            $needInst    = empty($result['parsed_institution']);
            $needCountry = empty($result['parsed_country_code']);
            $needRor     = empty($result['ror_id']);
            if ($needInst || $needCountry || $needRor) {
                $rorResult = $this->ror->resolve($author['affiliation']);
                if ($rorResult) {
                    if ($needInst) {
                        $result['parsed_institution']  = $rorResult['name'];
                        $result['institution_source']  = 'ror';
                    }
                    if ($needCountry) {
                        $result['parsed_country_code'] = $rorResult['country_code'];
                    }
                    if (empty($result['parsed_country_name']) && !empty($rorResult['country_name'])) {
                        $result['parsed_country_name'] = $rorResult['country_name'];
                    }
                    if (empty($result['ror_id']) && !empty($rorResult['ror_id'])) {
                        $result['ror_id'] = $rorResult['ror_id'];
                    }
                }
            }
        }

        // 5. Regex country fallback — scan affiliation string for known country names
        if (empty($result['parsed_country_code']) && !empty($author['affiliation'])) {
            $regexResult = CountryLookup::extractFromAffiliation($author['affiliation']);
            if ($regexResult) {
                $result['parsed_country_code'] = $regexResult['code'];
                $result['parsed_country_name'] = $regexResult['name'];
                if (empty($result['institution_source']) || $result['institution_source'] === 'unknown') {
                    $result['institution_source'] = 'regex';
                }
            }
        }

        // 6. Country name lookup
        if ($result['parsed_country_code'] && empty($result['parsed_country_name'])) {
            $result['parsed_country_name'] = CountryLookup::getName($result['parsed_country_code']);
        }

        // Rate limit: 100ms between enrichment calls
        usleep(100000);

        return $result;
    }

    /**
     * Score how well an OpenAlex candidate matches an OJS author.
     *
     * 7-signal verification system:
     *   1. ORCID exact match       →  +0.30  (instant high confidence)
     *   2. Article title cross-match→  +0.25  (author’s works contain this title)
     *   3. Co-author network        →  +0.15  (co-authors of this submission appear in candidate’s works)
     *   4. Affiliation similarity    →  +0.10  (similar_text on institution names)
     *   5. Country match             →  +0.05  (ROR-resolved country matches OpenAlex country)
     *   6. Name similarity           →  +0.10  (similar_text on full names)
     *   7. Works volume bonus        →  +0.05  (higher works_count = more established profile)
     *
     * Max possible score: 1.00
     */
    private function scoreCandidate(array $ojsAuthor, array $candidate, array $subContext = []): float
    {
        $score = 0.0;

        // ------- Signal 1: ORCID exact match (30%) -------
        if (!empty($ojsAuthor['orcid']) && !empty($candidate['orcid'])) {
            $ojsOrcid = preg_replace('#^https?://orcid\.org/#', '', $ojsAuthor['orcid']);
            if ($ojsOrcid === $candidate['orcid']) {
                $score += 0.30;
            }
        }

        // ------- Signal 2: Article title cross-match (25%) -------
        $submissionTitle = mb_strtolower(trim($subContext['title'] ?? ''));
        if ($submissionTitle && !empty($candidate['id'])) {
            try {
                $works = $this->openAlex->getAuthorWorkTitles($candidate['id'], 25);
                foreach ($works as $work) {
                    $workTitle = mb_strtolower(trim($work['title'] ?? ''));
                    if (!$workTitle) continue;
                    similar_text($submissionTitle, $workTitle, $titlePct);
                    if ($titlePct >= 80) {
                        $score += 0.25;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // Silently skip if API fails
            }
        }

        // ------- Signal 3: Co-author network (15%) -------
        $coAuthors = $subContext['authors'] ?? [];
        if (count($coAuthors) > 1 && !empty($candidate['id'])) {
            try {
                // Re-use works fetched above if available, otherwise fetch
                $works = $works ?? $this->openAlex->getAuthorWorkTitles($candidate['id'], 25);
                $coAuthorNames = [];
                foreach ($coAuthors as $ca) {
                    if (($ca['author_id'] ?? 0) !== ($ojsAuthor['author_id'] ?? -1)) {
                        $coAuthorNames[] = mb_strtolower(trim($ca['full_name'] ?? ''));
                    }
                }

                $found = false;
                foreach ($works as $work) {
                    foreach ($work['authorships'] ?? [] as $ship) {
                        $shipName = mb_strtolower($ship['author']['display_name'] ?? '');
                        foreach ($coAuthorNames as $caName) {
                            if (!$caName) continue;
                            similar_text($caName, $shipName, $caPct);
                            if ($caPct >= 85) {
                                $found = true;
                                break 3;
                            }
                        }
                    }
                }
                if ($found) {
                    $score += 0.15;
                }
            } catch (\Throwable $e) {
                // Silently skip
            }
        }

        // ------- Signal 4: Affiliation similarity (10%) -------
        $ojsAff = mb_strtolower($ojsAuthor['affiliation'] ?? '');
        if ($ojsAff) {
            $lastInst = $candidate['last_known_institutions'][0] ?? null;
            if ($lastInst) {
                $oaAff = mb_strtolower($lastInst['display_name'] ?? '');
                similar_text($ojsAff, $oaAff, $affPct);
                $score += ($affPct / 100) * 0.10;
            }
        }

        // ------- Signal 5: Country match (5%) -------
        if (!empty($ojsAff)) {
            $lastInst = $candidate['last_known_institutions'][0] ?? null;
            $oaCountry = $lastInst['country_code'] ?? null;
            if ($oaCountry) {
                $rorResult = $this->ror->resolve($ojsAuthor['affiliation'] ?? '');
                if ($rorResult && strtoupper($rorResult['country_code']) === strtoupper($oaCountry)) {
                    $score += 0.05;
                }
            }
        }

        // ------- Signal 6: Name similarity (10%) -------
        $ojsName = mb_strtolower($ojsAuthor['full_name'] ?? '');
        $oaName  = mb_strtolower($candidate['display_name'] ?? '');
        similar_text($ojsName, $oaName, $namePct);
        $score += ($namePct / 100) * 0.10;

        // ------- Signal 7: Works volume bonus (5%) -------
        $worksCount = $candidate['works_count'] ?? 0;
        if ($worksCount > 0) {
            $score += min(0.05, ($worksCount / 100) * 0.05);
        }

        return round(min(1.0, $score), 2);
    }

    /**
     * Enrich a single submission on-demand (used by the workflow panel).
     *
     * Fetches one submission from the OJS DB, stores it in our cache,
     * and enriches its authors with OpenAlex + ROR.
     */
    public function enrichSubmission(int $ojsSubmissionId): array
    {
        $query = DB::table('submissions AS s')
            ->join('publications AS p', function ($join) {
                $join->on('p.submission_id', '=', 's.submission_id')
                     ->whereColumn('p.publication_id', '=', DB::raw(
                         '(SELECT MAX(p2.publication_id) FROM publications p2 WHERE p2.submission_id = s.submission_id)'
                     ));
            })
            ->where('s.context_id', $this->contextId)
            ->where('s.submission_id', $ojsSubmissionId)
            ->select(['s.submission_id', 's.status', 's.date_submitted', 's.date_last_activity', 'p.publication_id']);

        $row = $query->first();
        if (!$row) {
            return ['enriched' => 0, 'pending' => 0, 'error' => 'Submission not found'];
        }

        // Build submission array using the same logic as fetchSubmissions
        $pubId = $row->publication_id;

        $titleRow = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'title')->first();
        $abstractRow = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'abstract')->first();

        $keywordRows = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'keywords')->get();
        $keywords = [];
        foreach ($keywordRows as $kw) {
            $decoded = json_decode($kw->setting_value, true);
            if (is_array($decoded)) {
                foreach ($decoded as $val) {
                    if (is_array($val)) {
                        $keywords = array_merge($keywords, $val);
                    } else {
                        $keywords[] = $val;
                    }
                }
            }
        }

        $sectionRow = DB::table('publications AS pub')
            ->join('sections AS sec', 'sec.section_id', '=', 'pub.section_id')
            ->join('section_settings AS ss', function ($join) {
                $join->on('ss.section_id', '=', 'sec.section_id')->where('ss.setting_name', '=', 'title');
            })
            ->where('pub.publication_id', $pubId)->select('ss.setting_value')->first();

        $authorRows = DB::table('authors AS a')
            ->join('author_settings AS afs', function ($join) {
                $join->on('afs.author_id', '=', 'a.author_id')->where('afs.setting_name', '=', 'familyName');
            })
            ->leftJoin('author_settings AS ags', function ($join) {
                $join->on('ags.author_id', '=', 'a.author_id')->where('ags.setting_name', '=', 'givenName');
            })
            ->leftJoin('author_settings AS aaf', function ($join) {
                $join->on('aaf.author_id', '=', 'a.author_id')->where('aaf.setting_name', '=', 'affiliation');
            })
            ->where('a.publication_id', $pubId)
            ->select([
                'a.author_id', 'a.email',
                DB::raw("COALESCE(ags.setting_value, '') AS given_name"),
                DB::raw("COALESCE(afs.setting_value, '') AS family_name"),
                DB::raw("COALESCE(aaf.setting_value, '') AS affiliation"),
            ])
            ->get()->toArray();

        $authors = [];
        foreach ($authorRows as $ar) {
            $orcidRow = DB::table('author_settings')
                ->where('author_id', $ar->author_id)->where('setting_name', 'orcid')->first();
            $authors[] = [
                'author_id'   => $ar->author_id,
                'given_name'  => $ar->given_name,
                'family_name' => $ar->family_name,
                'full_name'   => trim($ar->given_name . ' ' . $ar->family_name),
                'email'       => $ar->email,
                'affiliation' => $ar->affiliation,
                'orcid'       => $orcidRow ? $orcidRow->setting_value : null,
            ];
        }

        $sub = [
            'ojs_submission_id'  => $row->submission_id,
            'ojs_status'         => $row->status,
            'title'              => $titleRow ? $titleRow->setting_value : '',
            'abstract'           => $abstractRow ? $abstractRow->setting_value : '',
            'keywords'           => $keywords,
            'section_name'       => $sectionRow ? $sectionRow->setting_value : null,
            'date_submitted'     => $row->date_submitted,
            'date_last_activity' => $row->date_last_activity,
            'authors'            => $authors,
        ];

        $this->storeSubmission($sub);
        $stats = $this->enrichAuthors($sub);

        EditorialAnalyticsPlugin::log("On-demand enrichment for submission #{$ojsSubmissionId}: " .
            "{$stats['enriched']} enriched, {$stats['pending']} pending");

        return $stats;
    }

    /**
     * Refresh a submission's author data from OJS tables.
     *
     * Always re-reads names, affiliations, ORCID from OJS so edits
     * made in the workflow are reflected immediately.  Only calls
     * OpenAlex when the author is brand-new or their name / ORCID
     * actually changed (avoids unnecessary API calls).
     */
    public function refreshSubmission(int $ojsSubmissionId): array
    {
        $query = DB::table('submissions AS s')
            ->join('publications AS p', function ($join) {
                $join->on('p.submission_id', '=', 's.submission_id')
                     ->whereColumn('p.publication_id', '=', DB::raw(
                         '(SELECT MAX(p2.publication_id) FROM publications p2 WHERE p2.submission_id = s.submission_id)'
                     ));
            })
            ->where('s.context_id', $this->contextId)
            ->where('s.submission_id', $ojsSubmissionId)
            ->select(['s.submission_id', 's.status', 's.date_submitted', 's.date_last_activity', 'p.publication_id']);

        $row = $query->first();
        if (!$row) {
            return ['refreshed' => 0, 'enriched' => 0];
        }

        $pubId = $row->publication_id;

        // --- re-read submission metadata --------------------------------
        $titleRow = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'title')->first();
        $abstractRow = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'abstract')->first();

        $keywordRows = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'keywords')->get();
        $keywords = [];
        foreach ($keywordRows as $kw) {
            $decoded = json_decode($kw->setting_value, true);
            if (is_array($decoded)) {
                foreach ($decoded as $val) {
                    if (is_array($val)) {
                        $keywords = array_merge($keywords, $val);
                    } else {
                        $keywords[] = $val;
                    }
                }
            }
        }

        $sectionRow = DB::table('publications AS pub')
            ->join('sections AS sec', 'sec.section_id', '=', 'pub.section_id')
            ->join('section_settings AS ss', function ($join) {
                $join->on('ss.section_id', '=', 'sec.section_id')->where('ss.setting_name', '=', 'title');
            })
            ->where('pub.publication_id', $pubId)->select('ss.setting_value')->first();

        // --- re-read authors from OJS -----------------------------------
        $authorRows = DB::table('authors AS a')
            ->join('author_settings AS afs', function ($join) {
                $join->on('afs.author_id', '=', 'a.author_id')->where('afs.setting_name', '=', 'familyName');
            })
            ->leftJoin('author_settings AS ags', function ($join) {
                $join->on('ags.author_id', '=', 'a.author_id')->where('ags.setting_name', '=', 'givenName');
            })
            ->leftJoin('author_settings AS aaf', function ($join) {
                $join->on('aaf.author_id', '=', 'a.author_id')->where('aaf.setting_name', '=', 'affiliation');
            })
            ->where('a.publication_id', $pubId)
            ->select([
                'a.author_id', 'a.email',
                DB::raw("COALESCE(ags.setting_value, '') AS given_name"),
                DB::raw("COALESCE(afs.setting_value, '') AS family_name"),
                DB::raw("COALESCE(aaf.setting_value, '') AS affiliation"),
            ])
            ->get()->toArray();

        $authors = [];
        foreach ($authorRows as $ar) {
            $orcidRow = DB::table('author_settings')
                ->where('author_id', $ar->author_id)->where('setting_name', 'orcid')->first();
            $authors[] = [
                'author_id'   => $ar->author_id,
                'given_name'  => $ar->given_name,
                'family_name' => $ar->family_name,
                'full_name'   => trim($ar->given_name . ' ' . $ar->family_name),
                'email'       => $ar->email,
                'affiliation' => $ar->affiliation,
                'orcid'       => $orcidRow ? $orcidRow->setting_value : null,
            ];
        }

        $sub = [
            'ojs_submission_id'  => $row->submission_id,
            'ojs_status'         => $row->status,
            'title'              => $titleRow ? $titleRow->setting_value : '',
            'abstract'           => $abstractRow ? $abstractRow->setting_value : '',
            'keywords'           => $keywords,
            'section_name'       => $sectionRow ? $sectionRow->setting_value : null,
            'date_submitted'     => $row->date_submitted,
            'date_last_activity' => $row->date_last_activity,
            'authors'            => $authors,
        ];

        $this->storeSubmission($sub);

        // Build submission context for multi-signal scoring
        $subContext = [
            'title'       => $sub['title'],
            'authors'     => $authors,
            'section_name'=> $sub['section_name'] ?? '',
            'keywords'    => $sub['keywords'] ?? [],
        ];

        // --- selectively enrich authors ---------------------------------
        $enriched = 0;
        foreach ($authors as $author) {
            $existing = DB::table('ea_enriched_authors')
                ->where('context_id', $this->contextId)
                ->where('ojs_author_id', $author['author_id'])
                ->where('ojs_submission_id', $ojsSubmissionId)
                ->first();

            $nameChanged = !$existing
                || $existing->given_name  !== $author['given_name']
                || $existing->family_name !== $author['family_name']
                || ($existing->orcid ?? '') !== ($author['orcid'] ?? '');

            if ($nameChanged) {
                // Name, ORCID, or brand-new author → full OpenAlex enrichment
                $result = $this->enrichSingleAuthor($author, $subContext);
                $this->authorDao->upsert($this->contextId, array_merge($result, [
                    'ojs_submission_id' => $ojsSubmissionId,
                ]));
                $enriched++;
            } else {
                // Name unchanged → just refresh OJS fields (affiliation, email)
                DB::table('ea_enriched_authors')
                    ->where('id', $existing->id)
                    ->update([
                        'given_name'      => $author['given_name'],
                        'family_name'     => $author['family_name'],
                        'full_name'       => $author['full_name'],
                        'email'           => $author['email'],
                        'orcid'           => $author['orcid'],
                        'raw_affiliation' => $author['affiliation'],
                        'enriched_at'     => date('Y-m-d H:i:s'),
                    ]);
            }
        }

        // Remove authors that were deleted from the OJS submission
        $currentOjsIds = array_map(fn($a) => $a['author_id'], $authors);
        if (!empty($currentOjsIds)) {
            DB::table('ea_enriched_authors')
                ->where('context_id', $this->contextId)
                ->where('ojs_submission_id', $ojsSubmissionId)
                ->whereNotIn('ojs_author_id', $currentOjsIds)
                ->delete();
        }

        EditorialAnalyticsPlugin::log("Refresh submission #{$ojsSubmissionId}: " .
            count($authors) . " authors, {$enriched} re-enriched");

        return ['refreshed' => count($authors), 'enriched' => $enriched];
    }

    /**
     * Start a chunked sync — just fetches submission IDs and stores them.
     * Returns the sync log ID and total count.
     */
    public function startChunkedSync(bool $full = false, ?int $userId = null): array
    {
        // Check if there's already a running sync
        $running = $this->syncDao->getRunningSync($this->contextId);
        if ($running) {
            // Detect stale/zombie syncs — auto-cancel if older than 30 min or has no data
            $startedAt = strtotime($running->started_at ?? '');
            $isStale   = $startedAt && (time() - $startedAt > 1800);
            $isEmpty   = empty($running->submissions_fetched);

            if ($isStale || $isEmpty) {
                $this->syncDao->logFinish(
                    $running->id, 0, 0, 0,
                    'Auto-cancelled: stale sync (started ' . ($running->started_at ?? 'unknown') . ')'
                );
                EditorialAnalyticsPlugin::log(
                    "Stale sync #{$running->id} cancelled (stale={$isStale}, empty={$isEmpty})"
                );
                // Fall through to create a new sync
            } else {
                return [
                    'sync_id' => $running->id,
                    'total'   => $running->submissions_fetched ?? 0,
                    'offset'  => $running->sync_offset ?? 0,
                    'status'  => 'running',
                    'resumed' => true,
                ];
            }
        }

        $submissions = $this->fetchSubmissions($full);
        $total = count($submissions);

        // Store submission IDs as JSON in plugin setting for this sync
        $subIds = array_map(fn($s) => $s['ojs_submission_id'], $submissions);

        $logId = $this->syncDao->logStart($this->contextId, $full ? 'full' : 'delta', $userId);

        // Store total and offset=0
        $this->syncDao->updateProgress($logId, $total, 0, 0, 0);

        // Pre-store all submissions in cache
        foreach ($submissions as $sub) {
            $this->storeSubmission($sub);
        }

        // Store the submission ID list for chunk processing
        DB::table('ea_sync_log')
            ->where('id', $logId)
            ->update(['error_message' => json_encode($subIds)]);

        return [
            'sync_id' => $logId,
            'total'   => $total,
            'offset'  => 0,
            'status'  => 'running',
            'resumed' => false,
        ];
    }

    /**
     * Process a chunk of submissions for a running sync.
     * Returns progress info.
     */
    public function processChunk(int $syncId, int $chunkSize = 10): array
    {
        $syncLog = DB::table('ea_sync_log')->where('id', $syncId)->first();
        if (!$syncLog || $syncLog->status !== 'running') {
            return ['done' => true, 'error' => 'No running sync found'];
        }

        $subIds = json_decode($syncLog->error_message ?? '[]', true) ?: [];
        $total = count($subIds);
        $offset = (int) ($syncLog->sync_offset ?? 0);
        $enrichedSoFar = (int) ($syncLog->authors_enriched ?? 0);
        $pendingSoFar = (int) ($syncLog->authors_pending ?? 0);

        if ($offset >= $total) {
            // Already done
            $this->syncDao->logFinish($syncId, $total, $enrichedSoFar, $pendingSoFar);
            // Clear the subIds from error_message
            DB::table('ea_sync_log')->where('id', $syncId)
                ->update(['error_message' => null]);
            return [
                'done'     => true,
                'total'    => $total,
                'offset'   => $total,
                'enriched' => $enrichedSoFar,
                'pending'  => $pendingSoFar,
            ];
        }

        $chunk = array_slice($subIds, $offset, $chunkSize);
        $chunkEnriched = 0;
        $chunkPending = 0;

        foreach ($chunk as $subId) {
            try {
                $stats = $this->enrichSubmission($subId);
                $chunkEnriched += $stats['enriched'] ?? 0;
                $chunkPending += $stats['pending'] ?? 0;
            } catch (\Throwable $e) {
                EditorialAnalyticsPlugin::log("Chunk sync error for sub #{$subId}: " . $e->getMessage());
            }
        }

        $newOffset = $offset + count($chunk);
        $newEnriched = $enrichedSoFar + $chunkEnriched;
        $newPending = $pendingSoFar + $chunkPending;

        $this->syncDao->updateProgress($syncId, $total, $newEnriched, $newPending, $newOffset);

        if ($newOffset >= $total) {
            $this->syncDao->logFinish($syncId, $total, $newEnriched, $newPending);
            DB::table('ea_sync_log')->where('id', $syncId)
                ->update(['error_message' => null]);
            return [
                'done'     => true,
                'total'    => $total,
                'offset'   => $total,
                'enriched' => $newEnriched,
                'pending'  => $newPending,
            ];
        }

        return [
            'done'     => false,
            'total'    => $total,
            'offset'   => $newOffset,
            'enriched' => $newEnriched,
            'pending'  => $newPending,
        ];
    }

    /**
     * Enrich a confirmed OpenAlex author — fetch full profile and return enrichment data.
     */
    public function enrichConfirmedAuthor(string $openalexId, ?string $rawAffiliation = null): array
    {
        $oaAuthor = $this->openAlex->getAuthor($openalexId);
        if (!$oaAuthor) {
            return [];
        }

        $result = [
            'h_index'            => $oaAuthor['summary_stats']['h_index'] ?? null,
            'works_count'        => $oaAuthor['works_count'] ?? null,
            'cited_by_count'     => $oaAuthor['cited_by_count'] ?? null,
            'confidence_score'   => 1.0, // User-confirmed
            'parsed_institution' => null,
            'parsed_country_code'=> null,
            'parsed_country_name'=> null,
            'institution_source' => 'unknown',
            'ror_id'             => null,
        ];

        // Keywords from OpenAlex profile
        $keywords = $this->openAlex->extractKeywords($oaAuthor);
        $result['openalex_keywords_json'] = !empty($keywords) ? json_encode($keywords) : null;

        // Institution from OpenAlex
        $lastInst = $oaAuthor['last_known_institutions'][0] ?? ($oaAuthor['last_known_institution'] ?? null);
        if ($lastInst) {
            $result['parsed_institution']   = $lastInst['display_name'] ?? null;
            $result['parsed_country_code']  = $lastInst['country_code'] ?? null;
            $result['institution_source']   = 'openalex';
        }

        // ROR fallback for institution or country
        $aff = $rawAffiliation ?: '';
        if (!empty($aff)) {
            $needInst    = empty($result['parsed_institution']);
            $needCountry = empty($result['parsed_country_code']);
            if ($needInst || $needCountry) {
                $rorResult = $this->ror->resolve($aff);
                if ($rorResult) {
                    if ($needInst) {
                        $result['parsed_institution'] = $rorResult['name'];
                        $result['institution_source'] = 'ror';
                    }
                    if ($needCountry) {
                        $result['parsed_country_code'] = $rorResult['country_code'];
                    }
                    if (empty($result['parsed_country_name']) && !empty($rorResult['country_name'])) {
                        $result['parsed_country_name'] = $rorResult['country_name'];
                    }
                    if (empty($result['ror_id']) && !empty($rorResult['ror_id'])) {
                        $result['ror_id'] = $rorResult['ror_id'];
                    }
                }
            }
        }

        // Regex country fallback
        if (empty($result['parsed_country_code']) && !empty($aff)) {
            $regexResult = CountryLookup::extractFromAffiliation($aff);
            if ($regexResult) {
                $result['parsed_country_code'] = $regexResult['code'];
                $result['parsed_country_name'] = $regexResult['name'];
                if (empty($result['institution_source']) || $result['institution_source'] === 'unknown') {
                    $result['institution_source'] = 'regex';
                }
            }
        }

        // Country name lookup
        if ($result['parsed_country_code'] && empty($result['parsed_country_name'])) {
            $result['parsed_country_name'] = CountryLookup::getName($result['parsed_country_code']);
        }

        return $result;
    }

    /**
     * Get last sync summary.
     */
    public function getLastSyncSummary(): ?object
    {
        return $this->syncDao->getLastSync($this->contextId);
    }

    /**
     * Re-enrich a single author from scratch.
     *
     * Clears any existing match data and re-runs the full OpenAlex
     * enrichment pipeline with multi-signal scoring.  Used by the
     * "Re-search" button in the Author Analytics tab.
     */
    public function reEnrichAuthor(int $ojsAuthorId, int $ojsSubmissionId): array
    {
        // Read current OJS author data
        $authorRow = DB::table('authors AS a')
            ->join('author_settings AS afs', function ($join) {
                $join->on('afs.author_id', '=', 'a.author_id')->where('afs.setting_name', '=', 'familyName');
            })
            ->leftJoin('author_settings AS ags', function ($join) {
                $join->on('ags.author_id', '=', 'a.author_id')->where('ags.setting_name', '=', 'givenName');
            })
            ->leftJoin('author_settings AS aaf', function ($join) {
                $join->on('aaf.author_id', '=', 'a.author_id')->where('aaf.setting_name', '=', 'affiliation');
            })
            ->where('a.author_id', $ojsAuthorId)
            ->select([
                'a.author_id', 'a.email', 'a.publication_id',
                DB::raw("COALESCE(ags.setting_value, '') AS given_name"),
                DB::raw("COALESCE(afs.setting_value, '') AS family_name"),
                DB::raw("COALESCE(aaf.setting_value, '') AS affiliation"),
            ])
            ->first();

        if (!$authorRow) {
            return ['error' => 'Author not found in OJS'];
        }

        $orcidRow = DB::table('author_settings')
            ->where('author_id', $ojsAuthorId)->where('setting_name', 'orcid')->first();

        $author = [
            'author_id'   => $authorRow->author_id,
            'given_name'  => $authorRow->given_name,
            'family_name' => $authorRow->family_name,
            'full_name'   => trim($authorRow->given_name . ' ' . $authorRow->family_name),
            'email'       => $authorRow->email,
            'affiliation' => $authorRow->affiliation,
            'orcid'       => $orcidRow ? $orcidRow->setting_value : null,
        ];

        // Build submission context
        $pubId = $authorRow->publication_id;
        $titleRow = DB::table('publication_settings')
            ->where('publication_id', $pubId)->where('setting_name', 'title')->first();

        $coAuthorRows = DB::table('authors AS a')
            ->join('author_settings AS afs', function ($join) {
                $join->on('afs.author_id', '=', 'a.author_id')->where('afs.setting_name', '=', 'familyName');
            })
            ->leftJoin('author_settings AS ags', function ($join) {
                $join->on('ags.author_id', '=', 'a.author_id')->where('ags.setting_name', '=', 'givenName');
            })
            ->where('a.publication_id', $pubId)
            ->select([
                'a.author_id',
                DB::raw("COALESCE(ags.setting_value, '') AS given_name"),
                DB::raw("COALESCE(afs.setting_value, '') AS family_name"),
            ])
            ->get()->toArray();

        $coAuthors = [];
        foreach ($coAuthorRows as $ca) {
            $coAuthors[] = [
                'author_id'   => $ca->author_id,
                'full_name'   => trim($ca->given_name . ' ' . $ca->family_name),
            ];
        }

        $subContext = [
            'title'   => $titleRow ? $titleRow->setting_value : '',
            'authors' => $coAuthors,
        ];

        // Clear existing match data
        DB::table('ea_enriched_authors')
            ->where('context_id', $this->contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->where('ojs_submission_id', $ojsSubmissionId)
            ->delete();

        DB::table('ea_author_openalex_map')
            ->where('context_id', $this->contextId)
            ->where('ojs_author_id', $ojsAuthorId)
            ->delete();

        // Re-run enrichment
        $result = $this->enrichSingleAuthor($author, $subContext);
        $this->authorDao->upsert($this->contextId, array_merge($result, [
            'ojs_submission_id' => $ojsSubmissionId,
        ]));

        EditorialAnalyticsPlugin::log("Re-enriched author #{$ojsAuthorId}: status={$result['openalex_match_status']}, confidence={$result['confidence_score']}");

        return $result;
    }
}
