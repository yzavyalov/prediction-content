<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_extraction_batches', function (Blueprint $table) {
            $table->id();

            $table->foreignId('discovery_run_id')
                ->constrained('discovery_runs')
                ->cascadeOnDelete();

            $table->unsignedInteger('batch_number');

            /*
            |--------------------------------------------------------------------------
            | Extraction
            |--------------------------------------------------------------------------
            */

            $table->string('status', 30)
                ->default('pending');

            $table->unsignedInteger('articles_count')
                ->default(0);

            $table->unsignedInteger('events_count')
                ->default(0);

            $table->unsignedBigInteger('input_tokens')
                ->default(0);

            $table->unsignedBigInteger('output_tokens')
                ->default(0);

            $table->unsignedBigInteger('total_tokens')
                ->default(0);

            $table->text('error_message')
                ->nullable();

            $table->timestamp('started_at')
                ->nullable();

            $table->timestamp('finished_at')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Deduplication
            |--------------------------------------------------------------------------
            */

            $table->string('deduplication_status', 30)
                ->default('pending');

            $table->unsignedInteger('deduplication_next_index')
                ->default(0);

            $table->unsignedInteger('deduplication_new_count')
                ->default(0);

            $table->unsignedInteger('deduplication_duplicate_count')
                ->default(0);

            $table->unsignedInteger('deduplication_failed_count')
                ->default(0);

            $table->unsignedBigInteger('deduplication_input_tokens')
                ->default(0);

            $table->unsignedBigInteger('deduplication_output_tokens')
                ->default(0);

            $table->unsignedBigInteger('deduplication_total_tokens')
                ->default(0);

            $table->text('deduplication_error_message')
                ->nullable();

            $table->timestamp('deduplication_started_at')
                ->nullable();

            $table->timestamp('deduplication_finished_at')
                ->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Unique constraints
            |--------------------------------------------------------------------------
            */

            $table->unique(
                ['discovery_run_id', 'batch_number'],
                'extraction_batches_run_number_unique'
            );

            $table->unique(
                ['discovery_run_id', 'id'],
                'extraction_batches_run_id_unique'
            );

            /*
            |--------------------------------------------------------------------------
            | Extraction indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['status', 'created_at'],
                'extraction_batches_status_created_index'
            );

            $table->index(
                ['discovery_run_id', 'status'],
                'extraction_batches_run_status_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Deduplication indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['status', 'deduplication_status', 'created_at'],
                'extraction_batches_dedup_status_index'
            );

            $table->index(
                ['discovery_run_id', 'deduplication_status'],
                'extraction_batches_run_dedup_index'
            );
        });

        Schema::table('discovery_run_articles', function (Blueprint $table) {
            $table->unsignedBigInteger('event_extraction_batch_id')
                ->nullable()
                ->after('source_article_id');

            $table->index(
                [
                    'discovery_run_id',
                    'event_extraction_batch_id',
                    'source_article_id',
                ],
                'discovery_articles_extraction_index'
            );

            $table->foreign(
                [
                    'discovery_run_id',
                    'event_extraction_batch_id',
                ],
                'discovery_articles_extraction_batch_fk'
            )
                ->references([
                    'discovery_run_id',
                    'id',
                ])
                ->on('event_extraction_batches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('discovery_run_articles', function (Blueprint $table) {
            $table->dropForeign(
                'discovery_articles_extraction_batch_fk'
            );

            $table->dropIndex(
                'discovery_articles_extraction_index'
            );

            $table->dropColumn(
                'event_extraction_batch_id'
            );
        });

        Schema::dropIfExists('event_extraction_batches');
    }
};
