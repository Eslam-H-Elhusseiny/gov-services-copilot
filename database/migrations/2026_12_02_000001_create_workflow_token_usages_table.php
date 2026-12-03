<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workflow_token_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('CASCADE');
            $table->foreignId('user_budget_id')->nullable()->constrained('user_budgets')->onDelete('CASCADE');
            $table->foreignId('workflow_run_id')->nullable()->constrained('workflow_runs')->onDelete('CASCADE');
            $table->string('step')->nullable();
            $table->string('provider');
            $table->string('model');
            $table->unsignedInteger('attempt_number')->default(1);
            $table->unsignedInteger('estimated_input_tokens')->default(0);
            $table->unsignedInteger('reserved_tokens')->default(0);
            $table->unsignedInteger('actual_input_tokens')->nullable();
            $table->unsignedInteger('actual_output_tokens')->nullable();
            $table->unsignedInteger('actual_total_tokens')->nullable();
            $table->enum('status', ['reserved', 'completed', 'released', 'unknown'])->default('reserved');
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_budget_id']);
            $table->index(['workflow_run_id']);
            $table->index(['provider', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workflow_token_usages');
    }
};
