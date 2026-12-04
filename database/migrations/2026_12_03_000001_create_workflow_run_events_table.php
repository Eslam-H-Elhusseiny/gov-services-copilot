<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_run_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('type', 64);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['workflow_run_id', 'sequence']);
            $table->index(['workflow_run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_run_events');
    }
};
