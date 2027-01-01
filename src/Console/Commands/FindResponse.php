<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindResponse extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:response
    {--controllers=app/Http/Controllers : Directory to scan for controllers}
    {--report : Show only rows with problems}
    {--diff : Scan only uncommitted controller files in git}
    {--result : Save output to result file}';

    protected $description = 'Scan controllers for non-standard JSON responses instead of $this->json(data:, message:, code: ResponseCode::...->httpCode())';

    public function handle(): int
    {
        $controllersDir = base_path((string) $this->option('controllers'));
        $reportOnly = (bool) $this->option('report');

        if (! File::isDirectory($controllersDir)) {
            $this->error("Controllers directory not found: {$controllersDir}");

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $finder = new Finder();
        $finder->files()->in($controllersDir)->name('*.php')->sortByName();

        $rows = [];
        $okCount = 0;
        $problemCount = 0;

        foreach ($finder as $file) {
            $absPath = $file->getRealPath();
            if ($absPath === false || basename($absPath) === 'Controller.php') {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($absPath)])) {
                continue;
            }

            $relPath = str_replace('\\', '/', $this->relativePath($absPath));
            $content = File::get($absPath);
            $findings = $this->scanFile($content);

            foreach ($findings as $finding) {
                if ($finding['status'] === 'OK') {
                    $okCount++;
                    if ($reportOnly) {
                        continue;
                    }
                } else {
                    $problemCount++;
                }

                $rows[] = [
                    "{$relPath}:{$finding['line']}",
                    $finding['method'],
                    $finding['call'],
                    $finding['status'],
                ];
            }
        }

        $headers = ['File:Line', 'Controller Method', 'Call', 'Status'];

        if ($rows === []) {
            $summary = $reportOnly ? 'All controller JSON responses follow the standard.' : 'No controller JSON responses found.';
            $this->info($summary);
            $this->writeResultIfRequested($headers, $rows, $summary);

            return self::SUCCESS;
        }

        $this->table($headers, $rows);

        $this->newLine();
        $this->line("Standard: <info>{$okCount}</info> | Non-standard: <comment>{$problemCount}</comment>");
        $this->writeResultIfRequested($headers, $rows, "Standard: {$okCount} | Non-standard: {$problemCount}");

        return $problemCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array{line: int, method: string, call: string, status: string}>
     */
    private function scanFile(string $content): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        $findings = [];

        if (! preg_match_all('/(?<!\w)(response\(\)\s*->json|\$this->jsonResponse|\$this->json)\s*\(/s', $content, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($matches[0] as $idx => $match) {
            $offset = $match[1];
            $callType = preg_replace('/\s+/', '', $matches[1][$idx][0]) ?? $matches[1][$idx][0];
            $line = substr_count(substr($content, 0, $offset), "\n") + 1;

            if ($this->isIgnoredLine($lines, $line)) {
                continue;
            }

            $method = $this->findEnclosingMethod($content, $offset);
            $args = $this->extractBalancedArgs($content, $offset + strlen($match[0]) - 1);

            if ($callType === 'response()->json') {
                $findings[] = [
                    'line' => $line,
                    'method' => $method,
                    'call' => 'response()->json(...)',
                    'status' => 'USE $this->json(data:, message:, code: ResponseCode::...->httpCode())',
                ];

                continue;
            }

            if ($callType === '$this->jsonResponse') {
                $findings[] = [
                    'line' => $line,
                    'method' => $method,
                    'call' => '$this->jsonResponse(...)',
                    'status' => 'OK',
                ];

                continue;
            }

            $issues = $this->validateStandardJsonCall($args);

            $findings[] = [
                'line' => $line,
                'method' => $method,
                'call' => '$this->json(...)',
                'status' => $issues === [] ? 'OK' : implode('; ', $issues),
            ];
        }

        return $findings;
    }

    /**
     * @return array<int, string>
     */
    private function validateStandardJsonCall(string $args): array
    {
        $issues = [];

        if (preg_match('/^\s*(?:data\s*:\s*)?\[\s*[\'"]data[\'"]\s*=>/s', $args)) {
            $issues[] = "DO NOT WRAP IN ['data' => ...]";
        }

        if (! preg_match('/\bdata\s*:/', $args)) {
            $issues[] = 'MISSING named arg data:';
        } else {
            $dataExpr = $this->extractNamedArgValue($args, 'data');

            if (str_contains($dataExpr, '->toArray()')) {
                $issues[] = "DO NOT USE ->toArray() in data:; use ['key' => ...]";
            } elseif (! preg_match('/^\[.*\]$/s', $dataExpr)) {
                $issues[] = "WRAP data: in [] or ['key' => ...]";
            } elseif (! preg_match('/^\[\s*\]$/s', $dataExpr) && ! str_contains($dataExpr, '=>')) {
                $issues[] = "USE associative ['key' => ...] in data:";
            }
        }

        if (! preg_match('/\bmessage\s*:/', $args)) {
            $issues[] = 'MISSING named arg message:';
        }

        if (! preg_match('/\bcode\s*:(?:(?!\b(?:data|message|success|cache)\s*:).)*?ResponseCode::[A-Z0-9_]+->httpCode\(\)/s', $args)) {
            $issues[] = 'MISSING code: ResponseCode::...->httpCode()';
        }

        return $issues;
    }

    private function extractNamedArgValue(string $args, string $name): string
    {
        if (! preg_match('/\b' . preg_quote($name, '/') . '\s*:\s*/', $args, $match, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $length = strlen($args);
        $parenDepth = 0;
        $bracketDepth = 0;
        $inSingle = false;
        $inDouble = false;
        $escaped = false;

        for ($i = $start; $i < $length; $i++) {
            $ch = $args[$i];

            if ($escaped) {
                $escaped = false;

                continue;
            }

            if ($ch === '\\' && ($inSingle || $inDouble)) {
                $escaped = true;

                continue;
            }

            if ($ch === "'" && ! $inDouble) {
                $inSingle = ! $inSingle;

                continue;
            }

            if ($ch === '"' && ! $inSingle) {
                $inDouble = ! $inDouble;

                continue;
            }

            if ($inSingle || $inDouble) {
                continue;
            }

            if ($ch === '(') {
                $parenDepth++;
            } elseif ($ch === ')') {
                $parenDepth--;
            } elseif ($ch === '[') {
                $bracketDepth++;
            } elseif ($ch === ']') {
                $bracketDepth--;
            } elseif ($ch === ',' && $parenDepth === 0 && $bracketDepth === 0) {
                return trim(substr($args, $start, $i - $start));
            }
        }

        return trim(substr($args, $start));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function isIgnoredLine(array $lines, int $lineNumber): bool
    {
        return $this->isLineIgnored($lines, $lineNumber);
    }

    private function findEnclosingMethod(string $content, int $offset): string
    {
        $before = substr($content, 0, $offset);
        if (preg_match_all('/function\s+([a-zA-Z0-9_]+)\s*\(/', $before, $matches)) {
            return end($matches[1]) ?: '-';
        }

        return '-';
    }

    private function extractBalancedArgs(string $content, int $openParenOffset): string
    {
        $length = strlen($content);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $escaped = false;

        for ($i = $openParenOffset; $i < $length; $i++) {
            $ch = $content[$i];

            if ($escaped) {
                $escaped = false;

                continue;
            }

            if ($ch === '\\' && ($inSingle || $inDouble)) {
                $escaped = true;

                continue;
            }

            if ($ch === "'" && ! $inDouble) {
                $inSingle = ! $inSingle;

                continue;
            }

            if ($ch === '"' && ! $inSingle) {
                $inDouble = ! $inDouble;

                continue;
            }

            if ($inSingle || $inDouble) {
                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($content, $openParenOffset + 1, $i - $openParenOffset - 1);
                }
            }
        }

        return substr($content, $openParenOffset + 1);
    }

    private function relativePath(string $absPath): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';
        $norm = str_replace('\\', '/', $absPath);

        if (str_starts_with($norm, $base)) {
            return substr($norm, strlen($base));
        }

        return $norm;
    }
}
