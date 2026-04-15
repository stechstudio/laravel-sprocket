<?php

namespace STS\Sprocket\Enums;

enum StepRunStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case SUSPENDED = 'suspended';
    case SKIPPED = 'skipped';

    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::FAILED, self::SKIPPED]);
    }
}
