<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindLogging extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:logging
        {--js : Scan JS/TS files in resources/js for console logging calls}
        {--php : Scan PHP files in app for Log::* calls outside catch blocks}
        {--all : Scan both JS/TS and PHP files}
        {--diff : Scan only uncommitted files in git}
        {--result : Save output to result file}';

    protected $description = 'Find leftover JS console.* logs and PHP Log::* calls outside catch blocks';

    public function handle(): int
    {
        $scanAll = (bool) $this->option('all');
        $scanJs = $scanAll || (bool) $this->option('js');
        $scanPhp = $scanAll || (bool) $this->option('php');

        if (! $scanJs && ! $scanPhp) {
            $scanJs = true;
            $scanPhp = true;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $rows = [];

        if ($scanJs) {
            $rows = array_merge($rows, $this->scanJsDirectory(resource_path('js'), $diffFiles));
        }

        if ($scanPhp) {
            $rows = array_merge($rows, $this->scanPhpDirectory(app_path(), $diffFiles));
        }

        $headers = ['Type', 'File:Line', 'Call', 'Snippet'];

        if ($rows !== []) {
            $this->table($headers, $rows);
        }

        $count = count($rows);
        $summary = "{$count} logging call(s) found.";

        if ($count > 0) {
            $this->error($summary);
            $this->writeResultIfRequested($headers, $rows, $summary);

            return self::FAILURE;
        }

        $this->info('0 leftover logging calls found.');
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, true>|null  $diffFiles
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private function scanJsDirectory(string $directory, ?array $diffFiles = null): array
    {
        if (! File::isDirectory($directory)) {
            $this->warn("JS directory not found: {$directory}");

            return [];
        }

        $rows = [];

        foreach (File::allFiles($directory) as $file) {
            if (! in_array($file->getExtension(), ['js', 'jsx', 'ts', 'tsx'], true)) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $relativePath = 'resources/js/' . str_replace('\\', '/', $file->getRelativePathname());
            $lines = preg_split('/\r\n|\r|\n/', $file->getContents()) ?: [];
            $catchDepth = 0;
            $pendingCatch = false;

            foreach ($lines as $index => $line) {
                $trimmed = trim($line);
                $prevLine = $lines[$index - 1] ?? '';

                $inCatchAtStart = $catchDepth > 0;
                $codeWithoutStrings = $this->stripCommentsAndStrings($line);

                if (preg_match('/\bcatch\b/', $codeWithoutStrings) === 1) {
                    $pendingCatch = true;
                }

                if ($pendingCatch && str_contains($codeWithoutStrings, '{')) {
                    $catchDepth += $this->netBraceChange($codeWithoutStrings);
                    $pendingCatch = false;
                } elseif ($catchDepth > 0) {
                    $catchDepth = max(0, $catchDepth + $this->netBraceChange($codeWithoutStrings));
                }

                if ($inCatchAtStart || ($catchDepth > 0 && str_contains($codeWithoutStrings, 'catch'))) {
                    continue;
                }

                if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '*')) {
                    continue;
                }

                if ($this->shouldIgnoreLine($line, $prevLine)) {
                    continue;
                }

                if (preg_match('/\b(console\.(?:log|debug|info|warn|error))\s*\(([^)]*)\)/', $codeWithoutStrings, $match) === 1) {
                    if ($this->shouldIgnoreJsConsoleCall($match[1], $match[2], $codeWithoutStrings)) {
                        continue;
                    }

                    $rows[] = [
                        'JS',
                        "{$relativePath}:" . ($index + 1),
                        $match[1] . '()',
                        $this->truncateSnippet($trimmed),
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, true>|null  $diffFiles
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private function scanPhpDirectory(string $directory, ?array $diffFiles = null): array
    {
        if (! File::isDirectory($directory)) {
            $this->warn("PHP directory not found: {$directory}");

            return [];
        }

        $rows = [];

        foreach (File::allFiles($directory) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $relativePath = 'app/' . str_replace('\\', '/', $file->getRelativePathname());
            $lines = preg_split('/\r\n|\r|\n/', $file->getContents()) ?: [];
            $tokens = token_get_all($file->getContents());
            $rows = array_merge($rows, $this->findPhpLogsOutsideCatch($tokens, $lines, $relativePath));
        }

        return $rows;
    }

    /**
     * @param  array<int, string|array{0: int, 1: string, 2: int}>  $tokens
     * @param  array<int, string>  $lines
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private function findPhpLogsOutsideCatch(array $tokens, array $lines, string $relativePath): array
    {
        $rows = [];
        $count = count($tokens);
        $braceDepth = 0;
        $ignoredDepths = [];
        $waitingForIgnoredBrace = false;

        $logMethods = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $braceDepth++;
                if ($token === '{' && $waitingForIgnoredBrace) {
                    $ignoredDepths[] = $braceDepth;
                    $waitingForIgnoredBrace = false;
                }

                continue;
            }

            if ($token === '}') {
                if ($ignoredDepths !== [] && end($ignoredDepths) === $braceDepth) {
                    array_pop($ignoredDepths);
                }
                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }

            if (! is_array($token)) {
                continue;
            }

            [$id, $text, $lineNumber] = $token;

            if ($id === T_CATCH) {
                $waitingForIgnoredBrace = true;

                continue;
            }

            if ($id === T_IF && $this->isFailedResponseIfCondition($tokens, $i + 1)) {
                $waitingForIgnoredBrace = true;

                continue;
            }

            if ($ignoredDepths !== []) {
                continue;
            }

            $line = $lines[$lineNumber - 1] ?? '';
            $prevLine = $lines[$lineNumber - 2] ?? '';

            if ($this->shouldIgnoreLine($line, $prevLine)) {
                continue;
            }

            if ($id === T_STRING && $text === 'Log') {
                $nextIndex = $this->nextSignificantTokenIndex($tokens, $i + 1);
                if ($nextIndex !== null && is_array($tokens[$nextIndex]) && $tokens[$nextIndex][0] === T_DOUBLE_COLON) {
                    $methodIndex = $this->nextSignificantTokenIndex($tokens, $nextIndex + 1);
                    if ($methodIndex !== null && is_array($tokens[$methodIndex]) && $tokens[$methodIndex][0] === T_STRING) {
                        $method = strtolower($tokens[$methodIndex][1]);
                        if (in_array($method, $logMethods, true)) {
                            $rows[] = [
                                'PHP',
                                "{$relativePath}:{$lineNumber}",
                                "Log::{$tokens[$methodIndex][1]}()",
                                $this->truncateSnippet(trim($line)),
                            ];
                            $i = $methodIndex;
                        }
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * Detect `if ($response->failed())` or `if (! $response->successful())` guards.
     *
     * @param  array<int, string|array{0: int, 1: string, 2: int}>  $tokens
     */
    private function isFailedResponseIfCondition(array $tokens, int $start): bool
    {
        $openParen = $this->nextSignificantTokenIndex($tokens, $start);
        if ($openParen === null || $tokens[$openParen] !== '(') {
            return false;
        }

        $depth = 0;
        $condition = '';
        $count = count($tokens);

        for ($i = $openParen; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;

            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }

            $condition .= $text;
        }

        return preg_match('/->\s*failed\s*\(|!\s*\$[A-Za-z0-9_]+->\s*successful\s*\(/', $condition) === 1;
    }

    /**
     * @param  array<int, string|array{0: int, 1: string, 2: int}>  $tokens
     */
    private function nextSignificantTokenIndex(array $tokens, int $start): ?int
    {
        $count = count($tokens);

        for ($i = $start; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    private function stripCommentsAndStrings(string $line): string
    {
        $withoutStrings = preg_replace('/(["\'`])(?:\\\\.|(?!\1).)*\1/', '""', $line) ?? $line;

        return preg_replace('/\/\/.*$/', '', $withoutStrings) ?? $withoutStrings;
    }

    private function netBraceChange(string $code): int
    {
        return substr_count($code, '{') - substr_count($code, '}');
    }

    private function shouldIgnoreJsConsoleCall(string $call, string $args, string $codeWithoutStrings): bool
    {
        if ($call !== 'console.error') {
            return false;
        }

        if (preg_match('/\bonError\s*[:=]/', $codeWithoutStrings) === 1) {
            return true;
        }

        return preg_match('/\b(?:err|e|error|errors)\b/', $args) === 1;
    }

    private function shouldIgnoreLine(string $line, string $prevLine): bool
    {
        return $this->isLineIgnored([$prevLine, $line], 2, ['@ignore-logging']);
    }

    private function truncateSnippet(string $snippet, int $maxLength = 80): string
    {
        if (mb_strlen($snippet) <= $maxLength) {
            return $snippet;
        }

        return mb_substr($snippet, 0, $maxLength - 3) . '...';
    }
}
