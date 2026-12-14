<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_deduplication_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_extraction_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('event_index');
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_key', 64)->nullable();
            $table->longText('prompt')->nullable();
            $table->json('identity')->nullable();
            $table->string('deduplication_key', 64)->nullable()->index();
            $table->string('decision', 20);
            $table->timestamp('created_at');
            $table->unique(['event_extraction_batch_id', 'event_index'], 'event_dedup_audit_batch_index_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_deduplication_audits');
    }
};
