<?php

namespace STS\Sprocket\Enums;

enum RunStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case SUSPENDED = 'suspended';

    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::FAILED]);
    }

    public function isActive(): bool
    {
        return in_array($this, [self::PENDING, self::RUNNING, self::SUSPENDED]);
    }
}
