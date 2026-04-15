<?php

namespace STS\Sprocket\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use STS\Sprocket\Enums\RunStatus;

class WorkflowRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'payload' => 'array',
            'output' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    // region Relations

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'current_step_id');
    }

    public function stepRuns(): HasMany
    {
        return $this->hasMany(WorkflowStepRun::class);
    }

    public function initiator(): MorphTo
    {
        return $this->morphTo();
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    // endregion

    // region Scopes

    public function scopeForTenant(Builder $query, int|Model|null $tenant = null): Builder
    {
        $tenantId = $tenant instanceof Model ? $tenant->getKey() : $tenant;

        return $query->where('tenant_id', $tenantId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [RunStatus::PENDING, RunStatus::RUNNING, RunStatus::SUSPENDED]);
    }

    // endregion

    // region Status helpers

    public function isPending(): bool
    {
        return $this->status === RunStatus::PENDING;
    }

    public function isRunning(): bool
    {
        return $this->status === RunStatus::RUNNING;
    }

    public function isSucceeded(): bool
    {
        return $this->status === RunStatus::SUCCEEDED;
    }

    public function isFailed(): bool
    {
        return $this->status === RunStatus::FAILED;
    }

    public function isSuspended(): bool
    {
        return $this->status === RunStatus::SUSPENDED;
    }

    // endregion

    // region State transitions

    public function markRunning(): self
    {
        $this->update([
            'status' => RunStatus::RUNNING,
            'started_at' => $this->started_at ?? now(),
        ]);

        return $this;
    }

    public function markSucceeded(): self
    {
        $this->update([
            'status' => RunStatus::SUCCEEDED,
            'completed_at' => now(),
        ]);

        return $this;
    }

    public function markFailed(string $reason): self
    {
        $this->update([
            'status' => RunStatus::FAILED,
            'completed_at' => now(),
            'failure_reason' => $reason,
        ]);

        return $this;
    }

    public function markSuspended(): self
    {
        $this->update(['status' => RunStatus::SUSPENDED]);

        return $this;
    }

    // endregion

    public function mergeOutput(array $data): self
    {
        $this->update([
            'output' => array_merge($this->output ?? [], $data),
        ]);

        return $this;
    }
}
