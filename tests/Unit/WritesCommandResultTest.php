<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests\Unit;

use Illuminate\Support\Facades\File;
use Unwahas\Tool\Tests\TestCase;

final class WritesCommandResultTest extends TestCase
{
    public function testResultOptionWritesReportFileToConfiguredPath(): void
    {
        $base = $this->useTempBasePath();
        $resultDir = $base . '/custom-results';
        config()->set('unwahas-tool-config.result_path', $resultDir);

        $this->writeTempFile('resources/js/pages/Demo.tsx', "const helperFn = (x: string) => {\n    return x;\n};\n");

        $this->artisan('find:helper', ['--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(1);

        $resultFile = $resultDir . '/FindHelper.txt';
        self::assertFileExists($resultFile);
        $contents = File::get($resultFile);
        self::assertStringContainsString('helperFn()', $contents);
        self::assertStringContainsString('1 inline helper(s) found.', $contents);
    }

    public function testResultOptionUsesDefaultStorageAppPath(): void
    {
        $this->useTempBasePath();
        $expectedDir = storage_path('app/tool-results');
        File::deleteDirectory($expectedDir);

        $this->writeTempFile('resources/js/pages/Demo.tsx', "const helperFn = (x: string) => {\n    return x;\n};\n");

        $this->artisan('find:helper', ['--result' => true])
            ->expectsOutputToContain('Saved result to')
            ->assertExitCode(1);

        $resultFile = $expectedDir . '/FindHelper.txt';
        self::assertFileExists($resultFile);
        self::assertSame($expectedDir, config('unwahas-tool-config.result_path'));

        File::deleteDirectory($expectedDir);
    }
}
