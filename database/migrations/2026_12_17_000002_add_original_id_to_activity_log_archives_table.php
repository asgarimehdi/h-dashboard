<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #2345: a lost/expired archive lock let a second `data:archive` run insert a
 * duplicate archive row for the same `activity_logs` row. `original_id` points
 * back at the source row and its unique index makes an `insertOrIgnore`
 * idempotent. Legacy rows keep a NULL (PostgreSQL allows multiple NULLs in a
 * unique index), so no backfill or downtime is needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_log_archives', function (Blueprint $table) {
            $table->unsignedBigInteger('original_id')->nullable();
            $table->unique('original_id', 'activity_log_archives_original_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('activity_log_archives', function (Blueprint $table) {
            $table->dropUnique('activity_log_archives_original_id_unique');
            $table->dropColumn('original_id');
        });
    }
};
