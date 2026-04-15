<?php

namespace STS\Sprocket\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'run_if' => 'array',
            'wait_conditions' => 'array',
            'poll_interval' => 'integer',
            'timeout' => 'integer',
            'config' => 'array',
        ];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function stepRuns(): HasMany
    {
        return $this->hasMany(WorkflowStepRun::class);
    }

    public function hasSuspensionConfig(): bool
    {
        return $this->wait_event !== null || $this->poll_handler !== null;
    }
}
