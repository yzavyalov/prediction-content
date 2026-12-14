<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->index(
                'source_id',
                'discovery_runs_source_id_index'
            );
        });

        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->dropForeign(
                'discovery_runs_category_id_foreign'
            );

            $table->dropIndex(
                'discovery_runs_category_id_foreign'
            );

            $table->dropIndex(
                'discovery_runs_source_id_category_id_index'
            );

            $table->dropIndex(
                'discovery_runs_geo_type_geo_id_index'
            );
        });

        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->dropColumn([
                'category_id',
                'geo_type',
                'geo_id',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->foreignId('category_id')
                ->nullable()
                ->after('source_id')
                ->constrained('categories');

            $table->string('geo_type', 30)
                ->nullable()
                ->after('category_id');

            $table->unsignedBigInteger('geo_id')
                ->nullable()
                ->after('geo_type');

            $table->index(['source_id', 'category_id']);
            $table->index(['geo_type', 'geo_id']);
        });

        Schema::table('discovery_runs', function (Blueprint $table) {
            $table->dropIndex(
                'discovery_runs_source_id_index'
            );
        });
    }
};
