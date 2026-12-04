<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_resolution_runs', function (Blueprint $table) {
            $table->id();

            // Incoming request from wrangle.win.
            $table->uuid('request_id')->unique();

            $table->unsignedBigInteger('remote_market_id');

            $table->text('question');
            $table->text('description')->nullable();
            $table->json('outcomes');

            // Resolution processing.
            // pending, processing, waiting, resolved, unresolved, failed
            $table->string('status', 30)->default('pending');

            $table->unsignedInteger('attempts')->default(0);

            // Gemini asynchronous processing.
            $table->string('gemini_interaction_id')->nullable();
            $table->string('gemini_stage', 32)->nullable();

            $table->timestamp('gemini_started_at')->nullable();
            $table->timestamp('gemini_last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();

            $table->json('gemini_response')->nullable();

            // Gemini token usage.
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);

            // Resolution result.
            $table->unsignedBigInteger('winning_outcome_id')->nullable();

            $table->text('explanation')->nullable();
            $table->json('sources')->nullable();

            // Processing errors and timestamps.
            $table->text('error_message')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            // Callback delivery to wrangle.win.
            // pending, sending, delivered, failed
            $table->string('callback_status', 30)->default('pending');

            $table->unsignedInteger('callback_attempts')->default(0);
            $table->unsignedSmallInteger('callback_http_status')->nullable();

            $table->text('callback_error_message')->nullable();

            $table->timestamp('callback_last_attempted_at')->nullable();
            $table->timestamp('callback_next_attempt_at')->nullable();
            $table->timestamp('callback_sent_at')->nullable();

            $table->timestamps();

            // Market resolution history.
            $table->index(
                ['remote_market_id', 'status'],
                'mrr_market_status_idx'
            );

            // Pending resolution processing.
            $table->index(
                ['status', 'created_at'],
                'mrr_processing_idx'
            );

            // Gemini polling and recovery.
            $table->index(
                ['status', 'next_check_at'],
                'mrr_polling_idx'
            );

            $table->index(
                'gemini_interaction_id',
                'mrr_gemini_interaction_idx'
            );

            // Callback delivery and recovery.
            $table->index(
                ['callback_status', 'callback_next_attempt_at'],
                'mrr_callback_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_resolution_runs');
    }
};
