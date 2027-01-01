<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

use Unwahas\Tool\Example;
use Unwahas\Tool\Facades\Tool;

final class ExampleTest extends TestCase
{
    public function testGreetReturnsFormattedMessage(): void
    {
        $example = new Example();

        self::assertSame('Hello, World!', $example->greet('World'));
    }

    public function testFacadeResolvesFromContainer(): void
    {
        self::assertSame('Hello, Laravel!', Tool::greet('Laravel'));
    }

    public function testConfigIsMerged(): void
    {
        self::assertSame('Hello', config('unwahas-tool-config.greeting'));
    }
}
