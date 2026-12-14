<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_discovery_strategies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->text('url');
            $table->char('strategy_key', 64);
            $table->json('configuration');
            $table->string('status', 30)->default('pending');
            $table->string('origin', 20);
            $table->unsignedInteger('priority')->default(50);
            $table->unsignedBigInteger('success_count')->default(0);
            $table->unsignedBigInteger('failure_count')->default(0);
            $table->unsignedBigInteger('articles_found_count')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['source_id', 'strategy_key'], 'source_strategy_key_unique');
            $table->index(['source_id', 'status', 'priority'], 'source_strategy_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_discovery_strategies');
    }
};
