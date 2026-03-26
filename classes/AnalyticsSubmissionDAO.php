<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/AnalyticsSubmissionDAO.php
 *
 * @brief DAO for cached OJS submissions.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

use Illuminate\Support\Facades\DB;
use PKP\db\DAO;

class AnalyticsSubmissionDAO extends DAO
{
    /**
     * Insert or update a cached submission.
     */
    public function upsert(int $contextId, array $data): void
    {
        $existing = DB::table('ea_submissions')
            ->where('context_id', $contextId)
            ->where('ojs_submission_id', $data['ojs_submission_id'])
            ->first();

        $row = [
            'context_id'         => $contextId,
            'ojs_submission_id'  => $data['ojs_submission_id'],
            'ojs_status'         => $data['ojs_status'] ?? 1,
            'title'              => $data['title'] ?? null,
            'abstract'           => $data['abstract'] ?? null,
            'keywords'           => is_array($data['keywords'] ?? null) ? json_encode($data['keywords']) : ($data['keywords'] ?? null),
            'section_name'       => $data['section_name'] ?? null,
            'locale'             => $data['locale'] ?? 'en',
            'date_submitted'     => $data['date_submitted'] ?? null,
            'date_last_activity' => $data['date_last_activity'] ?? null,
            'authors_json'       => is_array($data['authors_json'] ?? null) ? json_encode($data['authors_json']) : ($data['authors_json'] ?? null),
            'raw_json'           => is_array($data['raw_json'] ?? null) ? json_encode($data['raw_json']) : ($data['raw_json'] ?? null),
            'synced_at'          => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            DB::table('ea_submissions')
                ->where('id', $existing->id)
                ->update($row);
        } else {
            DB::table('ea_submissions')->insert($row);
        }
    }

    /**
     * Get all submissions for a context.
     */
    public function getByContext(int $contextId, int $limit = 1000, int $offset = 0, ?string $search = null, ?string $status = null): array
    {
        $query = DB::table('ea_submissions')
            ->where('context_id', $contextId)
            ->orderByDesc('date_submitted');

        if ($search) {
            $query->where('title', 'LIKE', '%' . $search . '%');
        }

        if ($status && $status !== 'all') {
            $query->where('ojs_status', $status);
        }

        return $query->offset($offset)->limit($limit)->get()->toArray();
    }

    /**
     * Count submissions for a context.
     */
    public function countByContext(int $contextId, ?string $search = null, ?string $status = null): int
    {
        $query = DB::table('ea_submissions')->where('context_id', $contextId);

        if ($search) {
            $query->where('title', 'LIKE', '%' . $search . '%');
        }

        if ($status && $status !== 'all') {
            $query->where('ojs_status', $status);
        }

        return $query->count();
    }

    /**
     * Get a single submission by OJS ID.
     */
    public function getByOjsId(int $contextId, int $ojsSubmissionId): ?object
    {
        return DB::table('ea_submissions')
            ->where('context_id', $contextId)
            ->where('ojs_submission_id', $ojsSubmissionId)
            ->first();
    }

    /**
     * Get last sync timestamp.
     */
    public function getLastSyncDate(int $contextId): ?string
    {
        $row = DB::table('ea_submissions')
            ->where('context_id', $contextId)
            ->orderByDesc('synced_at')
            ->first();

        return $row ? $row->synced_at : null;
    }
}
