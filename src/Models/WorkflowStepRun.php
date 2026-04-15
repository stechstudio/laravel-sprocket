<?php

namespace STS\Sprocket\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use STS\Sprocket\Enums\StepRunStatus;

class WorkflowStepRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => StepRunStatus::class,
            'attempts' => 'integer',
            'input' => 'array',
            'output' => 'array',
            'wait_conditions' => 'array',
            'poll_interval' => 'integer',
            'next_poll_at' => 'datetime',
            'timeout_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    // region Relations

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'workflow_step_id');
    }

    // endregion

    // region Scopes

    public function scopeSuspended(Builder $query): Builder
    {
        return $query->where('status', StepRunStatus::SUSPENDED);
    }

    public function scopeWaitingForEvent(Builder $query, string $event): Builder
    {
        return $query->suspended()->where('wait_event', $event);
    }

    public function scopeDueForPolling(Builder $query): Builder
    {
        return $query->suspended()
            ->whereNotNull('poll_handler')
            ->where(function (Builder $q) {
                $q->whereNull('next_poll_at')
                    ->orWhere('next_poll_at', '<=', now());
            });
    }

    public function scopeTimedOut(Builder $query): Builder
    {
        return $query->suspended()
            ->whereNotNull('timeout_at')
            ->where('timeout_at', '<=', now());
    }

    // endregion

    // region Status helpers

    public function isPending(): bool
    {
        return $this->status === StepRunStatus::PENDING;
    }

    public function isRunning(): bool
    {
        return $this->status === StepRunStatus::RUNNING;
    }

    public function isSucceeded(): bool
    {
        return $this->status === StepRunStatus::SUCCEEDED;
    }

    public function isFailed(): bool
    {
        return $this->status === StepRunStatus::FAILED;
    }

    public function isSuspended(): bool
    {
        return $this->status === StepRunStatus::SUSPENDED;
    }

    public function isSkipped(): bool
    {
        return $this->status === StepRunStatus::SKIPPED;
    }

    // endregion

    // region State transitions

    public function markRunning(): self
    {
        $this->update([
            'status' => StepRunStatus::RUNNING,
            'started_at' => $this->started_at ?? now(),
            'attempts' => $this->attempts + 1,
        ]);

        return $this;
    }

    public function markSucceeded(array $output = []): self
    {
        $this->update([
            'status' => StepRunStatus::SUCCEEDED,
            'output' => $output ?: null,
            'completed_at' => now(),
        ]);

        return $this;
    }

    public function markFailed(string $error): self
    {
        $this->update([
            'status' => StepRunStatus::FAILED,
            'error' => $error,
            'completed_at' => now(),
        ]);

        return $this;
    }

    public function markSuspended(
        ?string $waitEvent = null,
        ?array $waitConditions = null,
        ?string $pollHandler = null,
        ?int $pollInterval = null,
        ?\DateTimeInterface $timeoutAt = null,
        ?string $timeoutHandler = null,
    ): self {
        $this->update(array_filter([
            'status' => StepRunStatus::SUSPENDED,
            'wait_event' => $waitEvent,
            'wait_conditions' => $waitConditions,
            'poll_handler' => $pollHandler,
            'poll_interval' => $pollInterval,
            'next_poll_at' => $pollInterval ? now()->addSeconds($pollInterval) : null,
            'timeout_at' => $timeoutAt,
            'timeout_handler' => $timeoutHandler,
        ], fn ($v) => $v !== null));

        return $this;
    }

    public function markSkipped(): self
    {
        $this->update([
            'status' => StepRunStatus::SKIPPED,
            'completed_at' => now(),
        ]);

        return $this;
    }

    // endregion

    public function applySuspensionFromStep(): void
    {
        $step = $this->step;

        if ($step->hasSuspensionConfig()) {
            $this->markSuspended(
                waitEvent: $step->wait_event,
                waitConditions: $step->wait_conditions,
                pollHandler: $step->poll_handler,
                pollInterval: $step->poll_interval,
                timeoutAt: $step->timeout ? now()->addSeconds($step->timeout) : null,
                timeoutHandler: $step->timeout_handler,
            );
        }
    }
}
