<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['country_id']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['country_id', 'event_at']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('country_id');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('country_id')
                ->nullable()
                ->after('category_id')
                ->constrained('countries')
                ->nullOnDelete();

            $table->index(['country_id', 'event_at']);
        });
    }
};
