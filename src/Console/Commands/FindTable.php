<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindTable extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:table {--report : Show only tables missing the length check} {--th-less= : Only OK tables with fewer than N sortable TH (field=) headers} {--th-more= : Only OK tables with more than N sortable TH (field=) headers} {--diff : Scan only uncommitted controller or page files in git} {--controllers=app/Http/Controllers} {--pages=resources/js/pages} {--result : Save output to result file}';

    protected $description = 'Find Inertia list props whose table has no .length === 0 empty-state';

    public function handle(): int
    {
        $pagesDir = base_path($this->option('pages'));
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;

        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $rows = [];
        $thLess = $this->option('th-less') !== null ? (int) $this->option('th-less') : null;
        $thMore = $this->option('th-more') !== null ? (int) $this->option('th-more') : null;
        $thFilter = $thLess !== null || $thMore !== null;

        foreach (File::allFiles(base_path($this->option('controllers'))) as $file) {
            $controllerChanged = $diffFiles !== null && isset($diffFiles[$this->normalizeRelativePath($file->getPathname())]);
            $code = $file->getContents();

            if (! preg_match_all('/Inertia::render\(\s*[\'"]([^\'"]+)[\'"]/', $code, $renders, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($renders[1] as $i => [$page, $offset]) {
                if ($this->hasIgnoreAtOffset($code, $offset)) {
                    continue;
                }

                $end = $renders[0][$i + 1][1] ?? strlen($code);
                $segment = substr($code, $offset, $end - $offset);

                preg_match_all('/[\'"](\w+)[\'"]\s*=>\s*(.+)/', $segment, $props, PREG_SET_ORDER);

                $pageFile = $this->findPage($pagesDir, $page);
                $pageChanged = $diffFiles !== null && $pageFile !== null && isset($diffFiles[$this->normalizeRelativePath($pageFile)]);

                if ($diffFiles !== null && ! $controllerChanged && ! $pageChanged) {
                    continue;
                }

                $tsx = $pageFile ? File::get($pageFile) : null;
                $line = substr_count($code, "\n", 0, $offset) + 1;
                $ctrl = str_replace('\\', '/', $file->getRelativePathname()) . ':' . $line;

                foreach ($props as $p) {
                    [$key, $value] = [$p[1], $p[2]];

                    if (! preg_match('/Inertia::scroll|Inertia::defer|Inertia::merge|getData|paginate|->get\(/', $value)) {
                        continue;
                    }

                    if ($tsx === null) {
                        $rows[] = [$ctrl, $page, $key, 'page file not found', '-'];

                        continue;
                    }

                    if (! preg_match('/\b' . $key . '\b/', $tsx)) {
                        continue; // prop not used in page
                    }

                    if (! preg_match('/<(TB|tbody|TableBody)\b/', $tsx)) {
                        continue; // no table in page
                    }

                    $k = preg_quote($key, '/');
                    $hasLength = preg_match(
                        '/\b' . $k . '(\.data)?\.length\s*(===?|<=?|>=?|!==?)\s*[01]\b|!\s*' . $k . '(\.data)?\.length\b/',
                        $tsx,
                    );

                    $thCount = preg_match_all('/<TH\b[^>]*\bfield=/', $tsx);

                    if ($thFilter) {
                        if (! $hasLength) {
                            continue; // only OK tables
                        }

                        if ($thLess !== null && $thCount >= $thLess) {
                            continue;
                        }

                        if ($thMore !== null && $thCount <= $thMore) {
                            continue;
                        }
                    } elseif ($hasLength && $this->option('report')) {
                        continue;
                    }

                    $rows[] = [$ctrl, $page, $key, $hasLength ? 'OK' : 'MISSING', $thCount];
                }
            }
        }

        $headers = ['Controller:Line', 'Page', 'Prop', 'Length check', 'TH field'];
        $this->table($headers, $rows);

        if ($thFilter) {
            $summary = count($rows) . ' OK table(s) matched the TH filter.';
        } else {
            $missing = count(array_filter($rows, fn($r) => $r[3] !== 'OK'));
            $summary = count($rows) . " row(s), {$missing} missing.";
        }

        $this->info($summary);
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::SUCCESS;
    }

    private function findPage(string $dir, string $page): ?string
    {
        foreach (['tsx', 'jsx'] as $ext) {
            $path = $dir . '/' . $page . '.' . $ext;

            if (File::exists($path)) {
                return $path;
            }
        }

        return null;
    }
}
