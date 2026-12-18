<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per upstream HTTP call. Queue releases that never reach the upstream do not write a row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->uuid('job_uuid')->nullable()->index();
            $table->unsignedInteger('job_attempt');
            $table->string('workload_run')->nullable()->index();
            $table->string('outcome')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at', 3);
            $table->timestamp('finished_at', 3)->nullable();

            $table->index(['account_id', 'started_at']);
            $table->index(['profile_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_refresh_attempts');
    }
};
