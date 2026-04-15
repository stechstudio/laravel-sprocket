<?php

namespace STS\Sprocket\Facades;

use Illuminate\Support\Facades\Facade;
use STS\Sprocket\SprocketManager;

/**
 * @mixin SprocketManager
 */
class Sprocket extends Facade
{
    protected static function getFacadeAccessor()
    {
        return SprocketManager::class;
    }
}
