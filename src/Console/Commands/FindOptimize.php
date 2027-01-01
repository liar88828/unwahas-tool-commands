<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindOptimize extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:optimize
        {--path=* : Folder relative to base_path, default: app}
        {--diff : Scan only uncommitted files in git}
        {--result : Save output to result file}';

    protected $description = "Find eager loads without column select, e.g. with(['jenisUjian']) -> with(['jenisUjian:id,...'])";

    public function handle(): int
    {
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $paths = (array) $this->option('path') ?: ['app'];
        $dirs = array_filter(array_map(fn($p) => base_path($p), $paths), 'is_dir');
        $total = 0;
        $rows = [];

        $allFiles = collect($dirs)->flatMap(fn(string $dir): array => File::allFiles($dir));

        foreach ($allFiles as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $src = $file->getContents();

            if ($this->isFileIgnored($src, ['@find-optimize-ignore'])) {
                continue;
            }

            $lines = explode("\n", $src);
            $len = strlen($src);
            $rel = str_replace('\\', '/', ltrim(str_replace(base_path(), '', $file->getPathname()), '\\/'));

            preg_match_all('/->(?:with|load|loadMissing)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE);

            foreach ($m[0] as [$match, $pos]) {
                $matchLine = substr_count(substr($src, 0, $pos), "\n") + 1;
                $linePrefix = substr($lines[$matchLine - 1], 0, $pos - (strrpos(substr($src, 0, $pos), "\n") === false ? 0 : strrpos(substr($src, 0, $pos), "\n") + 1));

                if ($this->isInComment($linePrefix)) {
                    continue;
                }

                $stack = '(';
                $rootArray = false;

                for ($i = $pos + strlen($match); $i < $len && $stack !== ''; $i++) {
                    $c = $src[$i];

                    if (in_array($c, ['(', '[', '{'], true)) {
                        if ($c === '[' && $stack === '(') {
                            $beforeBracket = rtrim(substr($src, max(0, $i - 20), min(20, $i)));
                            $rootArray = str_ends_with($beforeBracket, '(');
                        }

                        $stack .= $c;

                        continue;
                    }

                    if (in_array($c, [')', ']', '}'], true)) {
                        if ($c === ']' && $stack === '([') {
                            $rootArray = false;
                        }

                        $stack = substr($stack, 0, -1);

                        continue;
                    }

                    if ($c !== "'" && $c !== '"') {
                        continue;
                    }

                    // read the whole string literal
                    $end = $i + 1;
                    while ($end < $len && $src[$end] !== $c) {
                        if ($src[$end] === '\\') {
                            $end++;
                        }
                        $end++;
                    }

                    $str = substr($src, $i + 1, $end - $i - 1);
                    $next = ltrim(substr($src, $end + 1, 20));
                    $prev = rtrim(substr($src, max(0, $i - 10), min(10, $i)));
                    $at = $i;
                    $i = $end;

                    // only top-level items: with('x') or with(['x', 'y'])
                    $ok = ($stack === '(' && str_starts_with($next, ')'))
                        || ($stack === '([' && $rootArray && ($next === '' || $next[0] === ',' || $next[0] === ']'));

                    if (! $ok
                        || str_ends_with($prev, '=>')
                        || str_starts_with($next, '=>')
                        || str_contains($str, ':')
                        || ! preg_match('/^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*$/', $str)) {
                        continue;
                    }

                    $line = substr_count(substr($src, 0, $at), "\n") + 1;

                    if ($this->isLineIgnored($lines, $line, ['find:optimize-ignore'])) {
                        continue;
                    }

                    $total++;
                    $snippet = trim($lines[$line - 1]);
                    $suggestion = str_replace(
                        $c . $str . $c,
                        "{$c}{$str}{$c} → {$c}{$str}:id,...{$c}",
                        $snippet,
                    );
                    $rows[] = ["{$rel}:{$line}", $str, $suggestion];

                    $this->line("{$rel}:{$line}");
                    $this->line('    ' . str_replace(
                        $c . $str . $c,
                        "<fg=red>{$c}{$str}{$c}</> → <fg=green>{$c}{$str}:id,...{$c}</>",
                        OutputFormatter::escape($snippet),
                    ));
                }
            }
        }

        $headers = ['File:Line', 'Relation', 'Snippet'];

        if (! $total) {
            $summary = 'OK, all eager loads use select.';
            $this->info($summary);
            $this->writeResultIfRequested($headers, $rows, $summary);

            return self::SUCCESS;
        }

        $summary = "{$total} eager load(s) without select.";
        $this->newLine();
        $this->warn($summary);
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::FAILURE;
    }

    private function isInComment(string $linePrefix): bool
    {
        $trimmed = ltrim($linePrefix);

        return str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '#')
            || str_starts_with($trimmed, '/*')
            || str_starts_with($trimmed, '*')
            || str_contains($linePrefix, '//');
    }
}
