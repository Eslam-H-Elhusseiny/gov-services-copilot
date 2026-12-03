<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowTokenUsage extends Model
{
    use HasFactory;

    protected $table = 'workflow_token_usages';

    protected $fillable = [
        'user_id',
        'user_budget_id',
        'workflow_run_id',
        'step',
        'provider',
        'model',
        'attempt_number',
        'estimated_input_tokens',
        'reserved_tokens',
        'actual_input_tokens',
        'actual_output_tokens',
        'actual_total_tokens',
        'status',
    ];

    protected $casts = [
        'attempt_number' => 'integer',
        'estimated_input_tokens' => 'integer',
        'reserved_tokens' => 'integer',
        'actual_input_tokens' => 'integer',
        'actual_output_tokens' => 'integer',
        'actual_total_tokens' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(UserBudget::class, 'user_budget_id');
    }

    public function workflowRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }

    public function scopeReserved($query)
    {
        return $query->where('status', 'reserved');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeReleased($query)
    {
        return $query->where('status', 'released');
    }

    public function scopeUnknown($query)
    {
        return $query->where('status', 'unknown');
    }
}
