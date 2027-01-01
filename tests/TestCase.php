<?php

declare(strict_types=1);

namespace Unwahas\Tool\Tests;

use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;
use Unwahas\Tool\ToolServiceProvider;

abstract class TestCase extends Orchestra
{
    protected ?string $tempBasePath = null;

    protected function tearDown(): void
    {
        if ($this->tempBasePath !== null && is_dir($this->tempBasePath)) {
            File::deleteDirectory($this->tempBasePath);
            $this->tempBasePath = null;
        }

        parent::tearDown();
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ToolServiceProvider::class,
        ];
    }

    /**
     * Create an isolated temporary Laravel base path for command tests.
     */
    protected function useTempBasePath(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'unwahas_tool_test_' . bin2hex(random_bytes(6));

        File::ensureDirectoryExists($dir . '/app/Http/Controllers');
        File::ensureDirectoryExists($dir . '/app/Models');
        File::ensureDirectoryExists($dir . '/app/Data');
        File::ensureDirectoryExists($dir . '/resources/views');
        File::ensureDirectoryExists($dir . '/resources/js/pages');
        File::ensureDirectoryExists($dir . '/routes');
        File::ensureDirectoryExists($dir . '/tests');
        File::ensureDirectoryExists($dir . '/config');

        $this->app->setBasePath($dir);
        $this->tempBasePath = $dir;

        return $dir;
    }

    protected function writeTempFile(string $relativePath, string $contents): string
    {
        $base = $this->tempBasePath ?? $this->useTempBasePath();
        $fullPath = $base . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);

        File::ensureDirectoryExists(dirname($fullPath));
        File::put($fullPath, $contents);

        return $fullPath;
    }
}
