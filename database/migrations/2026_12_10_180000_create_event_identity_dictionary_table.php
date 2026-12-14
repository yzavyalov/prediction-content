<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('event_identity_dictionary', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('value', 500);
            $table->unsignedBigInteger('usage_count')->default(0);
            $table->timestamps();
            $table->unique(['type', 'value']);
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique(['deduplication_key']);
            $table->index('deduplication_key');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('events')->whereNotNull('deduplication_key')->groupBy('deduplication_key')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new \RuntimeException('Cannot restore unique event keys while repeated keys exist.');
        }
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['deduplication_key']);
            $table->unique('deduplication_key');
        });
        Schema::dropIfExists('event_identity_dictionary');
    }
};
