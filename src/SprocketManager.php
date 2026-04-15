<?php

namespace STS\Sprocket;

use STS\Sprocket\Builder\WorkflowBuilder;

class SprocketManager
{
    public function define(string $name): WorkflowBuilder
    {
        return new WorkflowBuilder($name);
    }
}
