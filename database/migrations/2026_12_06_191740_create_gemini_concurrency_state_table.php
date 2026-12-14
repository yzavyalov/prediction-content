<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gemini_concurrency_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();

            $table->unsignedInteger('effective_limit')
                ->default(10);

            $table->boolean('is_paused')
                ->default(false);

            $table->timestamp('paused_until')
                ->nullable();

            $table->string('pause_reason', 100)
                ->nullable();

            $table->unsignedInteger('consecutive_errors')
                ->default(0);

            $table->unsignedInteger('consecutive_successes')
                ->default(0);

            $table->unsignedSmallInteger('last_http_status')
                ->nullable();

            $table->timestamp('last_error_at')
                ->nullable();

            $table->timestamp('last_success_at')
                ->nullable();

            $table->timestamp('last_limit_changed_at')
                ->nullable();

            $table->timestamps();
        });

        DB::table('gemini_concurrency_state')->insert([
            'id' => 1,
            'effective_limit' => max(
                1,
                (int) config('services.gemini.concurrency.total', 10)
            ),
            'is_paused' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('gemini_concurrency_state');
    }
};
