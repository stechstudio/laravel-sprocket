<?php

namespace STS\Sprocket\Contracts;

interface PollHandler
{
    /**
     * Check the polling condition. Return any truthy value to indicate
     * the condition is met (the value will be used as trigger payload
     * or step resume data). Return null/false if not ready.
     */
    public function check(): mixed;
}
