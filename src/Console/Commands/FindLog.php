<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use Unwahas\Tool\Console\Commands\Concerns\ScansGitDiff;

class FindLog extends Command
{
    use ScansGitDiff;

    protected $signature = 'find:log
        {--test : Also report models without a matching *Test.php file}
        {--diff : Scan only uncommitted model files in git}';

    protected $description = 'Report models that do not use the LogsActivity trait';

    public function handle(): int
    {
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $noLog = [];
        $noTest = [];

        $tests = $this->option('test')
            ? collect(File::allFiles(base_path('tests')))->map(fn ($f) => $f->getFilename())->all()
            : [];

        foreach (File::allFiles(app_path('Models')) as $file) {
            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }
            $class = 'App\\Models\\'.str_replace(
                ['/', '\\', '.php'],
                ['\\', '\\', ''],
                $file->getRelativePathname()
            );

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $ref = new ReflectionClass($class);

            if ($ref->isAbstract() || str_contains((string) $ref->getDocComment(), '@ignore-log')) {
                continue;
            }

            $hasLog = collect(class_uses_recursive($class))
                ->contains(fn ($trait) => class_basename($trait) === 'LogsActivity');

            if (! $hasLog) {
                $noLog[] = [$class, $file->getRelativePathname()];
            }

            if ($this->option('test') && ! in_array(class_basename($class).'Test.php', $tests, true)) {
                $noTest[] = [$class, $file->getRelativePathname()];
            }
        }

        if ($noLog) {
            $this->warn(count($noLog).' model(s) without LogsActivity:');
            $this->table(['Model', 'File'], $noLog);
        } else {
            $this->info('All models use LogsActivity.');
        }

        if ($this->option('test')) {
            if ($noTest) {
                $this->warn(count($noTest).' model(s) without a test file:');
                $this->table(['Model', 'File'], $noTest);
            } else {
                $this->info('All models have a test file.');
            }
        }

        return ($noLog || $noTest) ? self::FAILURE : self::SUCCESS;
    }
}
