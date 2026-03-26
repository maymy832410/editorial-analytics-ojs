<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/SyncTask.php
 *
 * @brief Scheduled task for automatic journal-wide sync.
 *
 * Runs via OJS acron plugin (simulated cron) or real server crontab:
 *   php lib/pkp/tools/runScheduledTasks.php \
 *       plugins/generic/editorialAnalytics/scheduledTasks.xml
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use APP\core\Application;
use PKP\plugins\PluginRegistry;
use PKP\scheduledTask\ScheduledTask;

class SyncTask extends ScheduledTask
{
    /**
     * @copydoc ScheduledTask::getName()
     */
    public function getName(): string
    {
        return 'Editorial Analytics — Full Sync';
    }

    /**
     * @copydoc ScheduledTask::executeActions()
     */
    protected function executeActions(): bool
    {
        $plugin = PluginRegistry::getPlugin('generic', 'editorialanalyticsplugin');
        if (!$plugin || !$plugin->getEnabled()) {
            $this->addExecutionLogEntry('Plugin not enabled — skipping sync.');
            return true;
        }

        // Run for every journal/context where the plugin is enabled
        $contextDao = Application::getContextDAO();
        $contexts = $contextDao->getAll(true)->toIterator();

        foreach ($contexts as $context) {
            $contextId = $context->getId();

            if (!$plugin->getEnabled($contextId)) {
                continue;
            }

            $this->addExecutionLogEntry("Starting sync for context #{$contextId}");

            try {
                $email   = $plugin->getSetting($contextId, 'openalexEmail');
                $manager = new SyncManager($contextId, $email ?: null);
                $result  = $manager->run(true, null);

                if ($result['success'] ?? false) {
                    $this->addExecutionLogEntry(
                        "Context #{$contextId}: synced {$result['synced']} submissions, "
                        . "enriched {$result['enriched']} authors, "
                        . "{$result['pending']} pending ({$result['duration']}s)"
                    );
                } else {
                    $this->addExecutionLogEntry(
                        "Context #{$contextId}: sync failed — " . ($result['error'] ?? 'unknown')
                    );
                }
            } catch (\Throwable $e) {
                $this->addExecutionLogEntry(
                    "Context #{$contextId}: EXCEPTION — " . $e->getMessage()
                );
            }
        }

        return true;
    }
}
