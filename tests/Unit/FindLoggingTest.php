<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Unwahas\Tool\Tests\TestCase;

final class FindLoggingTest extends TestCase
{
    public function testIgnoresLogsInsideCatchAndFailedResponseGuards(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('resources/js/app.ts', <<<'TS'
try {
    doSomething();
}
catch (err) {
    console.log(err);
}
// @ignore-logging
console.warn('ignored');
TS);

        $this->writeTempFile('app/Service.php', <<<'PHP'
<?php

class Service
{
    public function run(): void
    {
        try {
            // work
        } catch (\Throwable $e) {
            Log::error($e->getMessage());
        }

        if ($response->failed()) {
            Log::warning('failed response');
        }
    }
}
PHP);

        $this->artisan('find:logging', ['--all' => true])
            ->expectsOutputToContain('0 leftover logging calls found.')
            ->assertExitCode(0);
    }

    public function testFlagsJsConsoleAndPhpLogCallsOutsideCatch(): void
    {
        $this->useTempBasePath();

        $this->writeTempFile('resources/js/debug.tsx', "console.debug('leak');\n");
        $this->writeTempFile('app/Leak.php', "<?php\nLog::debug('leak');\n");

        $this->artisan('find:logging', ['--js' => true])
            ->expectsOutputToContain('console.debug()')
            ->assertExitCode(1);

        $this->artisan('find:logging', ['--php' => true])
            ->expectsOutputToContain('Log::debug()')
            ->assertExitCode(1);
    }
}
