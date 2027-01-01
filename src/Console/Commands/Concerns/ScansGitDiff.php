<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands\Concerns;

use Illuminate\Support\Facades\Process;

trait ScansGitDiff
{
    /**
     * Collect uncommitted (staged, unstaged, and untracked) file paths from git.
     *
     * @return array<string, true>|null
     */
    protected function getUncommittedGitFiles(): ?array
    {
        $result = Process::path(base_path())->run('git status --porcelain');

        if (! $result->successful()) {
            $this->error('Failed to read uncommitted git files: ' . trim($result->errorOutput()));

            return null;
        }

        $files = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($result->output(), "\r\n")) ?: [];

        foreach ($lines as $line) {
            if ($line === '' || strlen($line) < 4) {
                continue;
            }

            $pathPart = trim(substr($line, 3));
            if (str_contains($pathPart, ' -> ')) {
                $parts = explode(' -> ', $pathPart);
                $pathPart = trim((string) end($parts));
            }

            $pathPart = trim($pathPart, '"');
            if ($pathPart !== '') {
                $files[str_replace('\\', '/', $pathPart)] = true;
            }
        }

        return $files;
    }

    /**
     * Normalize an absolute path to a forward-slash path relative to base_path().
     */
    protected function normalizeRelativePath(string $absolutePath): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';
        $normalized = str_replace('\\', '/', $absolutePath);

        if (str_starts_with($normalized, $base)) {
            return substr($normalized, strlen($base));
        }

        return $normalized;
    }
}
