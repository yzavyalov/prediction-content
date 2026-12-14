<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'source_discovery_strategies',
            function (Blueprint $table): void {
                $table->string('role', 20)
                    ->default('unknown')
                    ->after('configuration');

                $table->json('research_evidence')
                    ->nullable()
                    ->after('role');

                $table->json('verification_results')
                    ->nullable()
                    ->after('research_evidence');
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'source_discovery_strategies',
            function (Blueprint $table): void {
                $table->dropColumn([
                    'role',
                    'research_evidence',
                    'verification_results',
                ]);
            }
        );
    }
};
