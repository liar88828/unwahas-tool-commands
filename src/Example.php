<?php

declare(strict_types=1);

namespace Unwahas\Tool;

final class Example
{
    public function greet(string $name): string
    {
        return sprintf('Hello, %s!', $name);
    }
}
