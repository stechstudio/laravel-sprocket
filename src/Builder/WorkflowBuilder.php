<?php

namespace STS\Sprocket\Builder;

use STS\Sprocket\Models\Workflow;

class WorkflowBuilder
{
    protected array $attributes = [];
    protected array $steps = [];
    protected ?int $currentStepIndex = null;

    public function __construct(protected string $name)
    {
        $this->attributes['name'] = $name;
    }

    public function description(string $description): self
    {
        $this->attributes['description'] = $description;

        return $this;
    }

    public function forTenant(int|string $tenantId): self
    {
        $this->attributes['tenant_id'] = $tenantId;

        return $this;
    }

    public function on(string $eventClass): self
    {
        $this->attributes['event'] = $eventClass;

        return $this;
    }

    public function when(string $field, string $operator, mixed $value = null): self
    {
        $conditions = $this->attributes['event_conditions'] ?? [];
        $conditions[] = compact('field', 'operator', 'value');
        $this->attributes['event_conditions'] = $conditions;

        return $this;
    }

    public function poll(string $handler, int $every): self
    {
        $this->attributes['poll_handler'] = $handler;
        $this->attributes['poll_interval'] = $every;

        return $this;
    }

    public function config(array $config): self
    {
        $this->attributes['config'] = $config;

        return $this;
    }

    public function step(string $name, ?string $handler = null): self
    {
        $this->steps[] = [
            'name' => $name,
            'handler' => $handler,
            'order' => count($this->steps) + 1,
        ];

        $this->currentStepIndex = count($this->steps) - 1;

        return $this;
    }

    public function withConfig(array $config): self
    {
        $this->currentStep()['config'] = $config;

        return $this;
    }

    public function runIf(string $field, string $operator, mixed $value = null): self
    {
        $conditions = $this->currentStep()['run_if'] ?? [];
        $conditions[] = compact('field', 'operator', 'value');
        $this->steps[$this->currentStepIndex]['run_if'] = $conditions;

        return $this;
    }

    public function waitFor(string $eventClass, array $matchFields = []): self
    {
        $this->steps[$this->currentStepIndex]['wait_event'] = $eventClass;

        if ($matchFields) {
            $this->steps[$this->currentStepIndex]['wait_conditions'] = $matchFields;
        }

        return $this;
    }

    public function pollStep(string $handler, int $every): self
    {
        $this->steps[$this->currentStepIndex]['poll_handler'] = $handler;
        $this->steps[$this->currentStepIndex]['poll_interval'] = $every;

        return $this;
    }

    public function timeout(int $seconds = null, int $days = null, int $hours = null, int $minutes = null, ?string $then = null): self
    {
        $total = ($seconds ?? 0)
            + (($minutes ?? 0) * 60)
            + (($hours ?? 0) * 3600)
            + (($days ?? 0) * 86400);

        $this->steps[$this->currentStepIndex]['timeout'] = $total;

        if ($then) {
            $this->steps[$this->currentStepIndex]['timeout_handler'] = $then;
        }

        return $this;
    }

    public function save(): Workflow
    {
        $workflow = Workflow::updateOrCreate(
            array_filter([
                'name' => $this->attributes['name'],
                'tenant_id' => $this->attributes['tenant_id'] ?? null,
            ]),
            $this->attributes,
        );

        $existingStepNames = [];

        foreach ($this->steps as $stepData) {
            $workflow->steps()->updateOrCreate(
                ['name' => $stepData['name']],
                $stepData,
            );
            $existingStepNames[] = $stepData['name'];
        }

        $workflow->steps()->whereNotIn('name', $existingStepNames)->delete();

        return $workflow->fresh(['steps']);
    }

    protected function &currentStep(): array
    {
        if ($this->currentStepIndex === null) {
            throw new \LogicException('No step defined yet. Call step() first.');
        }

        return $this->steps[$this->currentStepIndex];
    }
}
