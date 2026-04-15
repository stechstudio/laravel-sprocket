<?php

namespace STS\Sprocket\Engine\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use STS\Sprocket\Contracts\Step;
use STS\Sprocket\Engine\Runner;
use STS\Sprocket\Models\WorkflowStepRun;
use STS\Sprocket\Values\Context;
use STS\Sprocket\Values\Result;

class RunStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;
    public array $backoff;

    public function __construct(public WorkflowStepRun $stepRun)
    {
        $config = $stepRun->step->config ?? [];

        $this->tries = $config['retries'] ?? config('sprocket.retries.max_attempts', 3);
        $this->backoff = $config['backoff'] ?? config('sprocket.retries.backoff', [10, 60, 300]);
        $this->queue = $config['queue'] ?? config('sprocket.queue', 'default');
        $this->connection = $config['connection'] ?? config('sprocket.connection');
    }

    public function handle(Runner $runner): void
    {
        $stepRun = $this->stepRun;
        $step = $stepRun->step;
        $run = $stepRun->run;

        $stepRun->markRunning();

        $context = Context::fromRun($run, $step->config ?? []);

        $handler = app($step->handler);

        if (!$handler instanceof Step) {
            $stepRun->markFailed("Handler {$step->handler} does not implement " . Step::class);
            $run->markFailed("Step '{$step->name}' has an invalid handler");
            return;
        }

        try {
            $result = $handler->handle($context);
        } catch (\Throwable $e) {
            if ($this->attempts() >= $this->tries) {
                $stepRun->markFailed($e->getMessage());
                $run->markFailed("Step '{$step->name}' failed: {$e->getMessage()}");
                return;
            }

            throw $e;
        }

        $this->processResult($result, $stepRun, $run, $runner);
    }

    protected function processResult(Result $result, WorkflowStepRun $stepRun, $run, Runner $runner): void
    {
        if ($result->succeeded()) {
            $stepRun->markSucceeded($result->data);

            if ($result->data) {
                $run->mergeOutput($result->data);
            }

            $runner->advance($run->fresh());
            return;
        }

        if ($result->failed()) {
            $stepRun->markFailed($result->error);
            $run->markFailed("Step '{$stepRun->step->name}' failed: {$result->error}");
            return;
        }

        if ($result->suspended()) {
            $stepRun->markSuspended(
                waitEvent: $result->event,
                waitConditions: $result->match,
                pollHandler: $result->poll,
                pollInterval: $result->every,
                timeoutAt: $result->timeout,
                timeoutHandler: $result->onTimeout,
            );
            $run->markSuspended();
        }
    }
}
