<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkflowRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'case_id' => $this->case_id,
            'run_uuid' => $this->run_uuid,
            'correlation_id' => $this->correlation_id,
            'run_type' => $this->run_type,
            'current_state' => $this->current_state,
            'draft_response' => $this->draft_response,
            'final_response' => $this->final_response,
            'estimated_tokens' => $this->estimated_tokens,
            'reserved_tokens' => $this->reserved_tokens,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'steps' => $this->whenLoaded('steps', fn () => $this->steps->map(fn ($step) => [
                'id' => $step->id,
                'step_type' => $step->step_type,
                'name' => $step->name,
                'status' => $step->status,
                'output' => $step->output,
                'error_message' => $step->error_message,
                'retry_count' => $step->retry_count,
                'duration_ms' => $step->duration_ms,
                'created_at' => $step->created_at?->toIso8601String(),
            ])),
            'approvals' => $this->whenLoaded('approvals', fn () => $this->approvals->map(fn ($approval) => [
                'id' => $approval->id,
                'officer_id' => $approval->officer_id,
                'decision' => $approval->decision,
                'approved_content' => $approval->approved_content,
                'review_comment' => $approval->review_comment,
                'created_at' => $approval->created_at?->toIso8601String(),
            ])),
        ];
    }
}
