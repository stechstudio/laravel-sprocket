<?php

namespace STS\Sprocket\Values;

use STS\Sprocket\Models\WorkflowRun;

class Context
{
    public function __construct(
        public readonly array $config,
        public readonly array $payload,
        public readonly array $data,
        public readonly WorkflowRun $run,
    ) {}

    public static function fromRun(WorkflowRun $run, array $stepConfig = []): self
    {
        return new self(
            config: $stepConfig,
            payload: $run->payload ?? [],
            data: $run->output ?? [],
            run: $run,
        );
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key)
            ?? data_get($this->payload, $key)
            ?? $default;
    }
}
