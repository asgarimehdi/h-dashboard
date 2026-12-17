<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2333 — scheduler heartbeat evidence.
 *
 * Every `ops:check` run (scheduled every five minutes) updates one row here.
 * Operators and the command itself can tell from `last_run_at` whether the
 * Laravel scheduler is alive, instead of inferring it from stale backups.
 *
 * Deliberately NOT in `TableRegistry`: scheduler state is not hospital data
 * and a restore must not replace the heartbeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduler_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->string('task', 100)->unique();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 20)->nullable();
            $table->unsignedInteger('alerts_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_heartbeats');
    }
};
