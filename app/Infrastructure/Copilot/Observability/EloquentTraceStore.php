<?php

namespace App\Infrastructure\Copilot\Observability;

use App\Application\Copilot\Observability\TraceStore;
use App\Domain\Copilot\Observability\TraceRecord;
use App\Models\LlmCall;
use App\Models\ModelPricing;
use Illuminate\Support\Facades\Log;

/**
 * Persists one llm_calls row per provider invocation using the existing schema.
 * Requires a workflow run (NOT NULL) and matching model pricing (NOT NULL FK);
 * when either is unavailable the record is skipped (never fabricated).
 */
final class EloquentTraceStore implements TraceStore
{
    public function record(TraceRecord $record): void
    {
        if ($record->workflowRunId === null || $record->userId === null || $record->userId <= 0) {
            return;
        }

        $callDate = now()->toDateString();

        $pricing = ModelPricing::query()
            ->where('provider', $record->provider)
            ->where('model', $record->model)
            ->where('effective_from', '<=', $callDate)
            ->where(function ($query) use ($callDate): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $callDate);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($pricing === null) {
            // No price effective on the call date: do not select a future price.
            // The llm_calls schema requires a model_pricing FK (NOT NULL), so the
            // call cannot be recorded without fabricating pricing; skip it.
            Log::warning('llm_calls record skipped: no effective model pricing', [
                'provider' => $record->provider,
                'model' => $record->model,
                'call_date' => $callDate,
            ]);

            return;
        }

        $cost = null;

        if ($record->inputTokens !== null && $record->outputTokens !== null) {
            $cost = round(
                ($record->inputTokens * (float) $pricing->input_price_per_1k
                    + $record->outputTokens * (float) $pricing->output_price_per_1k) / 1000,
                6,
            );
        }

        LlmCall::create([
            'workflow_run_id' => $record->workflowRunId,
            'user_id' => $record->userId,
            'agent' => $record->agent,
            'provider' => $record->provider,
            'model' => $record->model,
            'input_tokens' => $record->inputTokens,
            'output_tokens' => $record->outputTokens,
            'input_price_per_1k' => $pricing->input_price_per_1k,
            'output_price_per_1k' => $pricing->output_price_per_1k,
            'currency' => $pricing->currency,
            'model_pricing_id' => $pricing->id,
            'cost' => $cost,
            'duration_ms' => $record->durationMs,
            'status' => $record->status,
            'error_message' => $record->errorMessage,
            'created_at' => now(),
        ]);
    }
}
