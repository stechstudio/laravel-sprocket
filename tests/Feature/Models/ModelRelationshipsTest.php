<?php

namespace Tests\Feature\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use STS\Sprocket\Enums\RunStatus;
use STS\Sprocket\Enums\StepRunStatus;
use STS\Sprocket\Models\Workflow;
use STS\Sprocket\Models\WorkflowRun;
use STS\Sprocket\Models\WorkflowStep;
use STS\Sprocket\Models\WorkflowStepRun;
use Tests\TestCase;

class ModelRelationshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_has_steps()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);

        $workflow->steps()->create(['name' => 'step-1', 'handler' => 'App\\Steps\\StepOne', 'order' => 1]);
        $workflow->steps()->create(['name' => 'step-2', 'handler' => 'App\\Steps\\StepTwo', 'order' => 2]);

        $this->assertCount(2, $workflow->fresh()->steps);
        $this->assertEquals('step-1', $workflow->steps->first()->name);
    }

    public function test_steps_are_ordered()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);

        $workflow->steps()->create(['name' => 'second', 'handler' => 'Handler', 'order' => 2]);
        $workflow->steps()->create(['name' => 'first', 'handler' => 'Handler', 'order' => 1]);

        $steps = $workflow->fresh()->steps;

        $this->assertEquals('first', $steps[0]->name);
        $this->assertEquals('second', $steps[1]->name);
    }

    public function test_workflow_has_runs()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);

        $run = $workflow->runs()->create([
            'status' => RunStatus::PENDING,
            'payload' => ['document_id' => 1],
        ]);

        $this->assertCount(1, $workflow->fresh()->runs);
        $this->assertEquals(['document_id' => 1], $run->payload);
    }

    public function test_run_belongs_to_workflow()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $run = $workflow->runs()->create(['status' => RunStatus::PENDING]);

        $this->assertEquals($workflow->id, $run->workflow->id);
    }

    public function test_run_has_step_runs()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'step-1', 'handler' => 'Handler', 'order' => 1]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $stepRun = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::PENDING,
        ]);

        $this->assertCount(1, $run->fresh()->stepRuns);
        $this->assertEquals($step->id, $stepRun->step->id);
        $this->assertEquals($run->id, $stepRun->run->id);
    }

    public function test_run_tracks_current_step()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'step-1', 'handler' => 'Handler', 'order' => 1]);
        $run = $workflow->runs()->create([
            'status' => RunStatus::RUNNING,
            'current_step_id' => $step->id,
        ]);

        $this->assertEquals($step->id, $run->currentStep->id);
    }

    public function test_run_status_helpers()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);

        $run = $workflow->runs()->create(['status' => RunStatus::PENDING]);
        $this->assertTrue($run->isPending());

        $run->markRunning();
        $this->assertTrue($run->isRunning());
        $this->assertNotNull($run->started_at);

        $run->markSuspended();
        $this->assertTrue($run->isSuspended());

        $run->markSucceeded();
        $this->assertTrue($run->isSucceeded());
        $this->assertNotNull($run->completed_at);
    }

    public function test_run_failure()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $run->markFailed('Something went wrong');

        $this->assertTrue($run->isFailed());
        $this->assertEquals('Something went wrong', $run->failure_reason);
        $this->assertNotNull($run->completed_at);
    }

    public function test_run_merges_output()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $run = $workflow->runs()->create([
            'status' => RunStatus::RUNNING,
            'output' => ['step1' => 'done'],
        ]);

        $run->mergeOutput(['step2' => 'done']);

        $this->assertEquals(['step1' => 'done', 'step2' => 'done'], $run->fresh()->output);
    }

    public function test_step_run_suspension()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'wait', 'order' => 1]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $stepRun = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::RUNNING,
        ]);

        $stepRun->markSuspended(
            waitEvent: 'App\\Events\\DocumentApproved',
            waitConditions: ['document_id' => 42],
            timeoutAt: now()->addDays(7),
            timeoutHandler: 'App\\Steps\\EscalateToManager',
        );

        $stepRun->refresh();

        $this->assertTrue($stepRun->isSuspended());
        $this->assertEquals('App\\Events\\DocumentApproved', $stepRun->wait_event);
        $this->assertEquals(['document_id' => 42], $stepRun->wait_conditions);
        $this->assertNotNull($stepRun->timeout_at);
        $this->assertEquals('App\\Steps\\EscalateToManager', $stepRun->timeout_handler);
    }

    public function test_step_run_applies_suspension_from_step_definition()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create([
            'name' => 'wait',
            'order' => 1,
            'wait_event' => 'App\\Events\\ContractSigned',
            'wait_conditions' => ['contract_id'],
            'timeout' => 604800,
            'timeout_handler' => 'App\\Steps\\SendReminder',
        ]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $stepRun = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::RUNNING,
        ]);

        $stepRun->applySuspensionFromStep();
        $stepRun->refresh();

        $this->assertTrue($stepRun->isSuspended());
        $this->assertEquals('App\\Events\\ContractSigned', $stepRun->wait_event);
        $this->assertNotNull($stepRun->timeout_at);
    }

    public function test_scopes_for_event_matching()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'wait', 'order' => 1]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $stepRun = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::SUSPENDED,
            'wait_event' => 'App\\Events\\DocumentApproved',
            'wait_conditions' => ['document_id' => 42],
        ]);

        $matches = WorkflowStepRun::waitingForEvent('App\\Events\\DocumentApproved')->get();
        $this->assertCount(1, $matches);
        $this->assertEquals($stepRun->id, $matches->first()->id);

        $noMatches = WorkflowStepRun::waitingForEvent('App\\Events\\Other')->get();
        $this->assertCount(0, $noMatches);
    }

    public function test_scopes_for_polling()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'poll', 'order' => 1]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $due = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::SUSPENDED,
            'poll_handler' => 'App\\Polls\\CheckStatus',
            'poll_interval' => 60,
            'next_poll_at' => now()->subMinute(),
        ]);

        $notDue = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::SUSPENDED,
            'poll_handler' => 'App\\Polls\\CheckStatus',
            'poll_interval' => 60,
            'next_poll_at' => now()->addHour(),
        ]);

        $results = WorkflowStepRun::dueForPolling()->get();
        $this->assertCount(1, $results);
        $this->assertEquals($due->id, $results->first()->id);
    }

    public function test_scopes_for_timeout()
    {
        $workflow = Workflow::create(['name' => 'test-workflow']);
        $step = $workflow->steps()->create(['name' => 'wait', 'order' => 1]);
        $run = $workflow->runs()->create(['status' => RunStatus::RUNNING]);

        $timedOut = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::SUSPENDED,
            'timeout_at' => now()->subHour(),
            'timeout_handler' => 'App\\Steps\\Escalate',
        ]);

        $notTimedOut = $run->stepRuns()->create([
            'workflow_step_id' => $step->id,
            'status' => StepRunStatus::SUSPENDED,
            'timeout_at' => now()->addDay(),
            'timeout_handler' => 'App\\Steps\\Escalate',
        ]);

        $results = WorkflowStepRun::timedOut()->get();
        $this->assertCount(1, $results);
        $this->assertEquals($timedOut->id, $results->first()->id);
    }

    public function test_workflow_scopes()
    {
        $active = Workflow::create(['name' => 'active', 'event' => 'App\\Events\\Test', 'is_active' => true]);
        $inactive = Workflow::create(['name' => 'inactive', 'event' => 'App\\Events\\Test', 'is_active' => false]);
        $other = Workflow::create(['name' => 'other', 'event' => 'App\\Events\\Other', 'is_active' => true]);

        $results = Workflow::forEvent('App\\Events\\Test')->get();
        $this->assertCount(1, $results);
        $this->assertEquals($active->id, $results->first()->id);
    }

    public function test_workflow_tenant_scoping()
    {
        Workflow::create(['name' => 'tenant-1-flow', 'tenant_id' => 1]);
        Workflow::create(['name' => 'tenant-2-flow', 'tenant_id' => 2]);
        Workflow::create(['name' => 'global-flow', 'tenant_id' => null]);

        $this->assertCount(1, Workflow::forTenant(1)->get());
        $this->assertCount(1, Workflow::forTenant(2)->get());
    }

    public function test_workflow_polling_scope()
    {
        $due = Workflow::create([
            'name' => 'due',
            'poll_handler' => 'App\\Polls\\Check',
            'poll_interval' => 60,
            'next_poll_at' => now()->subMinute(),
            'is_active' => true,
        ]);

        Workflow::create([
            'name' => 'not-due',
            'poll_handler' => 'App\\Polls\\Check',
            'poll_interval' => 60,
            'next_poll_at' => now()->addHour(),
            'is_active' => true,
        ]);

        Workflow::create([
            'name' => 'no-poll',
            'is_active' => true,
        ]);

        $results = Workflow::dueForPolling()->get();
        $this->assertCount(1, $results);
        $this->assertEquals($due->id, $results->first()->id);
    }
}
