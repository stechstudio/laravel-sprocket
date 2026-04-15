<?php

namespace STS\Sprocket\Engine;

use Illuminate\Support\Collection;
use STS\Sprocket\Models\Workflow;
use STS\Sprocket\Models\WorkflowRun;
use STS\Sprocket\Models\WorkflowStepRun;

class Dispatcher
{
    public function __construct(protected Runner $runner) {}

    public function handleEvent(string $eventClass, object $event): void
    {
        $this->startWorkflowsForEvent($eventClass, $event);
        $this->resumeSuspendedStepsForEvent($eventClass, $event);
    }

    protected function startWorkflowsForEvent(string $eventClass, object $event): void
    {
        $workflows = Workflow::forEvent($eventClass)->get();

        foreach ($workflows as $workflow) {
            $payload = $this->extractPayload($event);

            if (!$this->matchesConditions($workflow->event_conditions, $payload)) {
                continue;
            }

            $this->runner->start($workflow, $payload);
        }
    }

    protected function resumeSuspendedStepsForEvent(string $eventClass, object $event): void
    {
        $stepRuns = WorkflowStepRun::waitingForEvent($eventClass)
            ->with(['step', 'run'])
            ->get();

        $payload = $this->extractPayload($event);

        foreach ($stepRuns as $stepRun) {
            if (!$this->matchesWaitConditions($stepRun->wait_conditions, $payload, $stepRun->run)) {
                continue;
            }

            $this->runner->resume($stepRun, $payload);
        }
    }

    protected function matchesConditions(?array $conditions, array $payload): bool
    {
        if (!$conditions) {
            return true;
        }

        foreach ($conditions as $condition) {
            $actual = data_get($payload, $condition['field']);
            $expected = $condition['value'];

            $matches = match ($condition['operator']) {
                '=', '==' => $actual == $expected,
                '!=' , '<>' => $actual != $expected,
                '>' => $actual > $expected,
                '<' => $actual < $expected,
                default => false,
            };

            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    protected function matchesWaitConditions(?array $conditions, array $eventPayload, WorkflowRun $run): bool
    {
        if (!$conditions) {
            return true;
        }

        foreach ($conditions as $key => $expected) {
            if (is_int($key)) {
                $eventValue = data_get($eventPayload, $expected);
                $runValue = data_get($run->payload ?? [], $expected)
                    ?? data_get($run->output ?? [], $expected);

                if ($eventValue === null || $runValue === null || $eventValue != $runValue) {
                    return false;
                }
            } else {
                if (data_get($eventPayload, $key) != $expected) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function extractPayload(object $event): array
    {
        if (method_exists($event, 'toArray')) {
            return $event->toArray();
        }

        return get_object_vars($event);
    }
}
