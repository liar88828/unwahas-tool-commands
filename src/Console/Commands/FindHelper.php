<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindHelper extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:helper
        {--view : Show detailed inline helper findings in a table}
        {--diff : Scan only uncommitted view/page files in git}
        {--pages=resources/js/pages : Directory to scan relative to base_path}
        {--result : Save output to result file}';

    protected $description = 'Find non-component helper functions and inline transformation helpers inside view/page files';

    public function handle(): int
    {
        $pagesDir = base_path((string) $this->option('pages'));

        if (! File::isDirectory($pagesDir)) {
            $this->error("Directory not found: {$pagesDir}");

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $rows = [];

        foreach (File::allFiles($pagesDir) as $file) {
            if (! in_array($file->getExtension(), ['ts', 'tsx', 'js', 'jsx'], true)) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $relativePath = str_replace('\\', '/', $file->getRelativePathname());
            $content = $file->getContents();
            $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];

            foreach ($lines as $index => $line) {
                $lineNumber = $index + 1;
                $trimmed = trim($line);
                $prevLine = $lines[$index - 1] ?? '';

                if ($this->isLineIgnored($lines, $lineNumber)) {
                    continue;
                }

                if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '*')) {
                    continue;
                }

                // 0. Re-exports of @/lib helpers from page/types files
                if (preg_match('/^export\s+\{([^}]+)\}\s+from\s+[\'"](@\/lib\/[^\'"]+)[\'"]/', $line, $m)) {
                    $rows[] = [
                        "{$relativePath}:{$lineNumber}",
                        'Helper Re-export',
                        trim($m[1]),
                        "Import directly from {$m[2]}",
                    ];

                    continue;
                }

                // 0b. Top-level constant arrays/objects that belong in @/lib/constant
                if (preg_match('/^(?:export\s+)?const\s+([A-Z][A-Z0-9_]*)\s*(?::[^=]+)?=\s*(?:\[|\{)/', $line, $m)) {
                    $rows[] = [
                        "{$relativePath}:{$lineNumber}",
                        'Local Constant',
                        $m[1],
                        'Move to @/lib/constant',
                    ];

                    continue;
                }

                // 1. Top-level or exported lowercase helper functions: function foo(...) / const foo = (...) =>
                if (preg_match('/^(?:export\s+)?(?:async\s+)?function\s+([a-z][A-Za-z0-9_]*)\s*\(/', $line, $m)) {
                    if (! $this->isComplexFunction($lines, $index)) {
                        $rows[] = [
                            "{$relativePath}:{$lineNumber}",
                            'Helper Function',
                            $m[1] . '()',
                            'Move to @/lib/formater or @/lib/utils',
                        ];
                    }

                    continue;
                }

                if (preg_match('/^(?:export\s+)?const\s+([a-z][A-Za-z0-9_]*)\s*=\s*(?:async\s+)?(?:\([^)]*\)|[A-Za-z0-9_]+)\s*(?::[^=]+)?=>/', $line, $m)) {
                    if (! $this->isComplexFunction($lines, $index)) {
                        $rows[] = [
                            "{$relativePath}:{$lineNumber}",
                            'Arrow Helper',
                            $m[1] . '()',
                            'Move to @/lib/formater or @/lib/utils',
                        ];
                    }

                    continue;
                }

                // 1b. Component-scoped pure formatter/calculator helpers (e.g. const formatRupiah = (...) =>)
                if (preg_match('/^\s+(?:async\s+)?function\s+((?:format|parse|convert|calculate)[A-Z][A-Za-z0-9_]*)\s*\(/', $line, $m)) {
                    $rows[] = [
                        "{$relativePath}:{$lineNumber}",
                        'Helper Function',
                        $m[1] . '()',
                        'Move to @/lib/formater or @/lib/utils',
                    ];

                    continue;
                }

                if (preg_match('/^\s+const\s+((?:format|parse|convert|calculate)[A-Z][A-Za-z0-9_]*)\s*=\s*(?:async\s+)?(?:\([^)]*\)|[A-Za-z0-9_]+)\s*(?::[^=]+)?=>/', $line, $m)) {
                    $rows[] = [
                        "{$relativePath}:{$lineNumber}",
                        'Arrow Helper',
                        $m[1] . '()',
                        'Move to @/lib/formater or @/lib/utils',
                    ];

                    continue;
                }

                // 2. Inline multi-step transformation helpers inside components (e.g. Intl.*, toLocaleDateString, URL.*, cookie.match)
                if (preg_match('/\b(?:new\s+Intl\.(?:DateTimeFormat|NumberFormat|RelativeTimeFormat)|document\.cookie\.match|URL\.createObjectURL)\b|\.(?:toLocaleDateString|toLocaleTimeString)\s*\(/', $line, $m)) {
                    $rows[] = [
                        "{$relativePath}:{$lineNumber}",
                        'Inline Utility',
                        $m[0],
                        'Extract to @/lib/formater or @/lib/utils',
                    ];

                    continue;
                }
            }
        }

        $headers = ['File:Line', 'Kind', 'Helper', 'Suggestion'];

        if ($this->option('view') || $rows !== []) {
            $this->table($headers, $rows);
        }

        $count = count($rows);
        $summary = "{$count} inline helper(s) found.";

        if ($count > 0) {
            $this->error($summary);
            $this->writeResultIfRequested($headers, $rows, $summary);

            return self::FAILURE;
        }

        $this->info('0 inline helpers found. All helpers are centralized.');
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::SUCCESS;
    }

    /**
     * Skip complex domain functions (multi-line object signatures/return types or bodies > 20 lines).
     *
     * @param  array<int, string>  $lines
     */
    private function isComplexFunction(array $lines, int $startIndex): bool
    {
        $signatureLine = $lines[$startIndex] ?? '';

        if (preg_match('/\):\s*\{\s*$/', $signatureLine) === 1 || mb_strlen($signatureLine) > 120) {
            return true;
        }

        $maxLines = 20;
        $totalLines = count($lines);

        for ($i = $startIndex + 1; $i < $totalLines && $i <= $startIndex + $maxLines; $i++) {
            if (preg_match('/^\}/', $lines[$i]) === 1) {
                return false;
            }
        }

        return true;
    }
}
