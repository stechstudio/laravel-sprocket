<?php

namespace STS\Sprocket\Commands;

use Illuminate\Console\Command;
use STS\Sprocket\Contracts\PollHandler;
use STS\Sprocket\Engine\Runner;
use STS\Sprocket\Models\Workflow;
use STS\Sprocket\Models\WorkflowStepRun;

class PollCommand extends Command
{
    protected $signature = 'sprocket:poll';
    protected $description = 'Check polling triggers, suspended step polls, and timeouts';

    public function handle(Runner $runner): int
    {
        $this->pollWorkflowTriggers($runner);
        $this->pollSuspendedSteps($runner);
        $this->checkTimeouts($runner);

        return self::SUCCESS;
    }

    protected function pollWorkflowTriggers(Runner $runner): void
    {
        $workflows = Workflow::dueForPolling()->get();

        foreach ($workflows as $workflow) {
            $handler = app($workflow->poll_handler);

            $result = $handler instanceof PollHandler
                ? $handler->check()
                : (is_callable($handler) ? $handler() : null);

            if ($result) {
                $payload = is_array($result) ? $result : [];
                $runner->start($workflow, $payload);
            }

            $workflow->update([
                'next_poll_at' => now()->addSeconds($workflow->poll_interval),
            ]);
        }
    }

    protected function pollSuspendedSteps(Runner $runner): void
    {
        $stepRuns = WorkflowStepRun::dueForPolling()
            ->with(['step', 'run'])
            ->get();

        foreach ($stepRuns as $stepRun) {
            $handler = app($stepRun->poll_handler);

            $result = $handler instanceof PollHandler
                ? $handler->check()
                : null;

            if ($result) {
                $data = is_array($result) ? $result : [];
                $runner->resume($stepRun, $data);
            } else {
                $stepRun->update([
                    'next_poll_at' => now()->addSeconds($stepRun->poll_interval),
                ]);
            }
        }
    }

    protected function checkTimeouts(Runner $runner): void
    {
        $stepRuns = WorkflowStepRun::timedOut()
            ->with(['step', 'run'])
            ->get();

        foreach ($stepRuns as $stepRun) {
            if ($stepRun->timeout_handler) {
                $stepRun->update([
                    'status' => \STS\Sprocket\Enums\StepRunStatus::PENDING,
                    'timeout_at' => null,
                    'wait_event' => null,
                    'wait_conditions' => null,
                    'poll_handler' => null,
                    'poll_interval' => null,
                    'next_poll_at' => null,
                ]);

                $original = $stepRun->step;

                $stepRun->step->handler = $stepRun->timeout_handler;
                $stepRun->update(['timeout_handler' => null]);

                $stepRun->run->markRunning();
                dispatch(new \STS\Sprocket\Engine\Jobs\RunStep($stepRun->fresh()));

                $original->handler = $original->getOriginal('handler');
            } else {
                $stepRun->markFailed('Step timed out');
                $stepRun->run->markFailed("Step '{$stepRun->step->name}' timed out");
            }
        }
    }
}
