<?php

namespace STS\Sprocket\Contracts;

use STS\Sprocket\Values\Context;
use STS\Sprocket\Values\Result;

interface Step
{
    public function handle(Context $context): Result;
}
