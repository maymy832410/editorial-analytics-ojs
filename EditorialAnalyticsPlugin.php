<?php

/**
 * @file plugins/generic/editorialAnalytics/EditorialAnalyticsPlugin.php
 *
 * @brief Main plugin class for OpenAlex-powered editorial analytics.
 *
 * v2.0.1 — Collapsible ribbon UI, bubble-cloud keywords, donut institutions,
 * leaderboard repeat authors, sync bug fixes. Injects via TemplateManager::display
 * hook with addJavaScript/addStyleSheet using 'backend' context.
 *
 * @copyright Copyright (c) 2026 Peers Publishing
 * @author Mohanad G. Yaseen
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3.0
 */

namespace APP\plugins\generic\editorialAnalytics;

use APP\core\Application;
use APP\plugins\generic\editorialAnalytics\classes\EnrichedAuthorDAO;
use APP\plugins\generic\editorialAnalytics\classes\AnalyticsSubmissionDAO;
use APP\plugins\generic\editorialAnalytics\classes\SyncLogDAO;
use APP\plugins\generic\editorialAnalytics\controllers\grid\form\AnalyticsSettingsForm;
use APP\template\TemplateManager;
use PKP\config\Config;
use PKP\core\JSONMessage;
use PKP\db\DAORegistry;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as SchemaFacade;

class EditorialAnalyticsPlugin extends GenericPlugin
{
    /**
     * @copydoc Plugin::register()
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success) {
            return false;
        }

        if (Application::isUnderMaintenance()) {
            return true;
        }

        if ($this->getEnabled($mainContextId)) {
            self::log('Registering EditorialAnalyticsPlugin v2.0.3 for context ' . (string) $mainContextId);

            // DAO registration
            DAORegistry::registerDAO('AnalyticsSubmissionDAO', new AnalyticsSubmissionDAO());
            DAORegistry::registerDAO('EnrichedAuthorDAO', new EnrichedAuthorDAO());
            DAORegistry::registerDAO('SyncLogDAO', new SyncLogDAO());

            // Auto-migrate: add sync_offset column if missing (for upgrades from <1.5.0)
            $this->ensureSyncOffsetColumn();

            // Hooks
            Hook::add('LoadHandler', [$this, 'setupPageHandler']);
            Hook::add('Template::Workflow::Publication', [$this, 'addWorkflowTab']);
            Hook::add('Template::Workflow', [$this, 'addAuthorIntelTab']);
            Hook::add('TemplateManager::display', [$this, 'injectGlobalScript']);
            Hook::add('AcronPlugin::parseCronTab', [$this, 'callbackParseCronTab']);
        }

        return true;
    }

    /**
     * Load handler for the analytics pages.
     */
    public function setupPageHandler($hookName, $params)
    {
        $page = &$params[0];
        $op = &$params[1];
        $handler = &$params[3];

        if ($page === 'editorialAnalytics') {
            $allowedOps = [
                'index', 'dashboard', 'submissions', 'submissionDetail',
                'sync', 'syncStatus', 'disambiguate', 'confirmMatch',
                'rejectMatch', 'exportCsv', 'dashboardData', 'submissionsData',
                'submissionPanel', 'researchAuthor',
                'syncStart', 'syncChunk', 'exportPdf',
            ];
            if ($op && !in_array($op, $allowedOps, true)) {
                return false;
            }
            $handler = new EditorialAnalyticsHandler();
            return true;
        }

        return false;
    }

    /* ================================================================
     *  v1.9.0 – Script injection via TemplateManager::display
     * ================================================================
     *
     *  Hooks TemplateManager::display (fires for every page render including
     *  the Vue-driven submissions dashboard).  Uses addJavaScript() and
     *  addStyleSheet() with contexts => 'backend' so assets appear inside
     *  {load_script context="backend"} / {load_stylesheet context="backend"}
     *  in layouts/backend.tpl.
     *
     *  Page filtering is done server-side via getRequestedPage().
     * ================================================================ */

    /**
     * Hook: TemplateManager::display
     *
     * Registers the submissions panel JS + CSS on the submissions/dashboard pages.
     */
    public function injectGlobalScript(string $hookName, array $args): bool
    {
        $templateMgr = $args[0];

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return false;
        }

        // Inject on all backend pages (ribbon always visible)
        $page = $request->getRouter()->getRequestedPage($request);

        $router     = $request->getRouter();
        $baseUrl    = $request->getBaseUrl();
        $pluginPath = $baseUrl . '/' . $this->getPluginPath();

        // Build URL config for the JS
        $urls = [
            'dashboardDataUrl' => $router->url($request, null, 'editorialAnalytics', 'dashboardData'),
            'syncUrl'          => $router->url($request, null, 'editorialAnalytics', 'sync'),
            'syncStartUrl'     => $router->url($request, null, 'editorialAnalytics', 'syncStart'),
            'syncChunkUrl'     => $router->url($request, null, 'editorialAnalytics', 'syncChunk'),
            'exportUrl'        => $router->url($request, null, 'editorialAnalytics', 'exportCsv'),
            'exportPdfUrl'     => $router->url($request, null, 'editorialAnalytics', 'exportPdf'),
        ];

        // Inline config object
        $templateMgr->addJavaScript(
            'editorialAnalyticsConfig',
            'window.__eaSpCfg = ' . json_encode($urls, JSON_UNESCAPED_SLASHES) . ';',
            [
                'inline'   => true,
                'contexts' => 'backend',
                'priority' => TemplateManager::STYLE_SEQUENCE_NORMAL,
            ]
        );

        // Cache-bust with plugin version
        $cacheBust = '?eav=' . urlencode($this->getCurrentVersion()->getVersionString());

        // External panel JS
        $templateMgr->addJavaScript(
            'editorialAnalyticsPanel',
            $pluginPath . '/assets/js/submissionsPanel.js' . $cacheBust,
            [
                'contexts' => 'backend',
                'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
            ]
        );

        // External panel CSS
        $templateMgr->addStyleSheet(
            'editorialAnalyticsPanel',
            $pluginPath . '/assets/css/submissionsPanel.css' . $cacheBust,
            [
                'contexts' => 'backend',
                'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
            ]
        );

        // Author Intelligence tab CSS
        $templateMgr->addStyleSheet(
            'editorialAnalyticsAuthorIntel',
            $pluginPath . '/assets/css/author-intel.css' . $cacheBust,
            [
                'contexts' => 'backend',
                'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
            ]
        );

        self::log('[injectGlobalScript] Injected on page=' . $page . ' ctx=' . $context->getId());

        return false;
    }

    /**
     * Inject Author Analytics tab into the submission workflow Publication section.
     */
    public function addWorkflowTab($hookName, $args)
    {
        $templateMgr = $args[1];
        $output = &$args[2];

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) return false;

        $submission = $templateMgr->getTemplateVars('submission');
        if (!$submission) return false;

        $router = $request->getRouter();

        $templateMgr->assign([
            'eaBaseUrl'            => $request->getBaseUrl() . '/plugins/generic/editorialAnalytics',
            'eaSubmissionId'       => $submission->getId(),
            'eaPanelUrl'           => $router->url($request, null, 'editorialAnalytics', 'submissionPanel'),
            'eaConfirmMatchUrl'    => $router->url($request, null, 'editorialAnalytics', 'confirmMatch'),
            'eaRejectMatchUrl'     => $router->url($request, null, 'editorialAnalytics', 'rejectMatch'),
            'eaDisambiguateUrl'    => $router->url($request, null, 'editorialAnalytics', 'disambiguate'),
            'eaResearchAuthorUrl'  => $router->url($request, null, 'editorialAnalytics', 'researchAuthor'),
        ]);

        self::log('[addWorkflowTab] subId=' . $submission->getId() . ' ctx=' . $context->getId());

        $output .= $templateMgr->fetch($this->getTemplateResource('workflowTab.tpl'));
        return false;
    }

    /**
     * Inject Author Intelligence top-level tab into the submission workflow.
     */
    public function addAuthorIntelTab($hookName, $args)
    {
        $templateMgr = $args[1];
        $output = &$args[2];

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) return false;

        $submission = $templateMgr->getTemplateVars('submission');
        if (!$submission) return false;

        $router = $request->getRouter();

        $templateMgr->assign([
            'eaBaseUrl'            => $request->getBaseUrl() . '/plugins/generic/editorialAnalytics',
            'eaSubmissionId'       => $submission->getId(),
            'eaPanelUrl'           => $router->url($request, null, 'editorialAnalytics', 'submissionPanel'),
            'eaConfirmMatchUrl'    => $router->url($request, null, 'editorialAnalytics', 'confirmMatch'),
            'eaRejectMatchUrl'     => $router->url($request, null, 'editorialAnalytics', 'rejectMatch'),
            'eaDisambiguateUrl'    => $router->url($request, null, 'editorialAnalytics', 'disambiguate'),
            'eaResearchAuthorUrl'  => $router->url($request, null, 'editorialAnalytics', 'researchAuthor'),
        ]);

        self::log('[addAuthorIntelTab] subId=' . $submission->getId() . ' ctx=' . $context->getId());

        $output .= $templateMgr->fetch($this->getTemplateResource('workflowAuthorIntel.tpl'));
        return false;
    }

    /**
     * Register this plugin's scheduled tasks with the acron plugin.
     */
    public function callbackParseCronTab($hookName, $args)
    {
        if ($this->getEnabled()) {
            $taskFilesPath = &$args[0];
            $taskFilesPath[] = $this->getPluginPath() . '/scheduledTasks.xml';
        }
        return false;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.editorialAnalytics.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.editorialAnalytics.description');
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    public function getInstallMigration()
    {
        return new Schema\EditorialAnalyticsSchemaMigration();
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }
        $router = $request->getRouter();
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, [
                    'verb' => 'settings',
                    'plugin' => $this->getName(),
                    'category' => 'generic',
                ]),
                $this->getDisplayName()
            ),
            __('manager.plugins.settings'),
            null
        ));
        array_unshift($actions, new LinkAction(
            'about',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, [
                    'verb' => 'about',
                    'plugin' => $this->getName(),
                    'category' => 'generic',
                ]),
                __('plugins.generic.editorialAnalytics.about')
            ),
            __('plugins.generic.editorialAnalytics.about'),
            null
        ));
        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request)
    {
        switch ($request->getUserVar('verb')) {
            case 'about':
                $templateMgr = TemplateManager::getManager($request);
                $templateMgr->assign([
                    'pluginVersion' => $this->getCurrentVersion()->getVersionString(),
                    'currentYear'   => date('Y'),
                    'peersLogoUrl'  => $request->getBaseUrl() . '/plugins/generic/' . $this->getName() . '/assets/peers-logo.png',
                ]);
                return new JSONMessage(true, $templateMgr->fetch($this->getTemplateResource('about.tpl')));
            case 'settings':
                $contextId = $request->getContext()->getId();
                $form = new AnalyticsSettingsForm($this, $contextId);
                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }
                return new JSONMessage(true, $form->fetch($request));
        }
        return parent::manage($args, $request);
    }

    /**
     * Ensure sync_offset column exists in ea_sync_log (auto-migration for upgrades from <1.5.0).
     */
    private function ensureSyncOffsetColumn(): void
    {
        try {
            if (SchemaFacade::hasTable('ea_sync_log') && !SchemaFacade::hasColumn('ea_sync_log', 'sync_offset')) {
                DB::statement('ALTER TABLE ea_sync_log ADD COLUMN sync_offset INT DEFAULT 0');
                self::log('[ensureSyncOffsetColumn] Added sync_offset column to ea_sync_log');
            }
        } catch (\Throwable $e) {
            self::log('[ensureSyncOffsetColumn] Error: ' . $e->getMessage());
        }
    }

    /**
     * Simple plugin log helper — writes to files_dir/editorialAnalytics.log.
     */
    public static function log(string $message): void
    {
        $filesDir = Config::getVar('files', 'files_dir');
        $file = rtrim($filesDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'editorialAnalytics.log';
        $timestamp = date('Y-m-d H:i:s');
        error_log("{$timestamp} {$message}\n", 3, $file);
    }
}
