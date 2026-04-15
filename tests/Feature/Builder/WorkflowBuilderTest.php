<?php

namespace Tests\Feature\Builder;

use Illuminate\Foundation\Testing\RefreshDatabase;
use STS\Sprocket\Facades\Sprocket;
use STS\Sprocket\Models\Workflow;
use Tests\TestCase;

class WorkflowBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_define_simple_workflow()
    {
        $workflow = Sprocket::define('process-document')
            ->on('App\\Events\\DocumentUploaded')
            ->step('validate', 'App\\Steps\\ValidateDocument')
            ->step('process', 'App\\Steps\\ProcessDocument')
            ->step('notify', 'App\\Steps\\SendNotification')
            ->save();

        $this->assertInstanceOf(Workflow::class, $workflow);
        $this->assertEquals('process-document', $workflow->name);
        $this->assertEquals('App\\Events\\DocumentUploaded', $workflow->event);
        $this->assertTrue($workflow->is_active);
        $this->assertCount(3, $workflow->steps);
        $this->assertEquals('validate', $workflow->steps[0]->name);
        $this->assertEquals('process', $workflow->steps[1]->name);
        $this->assertEquals('notify', $workflow->steps[2]->name);
        $this->assertEquals(1, $workflow->steps[0]->order);
        $this->assertEquals(2, $workflow->steps[1]->order);
        $this->assertEquals(3, $workflow->steps[2]->order);
    }

    public function test_define_workflow_with_polling_trigger()
    {
        $workflow = Sprocket::define('check-files')
            ->poll('App\\Polls\\CheckForNewFiles', every: 300)
            ->step('process', 'App\\Steps\\ProcessFile')
            ->save();

        $this->assertEquals('App\\Polls\\CheckForNewFiles', $workflow->poll_handler);
        $this->assertEquals(300, $workflow->poll_interval);
    }

    public function test_define_workflow_with_event_conditions()
    {
        $workflow = Sprocket::define('filtered')
            ->on('App\\Events\\DocumentUploaded')
            ->when('document.type', '=', 'pdf')
            ->when('document.size', '<', 10000)
            ->step('process', 'App\\Steps\\ProcessDocument')
            ->save();

        $this->assertCount(2, $workflow->event_conditions);
        $this->assertEquals('document.type', $workflow->event_conditions[0]['field']);
    }

    public function test_define_workflow_with_tenant()
    {
        $workflow = Sprocket::define('tenant-flow')
            ->forTenant(42)
            ->on('App\\Events\\Something')
            ->step('do-thing', 'App\\Steps\\DoThing')
            ->save();

        $this->assertEquals(42, $workflow->tenant_id);
    }

    public function test_step_with_wait_event()
    {
        $workflow = Sprocket::define('approval')
            ->on('App\\Events\\DocumentUploaded')
            ->step('send-email', 'App\\Steps\\SendApprovalEmail')
            ->step('wait-for-approval')
                ->waitFor('App\\Events\\DocumentReviewed', ['document_id'])
                ->timeout(days: 7, then: 'App\\Steps\\EscalateToManager')
            ->step('confirm', 'App\\Steps\\SendConfirmation')
            ->save();

        $waitStep = $workflow->steps->firstWhere('name', 'wait-for-approval');
        $this->assertNull($waitStep->handler);
        $this->assertEquals('App\\Events\\DocumentReviewed', $waitStep->wait_event);
        $this->assertEquals(['document_id'], $waitStep->wait_conditions);
        $this->assertEquals(604800, $waitStep->timeout);
        $this->assertEquals('App\\Steps\\EscalateToManager', $waitStep->timeout_handler);
    }

    public function test_step_with_poll()
    {
        $workflow = Sprocket::define('poll-step')
            ->on('App\\Events\\Start')
            ->step('check-external')
                ->pollStep('App\\Polls\\CheckDocuSign', every: 3600)
                ->timeout(days: 7, then: 'App\\Steps\\SendReminder')
            ->save();

        $step = $workflow->steps->first();
        $this->assertEquals('App\\Polls\\CheckDocuSign', $step->poll_handler);
        $this->assertEquals(3600, $step->poll_interval);
    }

    public function test_step_with_run_if()
    {
        $workflow = Sprocket::define('conditional')
            ->on('App\\Events\\DocumentReviewed')
            ->step('wait')
                ->waitFor('App\\Events\\DocumentReviewed', ['document_id'])
            ->step('approve', 'App\\Steps\\MoveToApproved')
                ->runIf('data.decision', '=', 'approved')
            ->step('deny', 'App\\Steps\\MoveToTrash')
                ->runIf('data.decision', '=', 'denied')
            ->step('confirm', 'App\\Steps\\SendConfirmation')
            ->save();

        $approveStep = $workflow->steps->firstWhere('name', 'approve');
        $denyStep = $workflow->steps->firstWhere('name', 'deny');
        $confirmStep = $workflow->steps->firstWhere('name', 'confirm');

        $this->assertNotNull($approveStep->run_if);
        $this->assertEquals('data.decision', $approveStep->run_if[0]['field']);
        $this->assertEquals('approved', $approveStep->run_if[0]['value']);

        $this->assertNotNull($denyStep->run_if);
        $this->assertEquals('denied', $denyStep->run_if[0]['value']);

        $this->assertNull($confirmStep->run_if);
    }

    public function test_step_with_config()
    {
        $workflow = Sprocket::define('configured')
            ->on('App\\Events\\Start')
            ->step('send-email', 'App\\Steps\\SendEmail')
                ->withConfig(['to' => 'admin@example.com', 'template' => 'welcome'])
            ->save();

        $step = $workflow->steps->first();
        $this->assertEquals('admin@example.com', $step->config['to']);
        $this->assertEquals('welcome', $step->config['template']);
    }

    public function test_save_is_idempotent()
    {
        $build = fn () => Sprocket::define('idempotent')
            ->on('App\\Events\\Test')
            ->step('one', 'App\\Steps\\One')
            ->step('two', 'App\\Steps\\Two')
            ->save();

        $first = $build();
        $second = $build();

        $this->assertEquals($first->id, $second->id);
        $this->assertCount(2, $second->steps);
        $this->assertEquals(1, Workflow::count());
    }

    public function test_save_removes_deleted_steps()
    {
        Sprocket::define('evolving')
            ->on('App\\Events\\Test')
            ->step('one', 'App\\Steps\\One')
            ->step('two', 'App\\Steps\\Two')
            ->step('three', 'App\\Steps\\Three')
            ->save();

        $workflow = Sprocket::define('evolving')
            ->on('App\\Events\\Test')
            ->step('one', 'App\\Steps\\One')
            ->step('three', 'App\\Steps\\Three')
            ->save();

        $this->assertCount(2, $workflow->steps);
        $this->assertEquals(['one', 'three'], $workflow->steps->pluck('name')->all());
    }

    public function test_full_document_approval_workflow()
    {
        $workflow = Sprocket::define('document-approval')
            ->description('Approve or deny documents with escalation')
            ->poll('App\\Polls\\CheckForNewFiles', every: 300)
            ->step('send-review-email', 'App\\Steps\\SendReviewEmail')
            ->step('wait-for-decision')
                ->waitFor('App\\Events\\DocumentReviewed', ['document_id'])
                ->timeout(days: 7, then: 'App\\Steps\\EscalateToManager')
            ->step('move-to-approved', 'App\\Steps\\MoveToApprovedFolder')
                ->runIf('data.decision', '=', 'approved')
            ->step('move-to-trash', 'App\\Steps\\MoveToTrashFolder')
                ->runIf('data.decision', '=', 'denied')
            ->step('send-confirmation', 'App\\Steps\\SendConfirmation')
            ->save();

        $this->assertEquals('document-approval', $workflow->name);
        $this->assertEquals('Approve or deny documents with escalation', $workflow->description);
        $this->assertNotNull($workflow->poll_handler);
        $this->assertCount(5, $workflow->steps);
    }

    public function test_full_customer_onboarding_workflow()
    {
        $workflow = Sprocket::define('customer-onboarding')
            ->on('App\\Events\\OnboardingFormSubmitted')
            ->step('generate-contract', 'App\\Steps\\GenerateContract')
            ->step('send-for-signing', 'App\\Steps\\SendContractForSignature')
            ->step('wait-for-signature')
                ->waitFor('App\\Events\\ContractSigned', ['contract_id'])
                ->pollStep('App\\Polls\\CheckDocuSignStatus', every: 3600)
                ->timeout(days: 7, then: 'App\\Steps\\SendSigningReminder')
            ->step('create-customer-records', 'App\\Steps\\CreateCustomerRecords')
            ->step('send-notifications', 'App\\Steps\\SendOnboardingNotifications')
            ->step('create-training-task', 'App\\Steps\\CreateTrainingTask')
            ->step('wait-for-training')
                ->waitFor('App\\Events\\TrainingCompleted', ['customer_id'])
            ->step('activate-billing', 'App\\Steps\\ActivateBilling')
            ->save();

        $this->assertCount(8, $workflow->steps);

        $signingStep = $workflow->steps->firstWhere('name', 'wait-for-signature');
        $this->assertEquals('App\\Events\\ContractSigned', $signingStep->wait_event);
        $this->assertEquals('App\\Polls\\CheckDocuSignStatus', $signingStep->poll_handler);
        $this->assertEquals(3600, $signingStep->poll_interval);
        $this->assertEquals(604800, $signingStep->timeout);
    }
}
