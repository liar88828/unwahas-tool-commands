<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\Process;
use Unwahas\Tool\Tests\TestCase;

final class ScansGitDiffTest extends TestCase
{
    public function testDiffOptionFiltersUncommittedFiles(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Changed.php', "<?php\n" . str_repeat("// line\n", 10));
        $this->writeTempFile('app/Unchanged.php', "<?php\n" . str_repeat("// line\n", 10));

        Process::fake([
            'git status --porcelain' => Process::result(output: " M app/Changed.php\n"),
        ]);

        $this->artisan('find:file-lines', ['--path' => ['app'], '--max' => 5, '--diff' => true])
            ->expectsOutputToContain('app/Changed.php')
            ->assertExitCode(1);
    }

    public function testDiffOptionHandlesRenamedAndQuotedGitPaths(): void
    {
        $this->useTempBasePath();
        $this->writeTempFile('app/Renamed.php', "<?php\n// ok\n");

        Process::fake([
            'git status --porcelain' => Process::result(output: "R  app/Old.php -> \"app/Renamed.php\"\n"),
        ]);

        $this->artisan('find:file-lines', ['--path' => ['app'], '--max' => 50, '--diff' => true])
            ->assertExitCode(0);
    }

    public function testDiffOptionFailsWhenGitCommandFails(): void
    {
        $this->useTempBasePath();

        Process::fake([
            'git status --porcelain' => Process::result(exitCode: 128, errorOutput: 'not a git repository'),
        ]);

        $this->artisan('find:file-lines', ['--path' => ['app'], '--diff' => true])
            ->expectsOutputToContain('Failed to read uncommitted git files')
            ->assertExitCode(1);
    }
}
