<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discovery_source_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discovery_run_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30)->default('pending');
            $table->json('diagnostics')->nullable();
            $table->json('result')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique('discovery_run_id');
            $table->index(['status', 'updated_at'], 'source_analysis_recovery_index');
        });
        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->string('adaptive_stage', 30)->nullable();
            $table->json('crawl_diagnostics')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->dropColumn(['adaptive_stage', 'crawl_diagnostics']);
        });
        Schema::dropIfExists('discovery_source_analyses');
    }
};
