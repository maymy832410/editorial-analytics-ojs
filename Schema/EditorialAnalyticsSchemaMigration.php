<?php

/**
 * @file plugins/generic/editorialAnalytics/Schema/EditorialAnalyticsSchemaMigration.php
 *
 * @brief Database schema for editorial analytics tables.
 */

namespace APP\plugins\generic\editorialAnalytics\Schema;

use APP\plugins\generic\editorialAnalytics\EditorialAnalyticsPlugin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EditorialAnalyticsSchemaMigration extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {

            // ── Cached OJS submissions ───────────────────────
            if (!Schema::hasTable('ea_submissions')) {
                EditorialAnalyticsPlugin::log('Creating table ea_submissions');
                Schema::create('ea_submissions', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->bigInteger('context_id');
                    $table->bigInteger('ojs_submission_id');
                    $table->integer('ojs_status')->default(1);
                    $table->text('title')->nullable();
                    $table->longText('abstract')->nullable();
                    $table->text('keywords')->nullable();
                    $table->string('section_name', 255)->nullable();
                    $table->string('locale', 10)->default('en');
                    $table->dateTime('date_submitted')->nullable();
                    $table->dateTime('date_last_activity')->nullable();
                    $table->longText('authors_json')->nullable();
                    $table->longText('raw_json')->nullable();
                    $table->dateTime('synced_at')->nullable();

                    $table->unique(['context_id', 'ojs_submission_id'], 'ea_sub_ctx_ojs');
                    $table->index('ojs_status', 'ea_sub_status');
                    $table->index('date_submitted', 'ea_sub_date');
                });
            }

            // ── Enriched author profiles ─────────────────────
            if (!Schema::hasTable('ea_enriched_authors')) {
                EditorialAnalyticsPlugin::log('Creating table ea_enriched_authors');
                Schema::create('ea_enriched_authors', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->bigInteger('context_id');
                    $table->bigInteger('ojs_submission_id');
                    $table->bigInteger('ojs_author_id')->nullable();
                    $table->string('given_name', 255)->nullable();
                    $table->string('family_name', 255)->nullable();
                    $table->string('full_name', 500)->nullable();
                    $table->string('email', 255)->nullable();
                    $table->string('orcid', 50)->nullable();
                    $table->text('raw_affiliation')->nullable();
                    $table->string('parsed_institution', 500)->nullable();
                    $table->string('parsed_country_code', 2)->nullable();
                    $table->string('parsed_country_name', 100)->nullable();
                    $table->string('institution_source', 20)->default('unknown');
                    $table->string('ror_id', 255)->nullable();
                    $table->string('openalex_author_id', 255)->nullable();
                    $table->string('openalex_match_status', 20)->default('not_searched');
                    $table->decimal('confidence_score', 3, 2)->nullable();
                    $table->integer('h_index')->nullable();
                    $table->integer('works_count')->nullable();
                    $table->integer('cited_by_count')->nullable();
                    $table->longText('openalex_concepts_json')->nullable();
                    $table->longText('openalex_keywords_json')->nullable();
                    $table->dateTime('enriched_at')->nullable();
                    $table->dateTime('created_at')->nullable();

                    $table->index('ojs_submission_id', 'ea_auth_sub');
                    $table->index('ojs_author_id', 'ea_auth_ojs');
                    $table->index('parsed_country_code', 'ea_auth_country');
                    $table->index('orcid', 'ea_auth_orcid');
                });
            }

            // ── Author ↔ OpenAlex mapping ────────────────────
            if (!Schema::hasTable('ea_author_openalex_map')) {
                EditorialAnalyticsPlugin::log('Creating table ea_author_openalex_map');
                Schema::create('ea_author_openalex_map', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->bigInteger('context_id');
                    $table->bigInteger('ojs_author_id');
                    $table->string('ojs_author_name', 500)->default('');
                    $table->text('ojs_affiliation')->nullable();
                    $table->string('ojs_orcid', 50)->nullable();
                    $table->string('openalex_id', 255)->nullable();
                    $table->string('openalex_name', 500)->nullable();
                    $table->string('match_status', 20)->default('pending');
                    $table->decimal('confidence_score', 3, 2)->nullable();
                    $table->bigInteger('matched_by_user')->nullable();
                    $table->dateTime('matched_at')->nullable();
                    $table->dateTime('created_at')->nullable();

                    $table->unique(['context_id', 'ojs_author_id'], 'ea_map_ctx_auth');
                    $table->index('openalex_id', 'ea_map_openalex');
                    $table->index('match_status', 'ea_map_status');
                });
            }

            // ── Sync log ─────────────────────────────────────
            if (!Schema::hasTable('ea_sync_log')) {
                EditorialAnalyticsPlugin::log('Creating table ea_sync_log');
                Schema::create('ea_sync_log', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->bigInteger('context_id');
                    $table->string('sync_type', 10)->default('delta');
                    $table->integer('submissions_fetched')->default(0);
                    $table->integer('authors_enriched')->default(0);
                    $table->integer('authors_pending')->default(0);
                    $table->dateTime('started_at');
                    $table->dateTime('completed_at')->nullable();
                    $table->string('status', 20)->default('running');
                    $table->text('error_message')->nullable();
                    $table->integer('sync_offset')->default(0);
                    $table->bigInteger('triggered_by')->nullable();

                    $table->index('context_id', 'ea_sync_ctx');
                    $table->index('status', 'ea_sync_status');
                });
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            EditorialAnalyticsPlugin::log('Dropping editorial analytics tables');
            Schema::dropIfExists('ea_sync_log');
            Schema::dropIfExists('ea_author_openalex_map');
            Schema::dropIfExists('ea_enriched_authors');
            Schema::dropIfExists('ea_submissions');
        });
    }
}
