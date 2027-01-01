<?php

declare(strict_types=1);

namespace Unwahas\Tool\Facades;

use Illuminate\Support\Facades\Facade;
use Unwahas\Tool\Example;

/**
 * @method static string greet(string $name)
 *
 * @see \Unwahas\Tool\Example
 */
final class Tool extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Example::class;
    }
}
