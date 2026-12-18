<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: the legacy job keeps working against this schema, so the fix can roll out
 * (and roll back) without a coordinated deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('upstream_id')->nullable()->after('username');
            $table->string('name')->nullable()->after('upstream_id');
            $table->string('avatar_url', 2048)->nullable()->after('name');
            $table->text('about')->nullable()->after('avatar_url');
            $table->unsignedBigInteger('revision')->nullable()->after('likes');
            $table->timestamp('next_refresh_at')->useCurrent()->after('raw');
            $table->timestamp('queued_at')->nullable()->after('next_refresh_at');
            $table->string('claim_token', 64)->nullable()->unique()->after('queued_at');
            $table->timestamp('last_attempted_at')->nullable()->after('claim_token');
            $table->timestamp('last_failed_at')->nullable()->after('last_refreshed_at');
            $table->string('last_failure_reason')->nullable()->after('last_failed_at');
            $table->string('last_failure_message', 500)->nullable()->after('last_failure_reason');
            $table->unsignedSmallInteger('consecutive_failures')->default(0)->after('last_failure_message');

            $table->index(['account_id', 'next_refresh_at']);
            $table->index('next_refresh_at');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            // MySQL dropped the foreign key's own account_id index when the composite one covered it;
            // the key needs an index of its own before the composite one can go.
            $table->index('account_id');
            $table->dropIndex(['account_id', 'next_refresh_at']);
            $table->dropIndex(['next_refresh_at']);
            $table->dropUnique(['claim_token']);
            $table->dropColumn([
                'upstream_id', 'name', 'avatar_url', 'about', 'revision', 'next_refresh_at', 'queued_at', 'claim_token',
                'last_attempted_at', 'last_failed_at', 'last_failure_reason', 'last_failure_message', 'consecutive_failures',
            ]);
        });
    }
};
