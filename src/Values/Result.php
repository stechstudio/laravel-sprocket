<?php

namespace STS\Sprocket\Values;

use DateTimeInterface;

class Result
{
    private function __construct(
        public readonly string $type,
        public readonly array $data = [],
        public readonly ?string $error = null,
        public readonly ?string $event = null,
        public readonly ?array $match = null,
        public readonly ?string $poll = null,
        public readonly ?int $every = null,
        public readonly ?DateTimeInterface $timeout = null,
        public readonly ?string $onTimeout = null,
    ) {}

    public static function succeed(array $data = []): self
    {
        return new self(type: 'succeed', data: $data);
    }

    public static function fail(string $error): self
    {
        return new self(type: 'fail', error: $error);
    }

    public static function suspend(
        ?string $event = null,
        ?array $match = null,
        ?string $poll = null,
        ?int $every = null,
        ?DateTimeInterface $timeout = null,
        ?string $onTimeout = null,
    ): self {
        return new self(
            type: 'suspend',
            event: $event,
            match: $match,
            poll: $poll,
            every: $every,
            timeout: $timeout,
            onTimeout: $onTimeout,
        );
    }

    public function succeeded(): bool
    {
        return $this->type === 'succeed';
    }

    public function failed(): bool
    {
        return $this->type === 'fail';
    }

    public function suspended(): bool
    {
        return $this->type === 'suspend';
    }
}
