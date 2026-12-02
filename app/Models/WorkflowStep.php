<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowStep extends Model
{
    use HasFactory;

    public $timestamps = false;

    public const TYPE_AGENT = 'agent';

    public const TYPE_TOOL = 'tool';

    public const TYPE_STATE = 'state';

    protected $table = 'workflow_steps';

    protected $fillable = [
        'workflow_run_id',
        'step_type',
        'name',
        'input',
        'output',
        'status',
        'error_message',
        'retry_count',
        'started_at',
        'completed_at',
        'duration_ms',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function workflowRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }
}
