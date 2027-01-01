<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindTextTest extends TestCase
{
    public function testSupportsRemUnitAndRejectsInvalidUnit(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/js/pages/Small.tsx', '<p className="text-[0.75rem] text-3xl">hi</p>');

        $this->artisan('find:text', ['--unit' => 'rem', '--less' => 1])
            ->expectsOutputToContain('0.75rem')
            ->assertExitCode(0);

        $this->artisan('find:text', ['--unit' => 'em'])
            ->expectsOutputToContain('--unit must be px or rem')
            ->assertExitCode(1);
    }
}
