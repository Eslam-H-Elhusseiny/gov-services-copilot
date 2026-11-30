<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'processing', 'indexed', 'failed', 'archived'])
                ->default('pending')
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rollback is refused while archived versions exist so the archived state is
     * never silently coerced (MySQL would coerce to an empty string, SQLite's
     * check-constraint rebuild would fail) or resurrected into retrieval.
     */
    public function down(): void
    {
        if (DB::table('document_versions')->where('status', 'archived')->exists()) {
            throw new RuntimeException(
                'Cannot roll back: archived document versions exist. Resolve them before rolling back.'
            );
        }

        Schema::table('document_versions', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'processing', 'indexed', 'failed'])
                ->default('pending')
                ->change();
        });
    }
};
