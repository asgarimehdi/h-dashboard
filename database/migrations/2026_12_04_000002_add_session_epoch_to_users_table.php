<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2112 — a per-user session epoch, bumped when a `user_units`
 * membership is removed, so every existing session of that user can be
 * rejected by middleware on its next request.
 *
 * A durable column (not a cache counter) because the check must survive a
 * cache flush and must behave the same on every session driver: the session
 * stores no owner index on redis/file, so deleting "the sessions of user N"
 * is not possible there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('session_epoch')->default(0)->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('session_epoch');
        });
    }
};
