<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2056 — the scheduled backup needs a record of its own runs.
 *
 * A scheduled backup that fails silently is worse than a manual one, so every
 * `backup:create` attempt writes one row here; the backup page reads the newest
 * row and the "two consecutive failures" notification counts the leading
 * failures. `activity_logs` was rejected as the store: its type filter is a
 * fixed list that does not know `backup`, and the rows are archived/pruned on a
 * schedule, so the streak counter would silently reset.
 *
 * Deliberately NOT in `TableRegistry`: this is scheduler state, not hospital
 * data, and a restore must never replace the run history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            // 'success' | 'failure'
            $table->string('status', 20);
            $table->text('message')->nullable();
            $table->string('archive')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
