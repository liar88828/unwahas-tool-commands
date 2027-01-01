<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindText extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:text {--less=30 : Max size (exclusive)} {--unit=px : px or rem} {--path=resources/js : Folder to scan} {--diff : Scan only uncommitted files in git} {--result : Save output to result file}';

    protected $description = 'Find Tailwind text sizes smaller than N (px or rem)';

    private const NAMED = [
        'xs' => 12, 'sm' => 14, 'base' => 16, 'lg' => 18, 'xl' => 20,
        '2xl' => 24, '3xl' => 30, '4xl' => 36, '5xl' => 48,
    ];

    public function handle(): int
    {
        $unit = strtolower($this->option('unit'));

        if (! in_array($unit, ['px', 'rem'])) {
            $this->error('--unit must be px or rem');

            return 1;
        }

        $max = (float) $this->option('less');
        $maxPx = $unit === 'rem' ? $max * 16 : $max;
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;

        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $rows = [];

        foreach (File::allFiles(base_path($this->option('path'))) as $file) {
            if (! in_array($file->getExtension(), ['tsx', 'jsx'])) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $code = $file->getContents();

            preg_match_all('/\btext-(?:\[(\d*\.?\d+)(px|rem)\]|(xs|sm|base|lg|xl|[2-5]xl))(?![\w-])/', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($m as $hit) {
                if ($this->hasIgnoreAtOffset($code, $hit[0][1])) {
                    continue;
                }

                if (isset($hit[1][0], $hit[2][0])) {
                    $px = (float) $hit[1][0] * ($hit[2][0] === 'rem' ? 16 : 1);
                } elseif (isset($hit[3][0])) {
                    $px = self::NAMED[$hit[3][0]];
                } else {
                    continue;
                }

                if ($px >= $maxPx) {
                    continue;
                }

                $rows[] = [
                    $file->getRelativePathname() . ':' . (substr_count($code, "\n", 0, $hit[0][1]) + 1),
                    $hit[0][0],
                    $unit === 'rem' ? round($px / 16, 3) . 'rem' : round($px, 2) . 'px',
                ];
            }
        }

        $headers = ['File:Line', 'Class', 'Size'];
        $summary = count($rows) . " size(s) below {$max}{$unit}.";
        $this->table($headers, $rows);
        $this->info($summary);
        $this->writeResultIfRequested($headers, $rows, $summary);

        return self::SUCCESS;
    }
}
