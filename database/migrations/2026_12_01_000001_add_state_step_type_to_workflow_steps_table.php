<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow the `state` step type so workflow state transitions are inspectable.
     */
    public function up(): void
    {
        Schema::table('workflow_steps', function (Blueprint $table): void {
            $table->enum('step_type', ['agent', 'tool', 'state'])->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rollback is blocked while `state` rows exist so workflow history is not
     * silently truncated or rewritten by narrowing the enum.
     */
    public function down(): void
    {
        if (DB::table('workflow_steps')->where('step_type', 'state')->exists()) {
            throw new RuntimeException(
                'Cannot roll back: workflow_steps rows with step_type=state exist. '
                .'Rollback is blocked to protect workflow history; resolve those rows first.'
            );
        }

        Schema::table('workflow_steps', function (Blueprint $table): void {
            $table->enum('step_type', ['agent', 'tool'])->change();
        });
    }
};
