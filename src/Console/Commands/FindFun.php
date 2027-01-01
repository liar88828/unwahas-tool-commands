<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindFun extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:fun
    {--model=* : Only check these model(s), e.g. --model=Soal --model=MasterSoal}
    {--only : Model files only, skip references in controllers/views/routes/tests}
    {--fix : Rename declarations and ->usages to camelCase}
    {--resolve : Also rename string usages in with/load/whereHas/etc (implies --fix)}
    {--diff : Scan only uncommitted files in git}
    {--result : Save output to result file}';

    protected $description = 'Find snake_case Eloquent relation methods in app/Models and their usages';

    private const REL = 'BelongsToMany|BelongsTo|HasManyThrough|HasOneThrough|HasMany|HasOne|MorphToMany|MorphMany|MorphOne|MorphTo';

    private const LOADERS = 'with|withWhereHas|load|loadMissing|loadCount|withCount|withExists|withSum|withAvg|withMin|withMax|has|orHas|doesntHave|orDoesntHave|whereHas|orWhereHas|whereDoesntHave|orWhereDoesntHave|whereRelation|orWhereRelation';

    public function handle(): int
    {
        $resolve = (bool) $this->option('resolve');
        $preview = $this->isPreview();
        $fix = $resolve || $this->option('fix') || $preview;
        $onlyModels = (bool) $this->option('only');
        $found = [];

        $only = array_values(array_filter(
            array_map(fn($m) => strtolower((string) $m), (array) $this->option('model')),
        ));

        if ($this->input->hasParameterOption('--model') && ! $only) {
            $this->error('Use --model=Name, e.g. --model=Biaya');

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $this->info('Declarations:');

        foreach (File::allFiles(app_path('Models')) as $file) {
            if ($only && ! in_array(strtolower($file->getFilenameWithoutExtension()), $only, true)) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $modelLines = $this->lines($file->getPathname());
            foreach ($modelLines as $i => $text) {
                if ($this->isLineIgnored($modelLines, $i + 1)) {
                    continue;
                }

                if (preg_match('/function\s+([a-z0-9]+(?:_[a-z0-9]+)+)\s*\(\s*\)\s*:\s*(?:' . self::REL . ')\b/', $text, $m)) {
                    $found[$m[1]] = Str::camel($m[1]);
                    $this->out($file->getPathname(), $i + 1, $text, $m[1]);
                }
            }
        }

        if (! $found) {
            $summary = 'OK, no snake_case relations.';
            $this->info($summary);
            $this->writeResultIfRequested(['Old Relation', 'CamelCase'], [], $summary);

            return self::SUCCESS;
        }

        $resultRows = array_map(
            static fn(string $old, string $new): array => [$old, $new],
            array_keys($found),
            array_values($found),
        );

        if ($onlyModels && ! $fix) {
            $summary = count($found) . ' relation(s) found in models. Run with --fix to rename.';
            $this->newLine();
            $this->warn($summary);
            $this->writeResultIfRequested(['Old Relation', 'CamelCase'], $resultRows, $summary);

            return self::FAILURE;
        }

        $dirs = $onlyModels
            ? [app_path('Models')]
            : array_filter([app_path(), resource_path('views'), base_path('routes'), base_path('tests'), database_path()], 'is_dir');

        $this->newLine();
        $this->info($preview ? 'Preview changes (no files modified):' : ($fix ? 'Fixed usages:' : 'Usages:'));

        $manual = [];

        $allFiles = collect($dirs)->flatMap(fn(string $dir): array => File::allFiles($dir));

        foreach ($allFiles as $file) {
            if (! Str::endsWith($file->getFilename(), '.php')) {
                continue;
            }

            $path = $file->getPathname();
            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($path)])) {
                continue;
            }

            $lines = $this->lines($path);
            $changed = false;

            foreach ($lines as $i => $text) {
                $isLoader = (bool) preg_match('/\b(?:' . self::LOADERS . ')\s*\(/', $text);

                foreach ($found as $old => $new) {
                    $code = '/(function\s+|->|::)' . $old . '\b/';
                    $str = '/([\'"])[^\'"]*(?<!\w)' . $old . '(?!\w)[^\'"]*\1/';
                    $before = $text;
                    $hit = false;

                    if (preg_match($code, $text)) {
                        $hit = true;
                        if ($fix) {
                            $text = preg_replace($code, '$1' . $new, $text);
                        }
                    }

                    if (preg_match($str, $text)) {
                        if ($resolve && $isLoader) {
                            $text = preg_replace_callback(
                                $str,
                                fn(array $m): string => (string) preg_replace('/(?<!\w)' . $old . '(?!\w)/', $new, $m[0]),
                                $text,
                            );
                            $hit = true;
                        } else {
                            $manual[] = [$path, $i + 1, $text, $old];
                        }
                    }

                    if ($hit) {
                        $this->out($path, $i + 1, $before, $old);
                        if ($text !== $before) {
                            $this->line('  → ' . trim(OutputFormatter::escape($text)));
                            $lines[$i] = $text;
                            $changed = true;
                        }
                    }
                }
            }

            if ($changed && ! $preview) {
                File::put($path, implode("\n", $lines));
            }
        }

        if ($manual) {
            $this->newLine();
            $this->warn('String usages left unchanged (check manually' . ($resolve ? ', not inside with/load/whereHas' : ', use --resolve') . '):');
            foreach ($manual as [$p, $l, $t, $o]) {
                $this->out($p, $l, $t, $o);
            }
        }

        if ($preview) {
            $summary = 'Preview mode: no files were modified.';
            $this->newLine();
            $this->info($summary);
            $this->writeResultIfRequested(['Old Relation', 'CamelCase'], $resultRows, $summary);

            return self::SUCCESS;
        }

        if (! $fix) {
            $summary = count($found) . ' relation(s) found. Run with --fix or --resolve.';
            $this->newLine();
            $this->warn($summary);
            $this->writeResultIfRequested(['Old Relation', 'CamelCase'], $resultRows, $summary);

            return self::FAILURE;
        }

        $this->writeResultIfRequested(['Old Relation', 'CamelCase'], $resultRows, count($found) . ' relation(s) processed.');

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function lines(string $path): array
    {
        return explode("\n", File::get($path)); // keeps \r, so CRLF is preserved on Windows
    }

    private function rel(string $path): string
    {
        return str_replace('\\', '/', ltrim(str_replace(base_path(), '', $path), '\\/'));
    }

    private function out(string $path, int $line, string $text, string $old): void
    {
        $this->line($this->rel($path) . ':' . $line);
        $this->line('    ' . str_replace($old, "<fg=red>{$old}</>", trim(OutputFormatter::escape($text))));
    }
}
