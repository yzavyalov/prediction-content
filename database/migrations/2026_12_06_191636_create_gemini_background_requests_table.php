<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gemini_background_requests', function (Blueprint $table) {
            $table->id();

            $table->string('request_type', 30);
            $table->unsignedBigInteger('owner_id');
            $table->string('stage', 50);

            $table->string('model', 100);
            $table->string('request_key', 64)->unique();

            $table->string('interaction_id', 255)
                ->nullable()
                ->unique();

            $table->string('status', 30)
                ->default('pending');
            $table->uuid('reservation_token')->nullable();

            $table->unsignedInteger('network_attempts')
                ->default(0);

            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            $table->unsignedBigInteger('input_tokens')
                ->default(0);

            $table->unsignedBigInteger('output_tokens')
                ->default(0);

            $table->unsignedBigInteger('total_tokens')
                ->default(0);

            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->index(['request_type', 'owner_id']);
            $table->index(['request_type', 'status']);
            $table->index(['status', 'next_check_at']);
            $table->index(['status', 'reserved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gemini_background_requests');
    }
};
