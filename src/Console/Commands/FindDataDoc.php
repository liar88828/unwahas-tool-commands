<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindDataDoc extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:data-doc {--path=app/Data : Folder to scan} {--fix : Rewrite files} {--diff : Scan only uncommitted files in git} {--result : Save output to result file}';

    protected $description = 'Report Collection/array promoted props without @param; --fix moves inline @var to constructor @param';

    public function handle(): int
    {
        // /** @var array<...>|null */ + optional #[Attr(...)] lines + public ?array $prop
        $inline = '/\/\*\*\s*@var\s+(?:array|Collection|list)<([^>]+)>(?:\|null)?\s*\*\/\s*((?:#\[(?:[^\]\'"]|\'[^\']*\'|"[^"]*")*\]\s*)*)public\s+(\??)(\w+)\s+\$(\w+)/';
        $ctor = '/((?:\/\*\*(?:(?!\*\/).)*\*\/\s*)?)public function __construct\s*\((.*?)\)\s*\{/s';
        $typed = '/public\s+(?:readonly\s+)?(\??(?:[\w\\\\]*Collection|array)(?:\|null)?)\s+\$(\w+)/';

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $preview = $this->isPreview();
        $fixed = 0;
        $missing = 0;
        $rows = [];

        foreach (Finder::create()->files()->in(base_path($this->option('path')))->name('*.php') as $file) {
            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getRealPath() ?: $file->getPathname())])) {
                continue;
            }

            $path = $file->getRelativePathname();
            $code = $new = $file->getContents();
            $printed = false;
            $head = function () use (&$printed, $path) {
                if (! $printed) {
                    $this->warn($path);
                    $printed = true;
                }
            };

            // 1. inline @var on promoted prop -> wrong place
            if (preg_match($inline, $new)) {
                $params = [];
                $new = preg_replace_callback($inline, function ($x) use (&$params) {
                    [, $inner, $attrs, $null, $container, $prop] = $x;
                    $inner = preg_match('/^\s*\w+\s*,/', $inner) ? trim($inner) : 'int, ' . trim($inner);
                    $params[] = "@param {$container}<{$inner}>" . ($null ? '|null' : '') . " \${$prop}";

                    return $attrs . "public {$null}{$container} \${$prop}";
                }, $new);

                $lines = collect($params)->map(fn($p) => "     * {$p}")->implode("\n");

                $new = preg_match('/\*\/\s*public function __construct/s', $new)
                    ? preg_replace('/(\/\*\*(?:(?!\*\/).)*?)\s*\*\/(\s*public function __construct)/s', "$1\n{$lines}\n     */$2", $new, 1)
                    : preg_replace('/public function __construct/', "/**\n{$lines}\n     */\n    public function __construct", $new, 1);

                $head();
                foreach ($params as $p) {
                    $this->line("  <fg=yellow>INLINE</>  {$p}");
                    $rows[] = [$path, 'INLINE', $p];
                }
                $fixed += count($params);
            }

            // 2. Collection/array promoted prop with no @param at all
            if (preg_match($ctor, $new, $c) && preg_match_all($typed, $c[2], $props, PREG_SET_ORDER)) {
                foreach ($props as [, $type, $prop]) {
                    if (preg_match('/@param\b[^$]*\$' . $prop . '\b/', $c[1])) {
                        continue;
                    }
                    $head();
                    $this->line("  <fg=red>MISSING</> {$type} \${$prop}");
                    $rows[] = [$path, 'MISSING', "{$type} \${$prop}"];
                    $missing++;
                }
            }

            if ($preview && $new !== $code) {
                $this->previewLocation(
                    $file->getRealPath() ?: $path,
                    $this->firstChangedLine($code, $new),
                    'would rewrite inline @var to @param',
                );
            } elseif ($this->option('fix') && ! $preview && $new !== $code) {
                file_put_contents($file->getRealPath(), $new);
            }
        }

        if (! $fixed && ! $missing) {
            $summary = 'Clean.';
            $this->info($summary);
            $this->writeResultIfRequested(['File', 'Issue', 'Detail'], $rows, $summary);

            return self::SUCCESS;
        }

        if ($fixed) {
            if ($preview) {
                $this->info("Preview: would fix {$fixed} inline @var. No files were modified.");
            } else {
                $this->info($this->option('fix') ? "Fixed {$fixed} inline @var." : "{$fixed} inline @var. Run with --fix to rewrite.");
            }
        }
        if ($missing) {
            $this->error("{$missing} Collection/array prop(s) without @param (add manually, type unknown).");
        }

        $this->writeResultIfRequested(['File', 'Issue', 'Detail'], $rows, "{$fixed} inline @var, {$missing} missing @param.");

        return $missing ? self::FAILURE : self::SUCCESS;
    }
}
