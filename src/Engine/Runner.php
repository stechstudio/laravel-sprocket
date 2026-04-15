<?php

namespace STS\Sprocket\Engine;

use Illuminate\Support\Collection;
use STS\Sprocket\Enums\RunStatus;
use STS\Sprocket\Enums\StepRunStatus;
use STS\Sprocket\Models\Workflow;
use STS\Sprocket\Models\WorkflowRun;
use STS\Sprocket\Models\WorkflowStep;
use STS\Sprocket\Models\WorkflowStepRun;
use STS\Sprocket\Engine\Jobs\RunStep;

class Runner
{
    public function start(Workflow $workflow, array $payload = [], ?object $initiator = null, ?object $subject = null): WorkflowRun
    {
        $run = $workflow->runs()->create([
            'tenant_id' => $workflow->tenant_id,
            'status' => RunStatus::PENDING,
            'payload' => $payload,
        ] + array_filter([
            'initiator_type' => $initiator ? $initiator->getMorphClass() : null,
            'initiator_id' => $initiator?->getKey(),
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject?->getKey(),
        ]));

        $run->markRunning();
        $this->advance($run);

        return $run;
    }

    public function advance(WorkflowRun $run): void
    {
        if ($run->status->isTerminal()) {
            return;
        }

        $nextSteps = $this->resolveNextSteps($run);

        if ($nextSteps->isEmpty()) {
            $run->markSucceeded();
            return;
        }

        foreach ($nextSteps as $step) {
            $stepRun = $this->createOrFindStepRun($run, $step);

            if ($stepRun->status->isTerminal()) {
                continue;
            }

            if ($this->shouldSkip($step, $run)) {
                $stepRun->markSkipped();
                continue;
            }

            if ($stepRun->isPending()) {
                if (!$step->handler && $step->hasSuspensionConfig()) {
                    $stepRun->markRunning();
                    $stepRun->applySuspensionFromStep();
                    $run->update(['current_step_id' => $step->id]);
                    $run->markSuspended();
                    return;
                }

                $run->update(['current_step_id' => $step->id]);
                dispatch(new RunStep($stepRun));
                return;
            }

            if ($stepRun->isSuspended()) {
                $run->markSuspended();
                return;
            }
        }

        $allTerminal = $nextSteps->every(function ($step) use ($run) {
            $stepRun = $run->stepRuns()->where('workflow_step_id', $step->id)->first();
            return $stepRun && $stepRun->status->isTerminal();
        });

        if ($allTerminal) {
            $this->advance($run->fresh());
        }
    }

    public function resolveNextSteps(WorkflowRun $run): Collection
    {
        $completedStepIds = $run->stepRuns()
            ->whereIn('status', [StepRunStatus::SUCCEEDED, StepRunStatus::SKIPPED, StepRunStatus::FAILED])
            ->pluck('workflow_step_id');

        return $run->workflow->steps()
            ->whereNotIn('id', $completedStepIds)
            ->orderBy('order')
            ->get()
            ->groupBy('order')
            ->first() ?? collect();
    }

    public function resume(WorkflowStepRun $stepRun, array $eventData = []): void
    {
        $run = $stepRun->run;

        $stepRun->update([
            'wait_event' => null,
            'wait_conditions' => null,
            'poll_handler' => null,
            'poll_interval' => null,
            'next_poll_at' => null,
            'timeout_at' => null,
            'timeout_handler' => null,
        ]);

        if ($stepRun->step->handler) {
            $stepRun->update([
                'status' => StepRunStatus::PENDING,
                'input' => array_merge($stepRun->input ?? [], ['resume_data' => $eventData]),
            ]);
            $run->markRunning();
            dispatch(new RunStep($stepRun->fresh()));
        } else {
            $stepRun->markSucceeded($eventData);
            $run->mergeOutput($eventData);
            $run->markRunning();
            $this->advance($run->fresh());
        }
    }

    protected function shouldSkip(WorkflowStep $step, WorkflowRun $run): bool
    {
        if (!$step->run_if) {
            return false;
        }

        foreach ($step->run_if as $condition) {
            if (!$this->evaluateCondition($condition, $run)) {
                return true;
            }
        }

        return false;
    }

    protected function evaluateCondition(array $condition, WorkflowRun $run): bool
    {
        $field = $condition['field'];
        $operator = $condition['operator'];
        $expected = $condition['value'];

        $actual = data_get($run->output ?? [], $this->stripPrefix($field))
            ?? data_get($run->payload ?? [], $this->stripPrefix($field));

        return match ($operator) {
            '=' , '==' => $actual == $expected,
            '===' => $actual === $expected,
            '!=' , '<>' => $actual != $expected,
            '>' => $actual > $expected,
            '>=' => $actual >= $expected,
            '<' => $actual < $expected,
            '<=' => $actual <= $expected,
            default => false,
        };
    }

    protected function stripPrefix(string $field): string
    {
        if (str_starts_with($field, 'data.')) {
            return substr($field, 5);
        }

        if (str_starts_with($field, 'payload.')) {
            return substr($field, 8);
        }

        return $field;
    }

    protected function createOrFindStepRun(WorkflowRun $run, WorkflowStep $step): WorkflowStepRun
    {
        return $run->stepRuns()->firstOrCreate(
            ['workflow_step_id' => $step->id],
            [
                'status' => StepRunStatus::PENDING,
                'input' => ['payload' => $run->payload, 'data' => $run->output],
            ],
        );
    }
}
