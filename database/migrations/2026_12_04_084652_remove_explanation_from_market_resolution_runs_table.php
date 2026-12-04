<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_resolution_runs', function (Blueprint $table) {
            $table->dropColumn('explanation');
        });
    }

    public function down(): void
    {
        Schema::table('market_resolution_runs', function (Blueprint $table) {
            $table->text('explanation')
                ->nullable()
                ->after('winning_outcome_id');
        });
    }
};
