<?php

namespace Tests\Feature\Engine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use STS\Sprocket\Contracts\Step;
use STS\Sprocket\Engine\Dispatcher;
use STS\Sprocket\Engine\Jobs\RunStep;
use STS\Sprocket\Engine\Runner;
use STS\Sprocket\Enums\RunStatus;
use STS\Sprocket\Enums\StepRunStatus;
use STS\Sprocket\Facades\Sprocket;
use STS\Sprocket\Models\WorkflowStepRun;
use STS\Sprocket\Values\Context;
use STS\Sprocket\Values\Result;
use Tests\TestCase;

// Test step handlers
class SucceedingStep implements Step
{
    public function handle(Context $context): Result
    {
        return Result::succeed(['handled' => true]);
    }
}

class FailingStep implements Step
{
    public function handle(Context $context): Result
    {
        return Result::fail('Something went wrong');
    }
}

class SuspendingStep implements Step
{
    public function handle(Context $context): Result
    {
        return Result::suspend(
            event: TestApprovalEvent::class,
            match: ['document_id' => $context->payload['document_id'] ?? null],
            timeout: now()->addDays(7),
            onTimeout: TimeoutHandler::class,
        );
    }
}

class TimeoutHandler implements Step
{
    public function handle(Context $context): Result
    {
        return Result::succeed(['escalated' => true]);
    }
}

class AccumulatingStepA implements Step
{
    public function handle(Context $context): Result
    {
        return Result::succeed(['step_a' => 'done', 'count' => 1]);
    }
}

class AccumulatingStepB implements Step
{
    public function handle(Context $context): Result
    {
        return Result::succeed([
            'step_b' => 'done',
            'count' => ($context->data['count'] ?? 0) + 1,
        ]);
    }
}

class ConfigReadingStep implements Step
{
    public function handle(Context $context): Result
    {
        return Result::succeed([
            'to' => $context->config['to'] ?? null,
            'template' => $context->config['template'] ?? null,
        ]);
    }
}

// Test events
class TestDocumentUploaded
{
    public function __construct(
        public int $document_id,
        public string $type = 'pdf',
    ) {}
}

class TestApprovalEvent
{
    public function __construct(
        public int $document_id,
        public string $decision = 'approved',
    ) {}
}

class WorkflowExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected Runner $runner;
    protected Dispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = app(Runner::class);
        $this->dispatcher = app(Dispatcher::class);
    }

    public function test_linear_workflow_executes_all_steps()
    {
        Queue::fake();

        $workflow = Sprocket::define('test-linear')
            ->on(TestDocumentUploaded::class)
            ->step('step-a', AccumulatingStepA::class)
            ->step('step-b', AccumulatingStepB::class)
            ->save();

        $run = $this->runner->start($workflow, ['document_id' => 1]);

        $this->assertTrue($run->isRunning());
        Queue::assertPushed(RunStep::class, 1);

        // Execute step A synchronously
        $stepRunA = $run->stepRuns()->first();
        (new RunStep($stepRunA))->handle($this->runner);

        $run->refresh();
        $this->assertEquals(['step_a' => 'done', 'count' => 1], $run->output);

        // Step B should be queued
        Queue::assertPushed(RunStep::class, 2);

        // Execute step B
        $stepRunB = $run->stepRuns()->where('workflow_step_id', $workflow->steps[1]->id)->first();
        (new RunStep($stepRunB))->handle($this->runner);

        $run->refresh();
        $this->assertTrue($run->isSucceeded());
        $this->assertEquals('done', $run->output['step_a']);
        $this->assertEquals('done', $run->output['step_b']);
        $this->assertEquals(2, $run->output['count']);
    }

    public function test_step_failure_fails_the_run()
    {
        Queue::fake();

        $workflow = Sprocket::define('test-failure')
            ->on(TestDocumentUploaded::class)
            ->step('will-fail', FailingStep::class)
            ->step('never-reached', SucceedingStep::class)
            ->save();

        $run = $this->runner->start($workflow, []);

        $stepRun = $run->stepRuns()->first();
        (new RunStep($stepRun))->handle($this->runner);

        $run->refresh();
        $this->assertTrue($run->isFailed());
        $this->assertStringContains('Something went wrong', $run->failure_reason);
        $this->assertCount(1, $run->stepRuns);
    }

    public function test_step_suspension_suspends_the_run()
    {
        Queue::fake();

        $workflow = Sprocket::define('test-suspend')
            ->on(TestDocumentUploaded::class)
            ->step('suspend', SuspendingStep::class)
            ->step('after', SucceedingStep::class)
            ->save();

        $run = $this->runner->start($workflow, ['document_id' => 42]);

        $stepRun = $run->stepRuns()->first();
        (new RunStep($stepRun))->handle($this->runner);

        $run->refresh();
        $stepRun->refresh();

        $this->assertTrue($run->isSuspended());
        $this->assertTrue($stepRun->isSuspended());
        $this->assertEquals(TestApprovalEvent::class, $stepRun->wait_event);
        $this->assertEquals(['document_id' => 42], $stepRun->wait_conditions);
        $this->assertNotNull($stepRun->timeout_at);
    }

    public function test_resume_suspended_step_with_event()
    {
        Queue::fake();

        $workflow = Sprocket::define('test-resume')
            ->on(TestDocumentUploaded::class)
            ->step('wait')
                ->waitFor(TestApprovalEvent::class, ['document_id'])
            ->step('after', SucceedingStep::class)
            ->save();

        $run = $this->runner->start($workflow, ['document_id' => 42]);

        $run->refresh();
        $this->assertTrue($run->isSuspended());

        $stepRun = $run->stepRuns()->first();
        $this->assertTrue($stepRun->isSuspended());

        // Resume with event data
        $this->runner->resume($stepRun, ['document_id' => 42, 'decision' => 'approved']);

        $run->refresh();
        $stepRun->refresh();

        $this->assertTrue($stepRun->isSucceeded());
        $this->assertEquals('approved', $run->output['decision']);
    }

    public function test_dispatcher_starts_workflow_on_event()
    {
        Queue::fake();

        Sprocket::define('dispatch-test')
            ->on(TestDocumentUploaded::class)
            ->step('process', SucceedingStep::class)
            ->save();

        $event = new TestDocumentUploaded(document_id: 1);
        $this->dispatcher->handleEvent(TestDocumentUploaded::class, $event);

        Queue::assertPushed(RunStep::class, 1);
    }

    public function test_dispatcher_resumes_suspended_step_on_event()
    {
        Queue::fake();

        $workflow = Sprocket::define('dispatch-resume')
            ->on(TestDocumentUploaded::class)
            ->step('wait')
                ->waitFor(TestApprovalEvent::class, ['document_id'])
            ->step('after', SucceedingStep::class)
            ->save();

        $waitStep = $workflow->steps->firstWhere('name', 'wait');
        $run = $this->runner->start($workflow, ['document_id' => 42]);
        $run->refresh();
        $this->assertTrue($run->isSuspended());

        // Fire the approval event
        $approvalEvent = new TestApprovalEvent(document_id: 42, decision: 'approved');
        $this->dispatcher->handleEvent(TestApprovalEvent::class, $approvalEvent);

        $stepRun = WorkflowStepRun::where('workflow_step_id', $waitStep->id)
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertTrue($stepRun->isSucceeded());
    }

    public function test_dispatcher_ignores_non_matching_correlation()
    {
        Queue::fake();

        $workflow = Sprocket::define('correlation-test')
            ->on(TestDocumentUploaded::class)
            ->step('wait')
                ->waitFor(TestApprovalEvent::class, ['document_id'])
            ->save();

        $run = $this->runner->start($workflow, ['document_id' => 42]);
        $run->refresh();

        // Fire event for a DIFFERENT document
        $wrongEvent = new TestApprovalEvent(document_id: 99);
        $this->dispatcher->handleEvent(TestApprovalEvent::class, $wrongEvent);

        $stepRun = $run->stepRuns()->first();
        $stepRun->refresh();

        $this->assertTrue($stepRun->isSuspended());
    }

    public function test_conditional_step_skipping()
    {
        Queue::fake();

        $workflow = Sprocket::define('conditional')
            ->on(TestDocumentUploaded::class)
            ->step('approve-action', SucceedingStep::class)
                ->runIf('data.decision', '=', 'approved')
            ->step('deny-action', SucceedingStep::class)
                ->runIf('data.decision', '=', 'denied')
            ->step('always', SucceedingStep::class)
            ->save();

        $run = $this->runner->start($workflow, []);
        $run->update(['output' => ['decision' => 'approved']]);

        // Re-advance with the output set
        $this->runner->advance($run->fresh());

        $stepRunApprove = $run->stepRuns()->where('workflow_step_id', $workflow->steps[0]->id)->first();
        Queue::assertPushed(RunStep::class);

        // Execute the approve step
        (new RunStep($stepRunApprove->fresh()))->handle($this->runner);

        $run->refresh();

        // Deny step should be skipped
        $stepRunDeny = $run->stepRuns()->where('workflow_step_id', $workflow->steps[1]->id)->first();
        $this->assertTrue($stepRunDeny->isSkipped());

        // Always step should be queued
        $stepRunAlways = $run->stepRuns()->where('workflow_step_id', $workflow->steps[2]->id)->first();
        $this->assertNotNull($stepRunAlways);
    }

    public function test_context_passes_step_config()
    {
        Queue::fake();

        $workflow = Sprocket::define('config-test')
            ->on(TestDocumentUploaded::class)
            ->step('send-email', ConfigReadingStep::class)
                ->withConfig(['to' => 'admin@example.com', 'template' => 'welcome'])
            ->save();

        $run = $this->runner->start($workflow, []);
        $stepRun = $run->stepRuns()->first();
        (new RunStep($stepRun))->handle($this->runner);

        $run->refresh();
        $this->assertEquals('admin@example.com', $run->output['to']);
        $this->assertEquals('welcome', $run->output['template']);
    }

    public function test_event_conditions_filter_workflows()
    {
        Queue::fake();

        Sprocket::define('pdf-only')
            ->on(TestDocumentUploaded::class)
            ->when('type', '=', 'pdf')
            ->step('process', SucceedingStep::class)
            ->save();

        // PDF event — should trigger
        $this->dispatcher->handleEvent(TestDocumentUploaded::class, new TestDocumentUploaded(1, 'pdf'));
        Queue::assertPushed(RunStep::class, 1);

        // DOC event — should NOT trigger
        $this->dispatcher->handleEvent(TestDocumentUploaded::class, new TestDocumentUploaded(2, 'doc'));
        Queue::assertPushed(RunStep::class, 1); // Still 1
    }

    // Helper to work around assertStringContainsString deprecation
    protected function assertStringContains(string $needle, string $haystack): void
    {
        $this->assertTrue(str_contains($haystack, $needle), "Failed asserting that '$haystack' contains '$needle'");
    }
}
