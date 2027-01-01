<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use PhpToken;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindTryCatch extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:tryCatch
        {path=app/Http/Controllers : File or directory to scan (relative to base path)}
        {--all : Include protected/private methods}
        {--ignore=* : Method names to skip}
        {--diff : Scan only uncommitted PHP files in git}
        {--result : Save output to result file}';

    protected $description = 'Report methods that have no try/catch block';

    public function handle(): int
    {
        $path = base_path($this->argument('path'));

        if (! file_exists($path)) {
            $this->error("Path not found: {$this->argument('path')}");

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $files = is_file($path)
            ? [new SplFileInfo($path)]
            : Finder::create()->files()->in($path)->name('*.php')->sortByName();

        $rows = [];

        foreach ($files as $file) {
            $realPath = $file->getRealPath();
            if ($realPath === false) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($realPath)])) {
                continue;
            }

            foreach ($this->scan($realPath) as $hit) {
                $rows[] = [
                    str_replace(base_path() . DIRECTORY_SEPARATOR, '', $realPath),
                    $hit['class'],
                    $hit['method'],
                    $hit['line'],
                ];
            }
        }

        $headers = ['File', 'Class', 'Method', 'Line'];

        if (! $rows) {
            $summary = 'All scanned methods have try/catch.';
            $this->info($summary);
            $this->writeResultIfRequested($headers, $rows, $summary);

            return self::SUCCESS;
        }

        $summary = count($rows) . ' method(s) without try/catch.';
        $this->table($headers, $rows);
        $this->warn($summary);
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::FAILURE;
    }

    /**
     * @return list<array{class: string, method: string, line: int}>
     */
    private function scan(string $file): array
    {
        $content = file_get_contents($file);
        if (! is_string($content)) {
            return [];
        }

        $tokens = PhpToken::tokenize($content);
        $count = count($tokens);
        $ignore = array_merge(['__construct'], (array) $this->option('ignore'));
        $modifiers = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL];
        $class = null;
        $found = [];

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            if ($t->is(T_CLASS)) {
                $p = $this->prev($tokens, $i);
                $n = $this->next($tokens, $i, $count);

                if (($p === null || ! $tokens[$p]->is([T_DOUBLE_COLON, T_NEW])) && $n !== null && $tokens[$n]->is(T_STRING)) {
                    if ($this->hasIgnoreBeforeToken($tokens, $i)) {
                        return [];
                    }

                    $class = $tokens[$n]->text;
                }

                continue;
            }

            if (! $t->is(T_FUNCTION) || $class === null) {
                continue;
            }

            $n = $this->next($tokens, $i, $count);

            if ($n !== null && $tokens[$n]->text === '&') {
                $n = $this->next($tokens, $n, $count);
            }

            // closures have no name
            if ($n === null || ! preg_match('/^\w+$/', $tokens[$n]->text)) {
                continue;
            }

            $name = $tokens[$n]->text;
            $isPublic = true;

            if ($this->hasIgnoreBeforeToken($tokens, $i)) {
                continue;
            }

            for ($j = $this->prev($tokens, $i); $j !== null && $tokens[$j]->is($modifiers); $j = $this->prev($tokens, $j)) {
                if ($tokens[$j]->is([T_PROTECTED, T_PRIVATE])) {
                    $isPublic = false;
                }
            }

            // find body start; ';' means abstract/interface method
            $open = null;

            for ($j = $n + 1; $j < $count; $j++) {
                if ($tokens[$j]->text === '{') {
                    $open = $j;
                    break;
                }
                if ($tokens[$j]->text === ';') {
                    break;
                }
            }

            if ($open === null) {
                continue;
            }

            $depth = 0;
            $hasTry = false;

            for ($j = $open; $j < $count; $j++) {
                $tk = $tokens[$j];

                if ($tk->text === '{' || $tk->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($tk->text === '}') {
                    $depth--;
                } elseif ($tk->is(T_TRY)) {
                    $hasTry = true;
                }

                if ($depth === 0) {
                    break;
                }
            }

            $i = $j;

            if ($hasTry || in_array($name, $ignore, true) || (! $isPublic && ! $this->option('all'))) {
                continue;
            }

            $found[] = ['class' => $class, 'method' => $name, 'line' => $tokens[$n]->line];
        }

        return $found;
    }

    /**
     * @param  array<int, PhpToken>  $tokens
     */
    private function hasIgnoreBeforeToken(array $tokens, int $index): bool
    {
        for ($j = $index - 1; $j >= 0; $j--) {
            $tok = $tokens[$j];

            if ($tok->is([T_WHITESPACE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY])) {
                continue;
            }

            if ($tok->is([T_COMMENT, T_DOC_COMMENT])) {
                if (str_contains($tok->text, '@ignore-FindTryCatch')) {
                    return true;
                }

                continue;
            }

            break;
        }

        return false;
    }

    /**
     * @param  array<int, PhpToken>  $tokens
     */
    private function prev(array $tokens, int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (! $tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    /**
     * @param  array<int, PhpToken>  $tokens
     */
    private function next(array $tokens, int $i, int $count): ?int
    {
        for ($j = $i + 1; $j < $count; $j++) {
            if (! $tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }
}
