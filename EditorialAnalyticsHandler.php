<?php

/**
 * @file plugins/generic/editorialAnalytics/EditorialAnalyticsHandler.php
 *
 * v1.2.0 — Every AJAX endpoint wrapped in try/catch with JSON error
 *           diagnostics visible in browser Network tab and console.
 */

namespace APP\plugins\generic\editorialAnalytics;

use APP\core\Application;
use APP\handler\Handler;
use APP\plugins\generic\editorialAnalytics\classes\AnalyticsSubmissionDAO;
use APP\plugins\generic\editorialAnalytics\classes\EnrichedAuthorDAO;
use APP\plugins\generic\editorialAnalytics\classes\SyncManager;
use APP\plugins\generic\editorialAnalytics\classes\SyncLogDAO;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use PKP\db\DAORegistry;
use PKP\plugins\PluginRegistry;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\Role;
use APP\facades\Repo;

class EditorialAnalyticsHandler extends Handler
{
    /** @var EditorialAnalyticsPlugin|null */
    private $plugin;

    public function __construct()
    {
        parent::__construct();
        $this->addRoleAssignment(
            [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR],
            [
                'index', 'dashboard', 'submissions', 'submissionDetail',
                'sync', 'syncStatus', 'disambiguate', 'confirmMatch',
                'rejectMatch', 'exportCsv', 'dashboardData', 'submissionsData',
                'submissionPanel', 'researchAuthor',
                'syncStart', 'syncChunk', 'exportPdf',
            ]
        );
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    /* ─── helpers ─────────────────────────────────────────────── */

    private function getPlugin(): EditorialAnalyticsPlugin
    {
        if (!$this->plugin) {
            $this->plugin = PluginRegistry::getPlugin('generic', 'editorialanalyticsplugin');
        }
        return $this->plugin;
    }

    /**
     * Send a JSON success response and exit.
     */
    private function jsonResponse(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }

    /**
     * Send a JSON error response with diagnostic details and exit.
     * The payload is intentionally verbose so the browser Network tab
     * shows exactly what went wrong.
     */
    private function jsonError(string $message, string $endpoint, ?\Throwable $e = null, int $code = 500): void
    {
        $payload = [
            'error'    => true,
            'message'  => $message,
            'endpoint' => $endpoint,
        ];
        if ($e) {
            $payload['exception'] = get_class($e);
            $payload['detail']    = $e->getMessage();
            $payload['file']      = $e->getFile() . ':' . $e->getLine();
            $payload['trace']     = array_slice(
                array_map(function ($f) {
                    return ($f['file'] ?? '?') . ':' . ($f['line'] ?? '?')
                        . ' ' . ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '');
                }, $e->getTrace()),
                0,
                12
            );
            EditorialAnalyticsPlugin::log("[{$endpoint}] ERROR {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
        } else {
            EditorialAnalyticsPlugin::log("[{$endpoint}] ERROR {$message}");
        }
        $this->jsonResponse($payload, $code);
    }

    /**
     * Quick check whether our custom tables exist.
     * Returns false on the very first install if the migration hasn't run.
     */
    private function tablesExist(): bool
    {
        try {
            DB::table('ea_submissions')->limit(1)->count();
            return true;
        } catch (\Throwable $e) {
            EditorialAnalyticsPlugin::log('[tablesExist] Tables missing: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Return a valid-but-empty dashboard payload + a _debug hint.
     */
    private function emptyDashboard(string $reason): void
    {
        $this->jsonResponse([
            '_debug' => $reason,
            'summary' => [
                'total_submissions' => 0, 'total_authors' => 0,
                'distinct_countries' => 0, 'distinct_institutions' => 0,
                'avg_h_index' => null, 'pending_disambiguation' => 0,
            ],
            'credibility' => [], 'geography' => ['countries' => [], 'diversity_index' => 0],
            'keywords' => [], 'institutions' => [], 'trend' => [], 'last_sync' => null,
        ]);
    }

    /* ================================================================
       PAGE: Dashboard
       ================================================================ */

    public function index($args, $request)
    {
        return $this->dashboard($args, $request);
    }

    public function dashboard($args, $request)
    {
        $plugin      = $this->getPlugin();
        $templateMgr = TemplateManager::getManager($request);

        $templateMgr->addStyleSheet('leafletCSS',
            'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
            ['contexts' => 'backend']);
        $templateMgr->addStyleSheet('eaCSS',
            $request->getBaseUrl() . '/plugins/generic/editorialAnalytics/assets/css/editorial-analytics.css',
            ['contexts' => 'backend']);

        $templateMgr->addJavaScript('apexCharts',
            'https://cdn.jsdelivr.net/npm/apexcharts',
            ['contexts' => 'backend']);
        $templateMgr->addJavaScript('leaflet',
            'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
            ['contexts' => 'backend']);
        $templateMgr->addJavaScript('eaDashboard',
            $request->getBaseUrl() . '/plugins/generic/editorialAnalytics/assets/js/dashboard.js',
            ['contexts' => 'backend']);

        $router = $request->getRouter();
        $templateMgr->assign([
            'pageTitle'          => __('plugins.generic.editorialAnalytics.dashboard.title'),
            'dashboardDataUrl'   => $router->url($request, null, 'editorialAnalytics', 'dashboardData'),
            'syncUrl'            => $router->url($request, null, 'editorialAnalytics', 'sync'),
            'syncStatusUrl'      => $router->url($request, null, 'editorialAnalytics', 'syncStatus'),
            'submissionsPageUrl' => $router->url($request, null, 'editorialAnalytics', 'submissions'),
            'exportUrl'          => $router->url($request, null, 'editorialAnalytics', 'exportCsv'),
        ]);

        return $templateMgr->display($plugin->getTemplateResource('dashboard.tpl'));
    }

    /* ================================================================
       PAGE: Submission Intelligence
       ================================================================ */

    public function submissions($args, $request)
    {
        $plugin      = $this->getPlugin();
        $templateMgr = TemplateManager::getManager($request);
        $router      = $request->getRouter();

        $templateMgr->addStyleSheet('eaCSS',
            $request->getBaseUrl() . '/plugins/generic/editorialAnalytics/assets/css/editorial-analytics.css',
            ['contexts' => 'backend']);
        $templateMgr->addJavaScript('eaSubmissions',
            $request->getBaseUrl() . '/plugins/generic/editorialAnalytics/assets/js/submissions.js',
            ['contexts' => 'backend']);

        $templateMgr->assign([
            'pageTitle'               => __('plugins.generic.editorialAnalytics.submissions.title'),
            'submissionsDataUrl'      => $router->url($request, null, 'editorialAnalytics', 'submissionsData'),
            'submissionDetailBaseUrl' => $router->url($request, null, 'editorialAnalytics', 'submissionDetail'),
            'confirmMatchUrl'         => $router->url($request, null, 'editorialAnalytics', 'confirmMatch'),
            'rejectMatchUrl'          => $router->url($request, null, 'editorialAnalytics', 'rejectMatch'),
            'dashboardUrl'            => $router->url($request, null, 'editorialAnalytics', 'dashboard'),
        ]);

        return $templateMgr->display($plugin->getTemplateResource('submissions.tpl'));
    }

    /* ================================================================
       AJAX: Dashboard Data
       ================================================================ */

    public function dashboardData($args, $request)
    {
        $ep = 'dashboardData';
        EditorialAnalyticsPlugin::log("[{$ep}] Called");

        try {
            if (!$this->tablesExist()) {
                $this->emptyDashboard(
                    'Tables ea_submissions / ea_enriched_authors not found. '
                    . 'Disable & re-enable the plugin, or run: php lib/pkp/tools/upgrade.php upgrade'
                );
                return; // emptyDashboard calls exit
            }

            $context   = $request->getContext();
            $contextId = $context->getId();
            EditorialAnalyticsPlugin::log("[{$ep}] contextId={$contextId}");

            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
            $syncDao   = DAORegistry::getDAO('SyncLogDAO');

            if (!$subDao || !$authorDao) {
                $this->jsonError('DAO not found in registry — plugin may need re-enable', $ep, null, 500);
                return;
            }

            $totalSubs = $subDao->countByContext($contextId);
            EditorialAnalyticsPlugin::log("[{$ep}] totalSubs={$totalSubs}");

            $summary = $authorDao->getSummary($contextId);
            $hIndex  = $authorDao->getHIndexDistribution($contextId);

            // Credibility buckets
            $credibility = [];
            if (!empty($hIndex['buckets'])) {
                foreach ($hIndex['buckets'] as $bucket => $count) {
                    $credibility[] = ['bucket' => $bucket, 'count' => $count];
                }
            }

            // Geography
            $rawCountries = $authorDao->getDistinctCountries($contextId);
            $countries = [];
            foreach ($rawCountries as $c) {
                $countries[] = [
                    'country_code' => $c->parsed_country_code,
                    'country_name' => $c->parsed_country_name ?? $c->parsed_country_code,
                    'count'        => $c->author_count,
                ];
            }
            $totalForDiv   = array_sum(array_column($countries, 'count'));
            $shannonIndex  = 0;
            if ($totalForDiv > 0) {
                foreach ($countries as $c) {
                    $p = $c['count'] / $totalForDiv;
                    if ($p > 0) $shannonIndex -= $p * log($p);
                }
            }

            // Institutions
            $rawInst      = $authorDao->getDistinctInstitutions($contextId);
            $institutions = [];
            foreach ($rawInst as $inst) {
                $institutions[] = [
                    'institution' => $inst->parsed_institution,
                    'count'       => $inst->author_count,
                ];
            }

            // Keywords — with auto-backfill from OJS controlled_vocabs
            $allSubs = $subDao->getByContext($contextId);

            // Check if keywords need backfilling (cache empty but OJS has data)
            $hasAnyKw = false;
            foreach ($allSubs as $sub) {
                if (!empty($sub->keywords) && $sub->keywords !== '[]' && $sub->keywords !== 'null') {
                    $hasAnyKw = true;
                    break;
                }
            }

            if (!$hasAnyKw && count($allSubs) > 0) {
                // Auto-backfill: fetch keywords from controlled_vocabs for each cached submission
                $backfilled = 0;
                foreach ($allSubs as $sub) {
                    $ojsSubId = $sub->ojs_submission_id;
                    // Get the latest publication_id for this submission
                    $pubRow = DB::table('publications')
                        ->where('submission_id', $ojsSubId)
                        ->orderByDesc('publication_id')
                        ->first();
                    if (!$pubRow) continue;

                    $pubId = $pubRow->publication_id;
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

                    $keywords = [];
                    foreach ($kwEntries as $entry) {
                        $kw = trim($entry->setting_value ?? '');
                        if ($kw !== '') $keywords[] = $kw;
                    }

                    if (!empty($keywords)) {
                        DB::table('ea_submissions')
                            ->where('id', $sub->id)
                            ->update(['keywords' => json_encode($keywords)]);
                        $backfilled++;
                    }
                }

                EditorialAnalyticsPlugin::log("[dashboardData] Auto-backfilled keywords for {$backfilled}/{$totalSubs} submissions");

                // Re-fetch submissions with updated keywords
                if ($backfilled > 0) {
                    $allSubs = $subDao->getByContext($contextId);
                }
            }

            // Build keyword frequency counts
            $kwCounts = [];
            foreach ($allSubs as $sub) {
                $rawKws = json_decode($sub->keywords ?? '[]', true) ?: [];
                // Flatten locale-keyed arrays like {"en":["kw1","kw2"]}
                $flatKws = [];
                foreach ($rawKws as $val) {
                    if (is_array($val)) {
                        $flatKws = array_merge($flatKws, $val);
                    } else {
                        $flatKws[] = $val;
                    }
                }
                foreach ($flatKws as $kw) {
                    if (!is_string($kw)) continue;
                    $kw = mb_strtolower(trim($kw));
                    if ($kw) $kwCounts[$kw] = ($kwCounts[$kw] ?? 0) + 1;
                }
            }

            arsort($kwCounts);
            $keywords = [];
            foreach (array_slice($kwCounts, 0, 30, true) as $kw => $cnt) {
                $pct = $totalSubs > 0 ? round(($cnt / $totalSubs) * 100, 1) : 0;
                $keywords[] = [
                    'keyword' => $kw, 'count' => $cnt,
                    'percentage' => $pct, 'saturated' => $pct > 25,
                ];
            }

            // Trend
            $trend = [];
            foreach ($allSubs as $sub) {
                if (!empty($sub->date_submitted)) {
                    $m = substr($sub->date_submitted, 0, 7);
                    $trend[$m] = ($trend[$m] ?? 0) + 1;
                }
            }
            ksort($trend);
            $trendData = [];
            foreach ($trend as $m => $cnt) {
                $trendData[] = ['month' => $m, 'count' => $cnt];
            }

            // Pending
            $pending      = $authorDao->getPending($contextId);
            $pendingCount = count($pending);

            // Last sync
            $lastSync    = $syncDao ? $syncDao->getLastSync($contextId) : null;
            $lastSyncStr = ($lastSync && !empty($lastSync->started_at)) ? $lastSync->started_at : null;

            EditorialAnalyticsPlugin::log("[{$ep}] OK subs={$totalSubs} countries=" . count($countries));

            // Repeat authors
            $freqMap = $authorDao->getAuthorFrequency($contextId);
            $repeatAuthors = [];
            foreach ($freqMap as $key => $cnt) {
                if ($cnt <= 1) continue;
                $parts = explode('||', $key, 2);
                $repeatAuthors[] = [
                    'name'  => $parts[0] ?? 'Unknown',
                    'email' => $parts[1] ?? '',
                    'count' => $cnt,
                ];
            }
            usort($repeatAuthors, function($a, $b) { return $b['count'] - $a['count']; });
            $repeatAuthors = array_slice($repeatAuthors, 0, 30);

            $this->jsonResponse([
                'summary' => [
                    'total_submissions'      => $totalSubs,
                    'total_authors'          => $summary['total_authors'],
                    'distinct_countries'     => $summary['total_countries'],
                    'distinct_institutions'  => $summary['total_institutions'],
                    'avg_h_index'            => $hIndex['avg_h_index'] ?? null,
                    'pending_disambiguation' => $pendingCount,
                ],
                'credibility'  => $credibility,
                'geography'    => [
                    'countries'       => $countries,
                    'diversity_index' => round($shannonIndex, 2),
                ],
                'keywords'     => $keywords,
                'institutions' => $institutions,
                'trend'        => $trendData,
                'repeat_authors' => $repeatAuthors,
                'last_sync'    => $lastSyncStr,

            ]);
        } catch (\Throwable $e) {
            $this->jsonError('dashboardData failed', $ep, $e);
        }
    }

    /* ================================================================
       AJAX: Submissions List
       ================================================================ */

    public function submissionsData($args, $request)
    {
        $ep = 'submissionsData';
        try {
            if (!$this->tablesExist()) {
                $this->jsonResponse(['submissions' => [], 'page' => 1, 'pages' => 1, 'total' => 0,
                    '_debug' => 'Tables not found']);
                return;
            }

            $contextId = $request->getContext()->getId();
            $page      = max(1, (int) ($request->getUserVar('page') ?: 1));
            $perPage   = max(1, (int) ($request->getUserVar('per_page') ?: 20));
            $search    = $request->getUserVar('search') ?: null;
            $status    = $request->getUserVar('status') ?: null;

            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');

            $total = $subDao->countByContext($contextId, $search, $status);
            $subs  = $subDao->getByContext($contextId, $perPage, ($page - 1) * $perPage, $search, $status);

            $result = [];
            foreach ($subs as $sub) {
                $authors = $authorDao->getBySubmission($contextId, $sub->ojs_submission_id);
                $cSet = [];
                $pCnt = 0;
                foreach ($authors as $a) {
                    if (!empty($a->parsed_country_code)) $cSet[$a->parsed_country_code] = true;
                    if ($a->openalex_match_status === 'pending') $pCnt++;
                }
                $result[] = [
                    'ojs_submission_id' => $sub->ojs_submission_id,
                    'title'             => $sub->title,
                    'date_submitted'    => $sub->date_submitted,
                    'status'            => $sub->ojs_status,
                    'section_name'      => $sub->section_name,
                    'author_count'      => count($authors),
                    'country_count'     => count($cSet),
                    'pending_count'     => $pCnt,
                ];
            }

            $this->jsonResponse([
                'submissions' => $result,
                'page'        => $page,
                'pages'       => max(1, (int) ceil($total / $perPage)),
                'total'       => $total,
            ]);
        } catch (\Throwable $e) {
            $this->jsonError('submissionsData failed', $ep, $e);
        }
    }

    /* ================================================================
       AJAX: Submission Detail
       ================================================================ */

    public function submissionDetail($args, $request)
    {
        $ep = 'submissionDetail';
        try {
            $contextId = $request->getContext()->getId();
            $ojsSubId  = (int) ($request->getUserVar('ojs_submission_id')
                ?: ($request->getUserVar('id') ?: ($args[0] ?? 0)));

            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');

            $sub     = $subDao->getByOjsId($contextId, $ojsSubId);
            $authors = $authorDao->getBySubmission($contextId, $ojsSubId);

            $this->jsonResponse(['submission' => $sub, 'authors' => $authors]);
        } catch (\Throwable $e) {
            $this->jsonError('submissionDetail failed', $ep, $e);
        }
    }

    /* ================================================================
       AJAX: Per-submission panel (workflow integration)
       ================================================================ */

    public function submissionPanel($args, $request)
    {
        $ep = 'submissionPanel';
        EditorialAnalyticsPlugin::log("[{$ep}] Called");

        try {
            $contextId = $request->getContext()->getId();
            $ojsSubId  = (int) ($request->getUserVar('submissionId') ?: ($args[0] ?? 0));

            if ($ojsSubId <= 0) {
                $this->jsonError('Missing submissionId parameter', $ep, null, 400);
                return;
            }

            EditorialAnalyticsPlugin::log("[{$ep}] subId={$ojsSubId} ctx={$contextId}");

            if (!$this->tablesExist()) {
                $this->jsonError(
                    'Plugin tables not found. Disable & re-enable the plugin.', $ep, null, 500
                );
                return;
            }

            $plugin    = $this->getPlugin();
            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');

            // Always re-read OJS author data so name / affiliation
            // edits are reflected immediately.
            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $manager = new SyncManager($contextId, $email ?: null);
            $manager->refreshSubmission($ojsSubId);

            $sub = $subDao->getByOjsId($contextId, $ojsSubId);
            $needsSync = false; // refreshSubmission always runs

            $authors = $authorDao->getBySubmission($contextId, $ojsSubId);

            $cSet = [];
            $iSet = [];
            $totalH = 0;
            $hCnt = 0;
            $pCnt = 0;
            foreach ($authors as $a) {
                if (!empty($a->parsed_country_code))
                    $cSet[$a->parsed_country_code] = $a->parsed_country_name ?? $a->parsed_country_code;
                if (!empty($a->parsed_institution)) {
                    $instKey = !empty($a->ror_id) ? $a->ror_id : $a->parsed_institution;
                    $iSet[$instKey] = ($iSet[$instKey] ?? 0) + 1;
                }
                if ($a->h_index !== null) { $totalH += $a->h_index; $hCnt++; }
                if ($a->openalex_match_status === 'pending') $pCnt++;
            }

            EditorialAnalyticsPlugin::log("[{$ep}] OK authors=" . count($authors) . " pending={$pCnt}");

            // Submission keywords (OJS)
            $ojsSub = Repo::submission()->get((int)$ojsSubId);
            $subKeywords = [];
            if ($ojsSub) {
                $pub = $ojsSub->getCurrentPublication();
                if ($pub) {
                    $rawKw = $pub->getData('keywords');
                    if (is_array($rawKw)) {
                        foreach ($rawKw as $val) {
                            if (is_array($val)) { $subKeywords = array_merge($subKeywords, $val); }
                            elseif (is_string($val)) { $subKeywords[] = $val; }
                        }
                    }
                }
            }

            // Author frequency (how many submissions each author has in this journal)
            $freqMap = $authorDao->getAuthorFrequency($contextId);
            $authorFreqById = [];
            foreach ($authors as $a) {
                $key = ($a->full_name ?? '') . '||' . ($a->email ?? '');
                $authorFreqById[$a->ojs_author_id] = $freqMap[$key] ?? 1;
            }

            // Top repeat authors
            $topRepeat = array_filter($freqMap, function($c) { return $c > 1; });
            arsort($topRepeat);
            $topRepeat = array_slice($topRepeat, 0, 20, true);

            $statsArr = [
                'author_count'      => count($authors),
                'country_count'     => count($cSet),
                'countries'         => $cSet,
                'institution_count' => count($iSet),
                'institutions'      => $iSet,
                'avg_h_index'       => $hCnt > 0 ? round($totalH / $hCnt, 1) : null,
                'pending_count'     => $pCnt,
            ];

            // Compute advisory flags
            $flags = $this->computeAdvisoryFlags(
                $contextId, $authors, $statsArr, $authorFreqById, $subKeywords, $sub, $authorDao, $subDao
            );

            $this->jsonResponse([
                'submission' => $sub,
                'authors'    => $authors,
                'was_synced' => $needsSync,
                'submission_keywords' => array_values(array_unique($subKeywords)),
                'author_frequency'    => $authorFreqById,
                'top_repeat_authors'  => $topRepeat,
                'stats'      => $statsArr,
                'advisory_flags' => $flags,
            ]);
        } catch (\Throwable $e) {
            $this->jsonError('submissionPanel failed', $ep, $e);
        }
    }

    /**
     * Compute advisory flags for a submission based on journal-wide data.
     * Returns an array of flags, each with type (positive|caution), category, message, and detail.
     */
    private function computeAdvisoryFlags(
        int $contextId, array $authors, array $stats,
        array $authorFreqById, array $subKeywords,
        $sub, $authorDao, $subDao
    ): array {
        $flags = [];

        // ── Journal-wide aggregates ──
        $journalCountries   = $authorDao->getDistinctCountries($contextId);
        $journalInstitutions = $authorDao->getDistinctInstitutions($contextId);
        $journalSummary     = $authorDao->getSummary($contextId);
        $journalHIndex      = $authorDao->getHIndexDistribution($contextId);
        $totalJournalAuthors = (int) ($journalSummary['total_authors'] ?? 0);
        $totalJournalSubs    = $subDao->countByContext($contextId);
        $journalAvgH         = $journalHIndex['avg_h_index'] ?? 0;

        // Build lookup maps
        $countryMap = []; // code => count
        foreach ($journalCountries as $c) {
            $countryMap[$c->parsed_country_code] = (int) $c->author_count;
        }
        $instMap = []; // canonical_key => count
        $instNames = []; // canonical_key => display_name
        foreach ($journalInstitutions as $inst) {
            $key = !empty($inst->ror_id) ? $inst->ror_id : $inst->parsed_institution;
            $instMap[$key] = (int) $inst->author_count;
            $instNames[$key] = $inst->parsed_institution;
        }

        // ── Submission-level data ──
        $subCountries   = []; // code => [count, name]
        $subInstitutions = []; // canonical_key => count
        $subInstNames    = []; // canonical_key => display_name
        $subOrcidCount  = 0;
        $subMatchedCount = 0;
        $subHSum = 0; $subHCnt = 0;
        $subCiteSum = 0; $subCiteCnt = 0;

        foreach ($authors as $a) {
            $cc = $a->parsed_country_code ?? null;
            if ($cc) {
                if (!isset($subCountries[$cc])) $subCountries[$cc] = [0, $a->parsed_country_name ?? $cc];
                $subCountries[$cc][0]++;
            }
            $inst = $a->parsed_institution ?? null;
            if ($inst) {
                $instKey = !empty($a->ror_id) ? $a->ror_id : $inst;
                $subInstitutions[$instKey] = ($subInstitutions[$instKey] ?? 0) + 1;
                if (!isset($subInstNames[$instKey])) $subInstNames[$instKey] = $inst;
            }
            if (!empty($a->orcid)) $subOrcidCount++;
            if (in_array($a->openalex_match_status, ['auto', 'confirmed'])) $subMatchedCount++;
            if ($a->h_index !== null) { $subHSum += (int) $a->h_index; $subHCnt++; }
            if ($a->cited_by_count !== null) { $subCiteSum += (int) $a->cited_by_count; $subCiteCnt++; }
        }

        $authorCount = count($authors);

        // ── 1. GEOGRAPHIC FLAGS ──

        // Positive: new countries
        foreach ($subCountries as $cc => [$cnt, $name]) {
            if (!isset($countryMap[$cc]) || $countryMap[$cc] === 0) {
                $flags[] = [
                    'type' => 'positive', 'category' => 'geography',
                    'icon' => 'globe',
                    'message' => "Adds new country: {$name}",
                    'detail' => ['country_code' => $cc, 'country_name' => $name],
                ];
            }
        }

        // Caution: country concentration
        foreach ($subCountries as $cc => [$cnt, $name]) {
            $currentCount = $countryMap[$cc] ?? 0;
            $newTotal = $totalJournalAuthors + $authorCount;
            $newCount = $currentCount + $cnt;
            $pct = $newTotal > 0 ? round($newCount / $newTotal * 100, 1) : 0;
            $currentPct = $totalJournalAuthors > 0 ? round($currentCount / $totalJournalAuthors * 100, 1) : 0;
            if ($pct > 25) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'geography',
                    'icon' => 'alert',
                    'message' => "{$name} is at {$currentPct}% of journal authors ({$currentCount}/{$totalJournalAuthors}) — this adds {$cnt} more",
                    'detail' => ['country_code' => $cc, 'current_pct' => $currentPct, 'projected_pct' => $pct, 'adding' => $cnt],
                ];
            }
        }

        // Caution: all authors from same country
        if ($authorCount > 1 && count($subCountries) === 1) {
            $cc = array_key_first($subCountries);
            $name = $subCountries[$cc][1];
            $flags[] = [
                'type' => 'caution', 'category' => 'geography',
                'icon' => 'alert',
                'message' => "All {$authorCount} authors are from the same country ({$name})",
                'detail' => ['country_code' => $cc],
            ];
        }

        // ── 2. INSTITUTIONAL FLAGS ──

        // Positive: new institutions (matched by canonical key: ror_id or parsed_institution)
        foreach ($subInstitutions as $instKey => $cnt) {
            $displayName = $subInstNames[$instKey] ?? $instKey;
            if (!isset($instMap[$instKey]) || $instMap[$instKey] === 0) {
                $flags[] = [
                    'type' => 'positive', 'category' => 'institution',
                    'icon' => 'building',
                    'message' => "Adds new institution: {$displayName}",
                    'detail' => ['institution' => $displayName],
                ];
            }
        }

        // Caution: institution concentration
        foreach ($subInstitutions as $instKey => $cnt) {
            $displayName = $subInstNames[$instKey] ?? $instKey;
            $currentCount = $instMap[$instKey] ?? 0;
            $newTotal = $totalJournalAuthors + $authorCount;
            $newCount = $currentCount + $cnt;
            $pct = $newTotal > 0 ? round($newCount / $newTotal * 100, 1) : 0;
            $currentPct = $totalJournalAuthors > 0 ? round($currentCount / $totalJournalAuthors * 100, 1) : 0;
            if ($pct > 20) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'institution',
                    'icon' => 'alert',
                    'message' => "{$displayName} is at {$currentPct}% ({$currentCount}/{$totalJournalAuthors}) — this adds {$cnt} more",
                    'detail' => ['institution' => $displayName, 'current_pct' => $currentPct, 'projected_pct' => $pct, 'adding' => $cnt],
                ];
            }
        }

        // Caution: all authors same institution — include journal-wide concentration context
        if ($authorCount > 1 && count($subInstitutions) === 1) {
            $instKey = array_key_first($subInstitutions);
            $displayName = $subInstNames[$instKey] ?? $instKey;
            $currentCount = $instMap[$instKey] ?? 0;
            $newTotal = $totalJournalAuthors + $authorCount;
            $newCount = $currentCount + $authorCount;
            $currentPct = $totalJournalAuthors > 0 ? round($currentCount / $totalJournalAuthors * 100, 1) : 0;
            $projectedPct = $newTotal > 0 ? round($newCount / $newTotal * 100, 1) : 0;

            if ($currentCount > 0) {
                $msg = "All {$authorCount} authors are from {$displayName} — currently at {$currentPct}% ({$currentCount}/{$totalJournalAuthors}), accepting would raise it to {$projectedPct}%";
            } else {
                $msg = "All {$authorCount} authors are from the same institution ({$displayName}) — new to this journal";
            }
            $flags[] = [
                'type' => 'caution', 'category' => 'institution',
                'icon' => 'alert',
                'message' => $msg,
                'detail' => [
                    'institution' => $displayName,
                    'current_count' => $currentCount,
                    'current_pct' => $currentPct,
                    'projected_pct' => $projectedPct,
                    'adding' => $authorCount,
                ],
            ];
        }

        // ── 3. AUTHOR CREDIBILITY FLAGS ──

        // Positive: high h-index authors
        foreach ($authors as $a) {
            if ($a->h_index !== null && (int) $a->h_index > 10 && $journalAvgH > 0 && (int) $a->h_index > $journalAvgH * 1.5) {
                $name = trim(($a->given_name ?? '') . ' ' . ($a->family_name ?? $a->full_name ?? ''));
                $flags[] = [
                    'type' => 'positive', 'category' => 'author',
                    'icon' => 'star',
                    'message' => "{$name} has h-index " . (int) $a->h_index . " (journal avg: {$journalAvgH})",
                    'detail' => ['h_index' => (int) $a->h_index, 'journal_avg' => $journalAvgH],
                ];
            }
        }

        // Positive: high citation author
        foreach ($authors as $a) {
            if ($a->cited_by_count !== null && (int) $a->cited_by_count >= 500) {
                $name = trim(($a->given_name ?? '') . ' ' . ($a->family_name ?? $a->full_name ?? ''));
                $flags[] = [
                    'type' => 'positive', 'category' => 'author',
                    'icon' => 'citation',
                    'message' => "{$name} has " . number_format((int) $a->cited_by_count) . " citations",
                    'detail' => ['cited_by_count' => (int) $a->cited_by_count],
                ];
            }
        }

        // Caution: submission avg h-index below journal average
        if ($subHCnt > 0 && $journalAvgH > 0) {
            $subAvgH = round($subHSum / $subHCnt, 1);
            if ($subAvgH < $journalAvgH * 0.5) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'author',
                    'icon' => 'alert',
                    'message' => "Submission avg h-index ({$subAvgH}) is well below journal average ({$journalAvgH})",
                    'detail' => ['sub_avg' => $subAvgH, 'journal_avg' => $journalAvgH],
                ];
            }
        }

        // Caution: unmatched authors
        $unmatchedCount = $authorCount - $subMatchedCount;
        if ($unmatchedCount > 0 && $authorCount > 0) {
            if ($unmatchedCount === $authorCount) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'author',
                    'icon' => 'alert',
                    'message' => "None of the {$authorCount} authors have a verified OpenAlex profile",
                    'detail' => ['unmatched' => $unmatchedCount, 'total' => $authorCount],
                ];
            } elseif ($unmatchedCount > $authorCount / 2) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'author',
                    'icon' => 'alert',
                    'message' => "{$unmatchedCount} of {$authorCount} authors have no verified OpenAlex profile",
                    'detail' => ['unmatched' => $unmatchedCount, 'total' => $authorCount],
                ];
            }
        }

        // ── 4. ORCID FLAGS ──
        if ($authorCount > 0) {
            if ($subOrcidCount === $authorCount) {
                $flags[] = [
                    'type' => 'positive', 'category' => 'orcid',
                    'icon' => 'orcid',
                    'message' => "All {$authorCount} authors have ORCID",
                    'detail' => ['with_orcid' => $subOrcidCount, 'total' => $authorCount],
                ];
            } else {
                $missing = $authorCount - $subOrcidCount;
                $flags[] = [
                    'type' => 'caution', 'category' => 'orcid',
                    'icon' => 'alert',
                    'message' => "{$missing} of {$authorCount} authors have no ORCID",
                    'detail' => ['missing' => $missing, 'total' => $authorCount],
                ];
            }
        }

        // ── 5. REPEAT AUTHOR FLAGS ──
        foreach ($authors as $a) {
            $aid = $a->ojs_author_id ?? 0;
            $freq = $authorFreqById[$aid] ?? $authorFreqById[(string)$aid] ?? 1;
            if ($freq > 1 && $totalJournalSubs > 0) {
                $pct = round($freq / $totalJournalSubs * 100, 1);
                $name = trim(($a->given_name ?? '') . ' ' . ($a->family_name ?? $a->full_name ?? ''));
                if ($pct >= 10) {
                    $flags[] = [
                        'type' => 'caution', 'category' => 'repeat',
                        'icon' => 'alert',
                        'message' => "{$name} appears in {$freq} of {$totalJournalSubs} submissions ({$pct}%)",
                        'detail' => ['author' => $name, 'frequency' => $freq, 'total_subs' => $totalJournalSubs, 'pct' => $pct],
                    ];
                } elseif ($freq >= 3) {
                    $flags[] = [
                        'type' => 'caution', 'category' => 'repeat',
                        'icon' => 'info',
                        'message' => "{$name} has appeared in {$freq} submissions previously",
                        'detail' => ['author' => $name, 'frequency' => $freq],
                    ];
                }
            }
        }

        // Positive: new authors (first submission)
        $newAuthorCount = 0;
        foreach ($authors as $a) {
            $aid = $a->ojs_author_id ?? 0;
            $freq = $authorFreqById[$aid] ?? $authorFreqById[(string)$aid] ?? 1;
            if ($freq <= 1) $newAuthorCount++;
        }
        if ($newAuthorCount > 0 && $newAuthorCount === $authorCount) {
            $flags[] = [
                'type' => 'positive', 'category' => 'repeat',
                'icon' => 'new',
                'message' => "All {$authorCount} authors are new to this journal",
                'detail' => ['new_authors' => $newAuthorCount],
            ];
        } elseif ($newAuthorCount > 0) {
            $flags[] = [
                'type' => 'positive', 'category' => 'repeat',
                'icon' => 'new',
                'message' => "{$newAuthorCount} of {$authorCount} authors are new to this journal",
                'detail' => ['new_authors' => $newAuthorCount, 'total' => $authorCount],
            ];
        }

        // ── 6. KEYWORD FLAGS ──
        if (!empty($subKeywords)) {
            // Get journal keyword saturation
            $allSubs = $subDao->getByContext($contextId);
            $kwCounts = [];
            $kwTotalSubs = count($allSubs);
            foreach ($allSubs as $s) {
                $rawKws = json_decode($s->keywords ?? '[]', true) ?: [];
                $flatKws = [];
                foreach ($rawKws as $val) {
                    if (is_array($val)) $flatKws = array_merge($flatKws, $val);
                    else $flatKws[] = $val;
                }
                foreach ($flatKws as $kw) {
                    if (!is_string($kw)) continue;
                    $kw = mb_strtolower(trim($kw));
                    if ($kw) $kwCounts[$kw] = ($kwCounts[$kw] ?? 0) + 1;
                }
            }

            $saturatedOverlap = [];
            foreach ($subKeywords as $kw) {
                $lower = mb_strtolower(trim($kw));
                $cnt = $kwCounts[$lower] ?? 0;
                $pct = $kwTotalSubs > 0 ? round($cnt / $kwTotalSubs * 100, 1) : 0;
                if ($pct > 25) {
                    $saturatedOverlap[] = $kw;
                }
            }

            if (!empty($saturatedOverlap)) {
                $kwList = implode(', ', array_slice($saturatedOverlap, 0, 5));
                $flags[] = [
                    'type' => 'caution', 'category' => 'keywords',
                    'icon' => 'alert',
                    'message' => "Keywords overlap with saturated topics (>25%): {$kwList}",
                    'detail' => ['saturated_keywords' => $saturatedOverlap],
                ];
            }
        }

        // ── 7. ARTICLE TYPE / SECTION FLAGS ──
        if ($sub && !empty($sub->section_name)) {
            $sectionName = $sub->section_name;
            $sectionLower = mb_strtolower($sectionName);

            // Count section distribution journal-wide
            $allSubs = $allSubs ?? $subDao->getByContext($contextId);
            $sectionCounts = [];
            foreach ($allSubs as $s) {
                $sn = mb_strtolower($s->section_name ?? 'unknown');
                $sectionCounts[$sn] = ($sectionCounts[$sn] ?? 0) + 1;
            }
            $totalSections = array_sum($sectionCounts);
            $thisCount = $sectionCounts[$sectionLower] ?? 0;
            $thisPct = $totalSections > 0 ? round($thisCount / $totalSections * 100, 1) : 0;

            // Caution if a non-original section is overrepresented
            $nonOriginal = ['review', 'editorial', 'letter', 'case report', 'short communication', 'commentary', 'opinion', 'book review'];
            $isNonOriginal = false;
            foreach ($nonOriginal as $notype) {
                if (strpos($sectionLower, $notype) !== false) { $isNonOriginal = true; break; }
            }

            if ($isNonOriginal && $thisPct > 30) {
                $flags[] = [
                    'type' => 'caution', 'category' => 'section',
                    'icon' => 'alert',
                    'message' => "\"{$sectionName}\" articles are at {$thisPct}% of journal content ({$thisCount}/{$totalSections})",
                    'detail' => ['section' => $sectionName, 'pct' => $thisPct, 'count' => $thisCount],
                ];
            }
        }

        return $flags;
    }

    /* ================================================================
       AJAX: Sync
       ================================================================ */

    public function sync($args, $request)
    {
        $ep = 'sync';
        EditorialAnalyticsPlugin::log("[{$ep}] Called");

        try {
            if (!$this->tablesExist()) {
                $this->jsonError('Plugin tables not found. Disable & re-enable the plugin.', $ep, null, 500);
                return;
            }

            $contextId = $request->getContext()->getId();
            $plugin    = $this->getPlugin();
            $full      = (bool) $request->getUserVar('full');

            EditorialAnalyticsPlugin::log("[{$ep}] ctx={$contextId} full=" . ($full ? 'Y' : 'N'));

            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $user    = $request->getUser();
            $manager = new SyncManager($contextId, $email ?: null);
            $result  = $manager->run($full, $user ? $user->getId() : null);

            EditorialAnalyticsPlugin::log("[{$ep}] result=" . json_encode($result));
            $this->jsonResponse($result);
        } catch (\Throwable $e) {
            $this->jsonError('sync failed', $ep, $e);
        }
    }

    public function syncStatus($args, $request)
    {
        $ep = 'syncStatus';
        try {
            $contextId = $request->getContext()->getId();
            $plugin    = $this->getPlugin();
            $email     = $plugin->getSetting($contextId, 'openalexEmail');
            $manager   = new SyncManager($contextId, $email ?: null);
            $this->jsonResponse(['last_sync' => $manager->getLastSyncSummary()]);
        } catch (\Throwable $e) {
            $this->jsonError('syncStatus failed', $ep, $e);
        }
    }

    public function syncStart($args, $request)
    {
        $ep = 'syncStart';
        EditorialAnalyticsPlugin::log("[{$ep}] Called");
        try {
            if (!$this->tablesExist()) {
                $this->jsonError('Plugin tables not found.', $ep, null, 500);
                return;
            }
            $contextId = $request->getContext()->getId();
            $plugin    = $this->getPlugin();
            $full      = (bool) $request->getUserVar('full');
            $email     = $plugin->getSetting($contextId, 'openalexEmail');
            $user      = $request->getUser();
            $manager   = new SyncManager($contextId, $email ?: null);
            $result    = $manager->startChunkedSync($full, $user ? $user->getId() : null);
            EditorialAnalyticsPlugin::log("[{$ep}] result=" . json_encode($result));
            $this->jsonResponse($result);
        } catch (\Throwable $e) {
            $this->jsonError('syncStart failed', $ep, $e);
        }
    }

    public function syncChunk($args, $request)
    {
        $ep = 'syncChunk';
        try {
            if (!$this->tablesExist()) {
                $this->jsonError('Plugin tables not found.', $ep, null, 500);
                return;
            }
            $contextId = $request->getContext()->getId();
            $syncId    = (int) $request->getUserVar('sync_id');
            if ($syncId <= 0) {
                $this->jsonError('Missing sync_id', $ep, null, 400);
                return;
            }
            $plugin  = $this->getPlugin();
            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $manager = new SyncManager($contextId, $email ?: null);
            $result  = $manager->processChunk($syncId);
            $this->jsonResponse($result);
        } catch (\Throwable $e) {
            $this->jsonError('syncChunk failed', $ep, $e);
        }
    }

    public function exportPdf($args, $request)
    {
        $ep = 'exportPdf';
        try {
            if (!$this->tablesExist()) {
                echo '<h1>Plugin tables not found</h1>';
                return;
            }
            $contextId = $request->getContext()->getId();
            $context   = $request->getContext();
            $journalName = $context->getLocalizedName();

            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
            $syncDao   = DAORegistry::getDAO('SyncLogDAO');

            $totalSubs = $subDao->countByContext($contextId);
            $summary   = $authorDao->getSummary($contextId);
            $hIndex    = $authorDao->getHIndexDistribution($contextId);

            $rawCountries = $authorDao->getDistinctCountries($contextId);
            $rawInst      = $authorDao->getDistinctInstitutions($contextId);

            $allSubs   = $subDao->getByContext($contextId);
            $kwCounts  = [];
            foreach ($allSubs as $sub) {
                $rawKws = json_decode($sub->keywords ?? '[]', true) ?: [];
                foreach ($rawKws as $val) {
                    $flat = is_array($val) ? $val : [$val];
                    foreach ($flat as $kw) {
                        if (!is_string($kw)) continue;
                        $kw = mb_strtolower(trim($kw));
                        if ($kw) $kwCounts[$kw] = ($kwCounts[$kw] ?? 0) + 1;
                    }
                }
            }
            arsort($kwCounts);

            $freqMap = $authorDao->getAuthorFrequency($contextId);
            $repeatAuthors = [];
            foreach ($freqMap as $key => $cnt) {
                if ($cnt <= 1) continue;
                $parts = explode('||', $key, 2);
                $repeatAuthors[] = ['name' => $parts[0], 'email' => $parts[1] ?? '', 'count' => $cnt];
            }
            usort($repeatAuthors, function($a, $b) { return $b['count'] - $a['count']; });

            $lastSync = $syncDao ? $syncDao->getLastSync($contextId) : null;

            // Output print-friendly HTML
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Editorial Analytics — ' . htmlspecialchars($journalName) . '</title>';
            echo '<style>body{font-family:"Segoe UI",system-ui,sans-serif;max-width:900px;margin:0 auto;padding:20px;color:#1B2A4A}';
            echo 'h1{border-bottom:3px solid #B8860B;padding-bottom:8px}';
            echo '.kpi-row{display:flex;gap:12px;flex-wrap:wrap;margin:16px 0}.kpi{background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:12px 16px;text-align:center;min-width:120px}.kpi-val{font-size:1.5rem;font-weight:700;color:#1B2A4A}.kpi-lbl{font-size:.8rem;color:#6B7280}';
            echo 'table{width:100%;border-collapse:collapse;margin:12px 0}th,td{padding:6px 10px;border:1px solid #e2e8f0;text-align:left;font-size:.85rem}th{background:#1B2A4A;color:#fff}';
            echo '.kw-tag{display:inline-block;font-size:.75rem;padding:2px 8px;margin:2px;background:#eef2ff;border-radius:4px}';
            echo '.btn-print{background:#B8860B;color:#fff;border:none;padding:10px 24px;border-radius:6px;font-size:1rem;cursor:pointer;margin:12px 0}';
            echo '@media print{.btn-print{display:none}}</style></head><body>';

            echo '<button class="btn-print" onclick="window.print()">Print / Save as PDF</button>';
            echo '<h1>Editorial Analytics Report</h1>';
            echo '<p><strong>' . htmlspecialchars($journalName) . '</strong>';
            if ($lastSync) echo ' &mdash; Last sync: ' . htmlspecialchars($lastSync->started_at ?? '');
            echo '</p>';

            // KPIs
            echo '<div class="kpi-row">';
            echo '<div class="kpi"><div class="kpi-val">' . $totalSubs . '</div><div class="kpi-lbl">Submissions</div></div>';
            echo '<div class="kpi"><div class="kpi-val">' . ($summary['total_authors'] ?? 0) . '</div><div class="kpi-lbl">Authors</div></div>';
            echo '<div class="kpi"><div class="kpi-val">' . ($summary['total_countries'] ?? 0) . '</div><div class="kpi-lbl">Countries</div></div>';
            echo '<div class="kpi"><div class="kpi-val">' . ($summary['total_institutions'] ?? 0) . '</div><div class="kpi-lbl">Institutions</div></div>';
            $avgH = isset($hIndex['avg_h_index']) ? round($hIndex['avg_h_index'], 1) : '—';
            echo '<div class="kpi"><div class="kpi-val">' . $avgH . '</div><div class="kpi-lbl">Avg h-index</div></div>';
            echo '</div>';

            // Countries table
            echo '<h2>Geographic Distribution</h2><table><tr><th>Country</th><th>Authors</th></tr>';
            foreach ($rawCountries as $c) {
                echo '<tr><td>' . htmlspecialchars($c->parsed_country_name ?? $c->parsed_country_code) . '</td><td>' . $c->author_count . '</td></tr>';
            }
            echo '</table>';

            // Institutions table
            echo '<h2>Top Institutions</h2><table><tr><th>Institution</th><th>Authors</th></tr>';
            foreach (array_slice($rawInst, 0, 30) as $inst) {
                echo '<tr><td>' . htmlspecialchars($inst->parsed_institution) . '</td><td>' . $inst->author_count . '</td></tr>';
            }
            echo '</table>';

            // Keywords
            echo '<h2>Keywords</h2><div>';
            foreach (array_slice($kwCounts, 0, 30, true) as $kw => $cnt) {
                echo '<span class="kw-tag">' . htmlspecialchars($kw) . ' (' . $cnt . ')</span>';
            }
            echo '</div>';

            // Repeat authors
            if (!empty($repeatAuthors)) {
                echo '<h2>Repeat Authors</h2><table><tr><th>Author</th><th>Email</th><th>Submissions</th></tr>';
                foreach (array_slice($repeatAuthors, 0, 30) as $ra) {
                    echo '<tr><td>' . htmlspecialchars($ra['name']) . '</td><td>' . htmlspecialchars($ra['email']) . '</td><td>' . $ra['count'] . '</td></tr>';
                }
                echo '</table>';
            }

            echo '<p style="color:#6B7280;font-size:.75rem;margin-top:24px;text-align:center">Generated by Editorial Analytics Plugin v1.6.0</p>';
            echo '</body></html>';
        } catch (\Throwable $e) {
            echo '<h1>Error</h1><p>' . htmlspecialchars($e->getMessage()) . '</p>';
        }
    }

    /* ================================================================
       AJAX: Disambiguation
       ================================================================ */

    public function disambiguate($args, $request)
    {
        $ep = 'disambiguate';
        try {
            $contextId   = $request->getContext()->getId();
            $name        = $request->getUserVar('name') ?: '';
            $affiliation = $request->getUserVar('affiliation') ?: '';
            $orcid       = $request->getUserVar('orcid') ?: '';

            $plugin  = $this->getPlugin();
            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $client  = new \APP\plugins\generic\editorialAnalytics\classes\OpenAlexClient($email ?: null);
            $cands   = $client->searchAuthor($name, $affiliation, $orcid ?: null);

            $this->jsonResponse(['candidates' => $cands]);
        } catch (\Throwable $e) {
            $this->jsonError('disambiguate failed', $ep, $e);
        }
    }

    public function confirmMatch($args, $request)
    {
        $ep = 'confirmMatch';
        try {
            $contextId   = $request->getContext()->getId();
            $ojsAuthorId = (int) $request->getUserVar('ojs_author_id');
            $openalexId  = $request->getUserVar('openalex_id');

            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
            $authorDao->confirmMatch($contextId, $ojsAuthorId, $openalexId);

            // Fetch full OpenAlex profile and update all enrichment fields
            $plugin  = $this->getPlugin();
            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $manager = new SyncManager($contextId, $email ?: null);

            // Get raw affiliation from the existing record for ROR fallback
            $existing = DB::table('ea_enriched_authors')
                ->where('context_id', $contextId)
                ->where('ojs_author_id', $ojsAuthorId)
                ->first();
            $rawAff = $existing->raw_affiliation ?? null;

            $enrichData = $manager->enrichConfirmedAuthor($openalexId, $rawAff);
            if (!empty($enrichData)) {
                $authorDao->updateEnrichmentData($contextId, $ojsAuthorId, $enrichData);
            }

            $this->jsonResponse(['success' => true]);
        } catch (\Throwable $e) {
            $this->jsonError('confirmMatch failed', $ep, $e);
        }
    }

    public function rejectMatch($args, $request)
    {
        $ep = 'rejectMatch';
        try {
            $contextId   = $request->getContext()->getId();
            $ojsAuthorId = (int) $request->getUserVar('ojs_author_id');

            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
            $authorDao->rejectMatch($contextId, $ojsAuthorId);

            $this->jsonResponse(['success' => true]);
        } catch (\Throwable $e) {
            $this->jsonError('rejectMatch failed', $ep, $e);
        }
    }

    /* ================================================================
       AJAX: Re-search Author in OpenAlex
       ================================================================ */

    public function researchAuthor($args, $request)
    {
        $ep = 'researchAuthor';
        EditorialAnalyticsPlugin::log("[{$ep}] Called");

        try {
            $contextId     = $request->getContext()->getId();
            $ojsAuthorId   = (int) $request->getUserVar('ojs_author_id');
            $ojsSubmissionId = (int) $request->getUserVar('ojs_submission_id');

            if ($ojsAuthorId <= 0 || $ojsSubmissionId <= 0) {
                $this->jsonError('Missing ojs_author_id or ojs_submission_id', $ep, null, 400);
                return;
            }

            $plugin  = $this->getPlugin();
            $email   = $plugin->getSetting($contextId, 'openalexEmail');
            $manager = new SyncManager($contextId, $email ?: null);
            $result  = $manager->reEnrichAuthor($ojsAuthorId, $ojsSubmissionId);

            if (isset($result['error'])) {
                $this->jsonError($result['error'], $ep, null, 404);
                return;
            }

            EditorialAnalyticsPlugin::log("[{$ep}] OK author={$ojsAuthorId} status={$result['openalex_match_status']}");
            $this->jsonResponse(['success' => true, 'author' => $result]);
        } catch (\Throwable $e) {
            $this->jsonError('researchAuthor failed', $ep, $e);
        }
    }

    /* ================================================================
       CSV Export
       ================================================================ */

    public function exportCsv($args, $request)
    {
        try {
            $contextId = $request->getContext()->getId();
            $authorDao = DAORegistry::getDAO('EnrichedAuthorDAO');
            $subDao    = DAORegistry::getDAO('AnalyticsSubmissionDAO');

            $authors = $authorDao->getByContext($contextId);
            $subs    = $subDao->getByContext($contextId);

            $subMap = [];
            foreach ($subs as $s) {
                $subMap[$s->ojs_submission_id] = $s->title;
            }

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="editorial-analytics-export.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Submission ID', 'Submission Title', 'Author Name', 'ORCID',
                'Affiliation', 'Institution (Parsed)', 'Country Code', 'Country',
                'Institution Source', 'OpenAlex ID', 'Match Status', 'h-index',
                'Works', 'Citations', 'Confidence',
            ]);
            foreach ($authors as $a) {
                fputcsv($out, [
                    $a->ojs_submission_id, $subMap[$a->ojs_submission_id] ?? '',
                    $a->full_name, $a->orcid, $a->raw_affiliation,
                    $a->parsed_institution, $a->parsed_country_code, $a->parsed_country_name,
                    $a->institution_source, $a->openalex_author_id, $a->openalex_match_status,
                    $a->h_index, $a->works_count, $a->cited_by_count, $a->confidence_score,
                ]);
            }
            fclose($out);
            exit;
        } catch (\Throwable $e) {
            $this->jsonError('exportCsv failed', 'exportCsv', $e);
        }
    }
}
