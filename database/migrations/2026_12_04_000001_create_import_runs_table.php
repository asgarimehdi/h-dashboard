<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2108 — a durable record of a committed import run.
 *
 * `Excel::import()` commits the whole sheet before the job can publish its
 * result. If the worker dies in that window, the queue retries the
 * one-attempt job and calls `failed()` while the rows are already committed,
 * so the browser used to be told the import failed. The volatile Redis result
 * cannot answer "did this run commit?", so each confirmed run writes one row
 * here *inside the sheet transaction* (see
 * `AbstractImportPipeline::collection()`). Its existence is then proof that
 * the rows committed.
 *
 * `committed_at` is stamped inside the transaction; `published_at` is stamped
 * after `ImportStatus::publish()` (or after `failed()` republishes the stored
 * result). `imports:prune-sheets` deletes rows older than 30 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            // The per-dispatch token the browser polls with.
            $table->string('token')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // hardware | persons | units
            $table->string('entity', 20);
            $table->string('path');
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->json('error_messages')->nullable();
            $table->timestamp('committed_at');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index('committed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
    }
};
