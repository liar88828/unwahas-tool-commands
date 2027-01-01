<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

use Illuminate\Support\Facades\Artisan;

final class CommandsTest extends TestCase
{
    /**
     * @return array<int, array{0: string}>
     */
    public static function commandNamesProvider(): array
    {
        return [
            ['find:blade-class'],
            ['find:file-lines'],
            ['find:fun'],
            ['find:data-doc'],
            ['find:dto'],
            ['find:dto-ts'],
            ['find:enum-filter'],
            ['find:enum-sort'],
            ['find:helper'],
            ['find:layout'],
            ['find:log'],
            ['find:logging'],
            ['find:model-optimize'],
            ['find:optimize'],
            ['find:response'],
            ['find:sort'],
            ['find:table'],
            ['find:test'],
            ['find:text'],
            ['find:tryCatch'],
            ['find:inertia-props'],
        ];
    }

    /**
     * @dataProvider commandNamesProvider
     */
    public function testCommandIsRegistered(string $commandName): void
    {
        $commands = Artisan::all();

        self::assertArrayHasKey($commandName, $commands);
    }

    /**
     * @dataProvider commandNamesProvider
     */
    public function testCommandImplementsResultOption(string $commandName): void
    {
        $commands = Artisan::all();

        self::assertArrayHasKey($commandName, $commands);
        self::assertTrue(
            $commands[$commandName]->getDefinition()->hasOption('result'),
            "Command [{$commandName}] must implement the --result option.",
        );
    }
}
