<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/SyncLogDAO.php
 *
 * @brief DAO for sync log entries.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use Illuminate\Support\Facades\DB;
use PKP\db\DAO;

class SyncLogDAO extends DAO
{
    /**
     * Start a new sync log entry.
     */
    public function logStart(int $contextId, string $syncType, ?int $userId): int
    {
        return DB::table('ea_sync_log')->insertGetId([
            'context_id'          => $contextId,
            'sync_type'           => $syncType,
            'started_at'          => date('Y-m-d H:i:s'),
            'status'              => 'running',
            'triggered_by'        => $userId,
            'submissions_fetched' => 0,
            'sync_offset'         => 0,
        ]);
    }

    /**
     * Complete a sync log entry.
     */
    public function logFinish(int $logId, int $fetched, int $enriched, int $pending, ?string $error = null): void
    {
        DB::table('ea_sync_log')
            ->where('id', $logId)
            ->update([
                'submissions_fetched' => $fetched,
                'authors_enriched'    => $enriched,
                'authors_pending'     => $pending,
                'completed_at'        => date('Y-m-d H:i:s'),
                'status'              => $error ? 'failed' : 'completed',
                'error_message'       => $error,
            ]);
    }

    /**
     * Update sync progress (for chunked sync).
     */
    public function updateProgress(int $logId, int $fetched, int $enriched, int $pending, int $offset): void
    {
        DB::table('ea_sync_log')
            ->where('id', $logId)
            ->update([
                'submissions_fetched' => $fetched,
                'authors_enriched'    => $enriched,
                'authors_pending'     => $pending,
                'sync_offset'         => $offset,
            ]);
    }

    /**
     * Get the latest sync entry for a context.
     */
    public function getLastSync(int $contextId): ?object
    {
        return DB::table('ea_sync_log')
            ->where('context_id', $contextId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Get the currently running sync for a context (if any).
     */
    public function getRunningSync(int $contextId): ?object
    {
        return DB::table('ea_sync_log')
            ->where('context_id', $contextId)
            ->where('status', 'running')
            ->orderByDesc('id')
            ->first();
    }
}
