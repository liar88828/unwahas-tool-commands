<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindFileLines extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:file-lines
        {--path=* : Paths to scan, relative to base_path}
        {--max=1000 : Max lines for regular PHP files}
        {--view-max=2000 : Max lines for Blade views}
        {--diff : Scan only uncommitted files in git}
        {--result : Save output to result file}';

    protected $description = 'List PHP files exceeding a maximum line count';

    /** @var array<int, string> */
    protected array $include = ['app', 'routes', 'database', 'config', 'resources/views'];

    public function handle(): int
    {
        $paths = $this->option('path') ?: $this->include;
        $max = (int) $this->option('max');
        $viewMax = (int) $this->option('view-max');
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;

        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $violations = [];

        foreach ($paths as $path) {
            $fullPath = base_path($path);

            if (! is_dir($fullPath)) {
                $this->warn("Skipping missing path: {$path}");

                continue;
            }

            $isView = str_starts_with($path, 'resources/views');
            $limit = $isView ? $viewMax : $max;

            $finder = (new Finder())->files()->in($fullPath)->name('*.php');

            foreach ($finder as $file) {
                if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getRealPath() ?: $file->getPathname())])) {
                    continue;
                }

                $fileLines = file($file->getRealPath());
                $lines = is_array($fileLines) ? count($fileLines) : 0;
                if ($lines > $limit) {
                    $violations[] = [$path . '/' . $file->getRelativePathname(), $lines, $limit];
                }
            }
        }

        $headers = ['File', 'Lines', 'Limit'];

        if (empty($violations)) {
            $summary = 'No files exceed their line limit.';
            $this->info($summary);
            $this->writeResultIfRequested($headers, $violations, $summary);

            return self::SUCCESS;
        }

        usort($violations, fn($a, $b) => $b[1] <=> $a[1]);
        $this->table($headers, $violations);
        $this->writeResultIfRequested($headers, $violations, count($violations) . ' file(s) exceed their line limit.');

        return self::FAILURE;
    }
}
