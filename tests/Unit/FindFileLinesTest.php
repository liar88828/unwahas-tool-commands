<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindFileLinesTest extends TestCase
{
    public function testWarnsOnMissingPathAndUsesViewMaxForViews(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('resources/views/tall.blade.php', "<div>\n" . str_repeat("<p>line</p>\n", 15));

        $this->artisan('find:file-lines', [
            '--path' => ['resources/views', 'non-existent-dir'],
            '--view-max' => 10,
        ])
            ->expectsOutputToContain('Skipping missing path: non-existent-dir')
            ->expectsOutputToContain('tall.blade.php')
            ->assertExitCode(1);
    }
}
