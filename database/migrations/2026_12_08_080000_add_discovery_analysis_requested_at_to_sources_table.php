<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('sources', function (Blueprint $table) { $table->timestamp('discovery_analysis_requested_at')->nullable(); }); }
    public function down(): void { Schema::table('sources', function (Blueprint $table) { $table->dropColumn('discovery_analysis_requested_at'); }); }
};
