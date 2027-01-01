<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\{Collection, Str};
use ReflectionEnum;
use ReflectionEnumBackedCase;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindSort extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:sort
        {--only= : Only check view names containing this text}
        {--class : Only show views whose class does not exist}
        {--view : Only show classes whose view does not exist}
        {--skip-view : Skip views that are not related to any class}
        {--skip-ok : Hide rows with OK status}
        {--view-inertia : Also check every <TH field> in Inertia pages (.tsx/.jsx) is in the controller method allowedSorts}
        {--enum : Also check Inertia controllers sort by an enum (literal arrays are warned) and the page imports it}
        {--enum-strict : Check controller, view and test together (--view-inertia --enum --test-inertia); literal allowedSorts arrays and string-listed sorts in tests fail}
        {--path=* : Extra directories to scan for classes (besides app/ and module folders)}
        {--test : Also check each Livewire class has an allowed_sorts test covering every allowed sort}
        {--test-inertia : Also check each Inertia controller method (Class@method) has an allowed_sorts test}
        {--sort-param=sort : Query param sent by generated Inertia tests (--test-fix)}
        {--test-fix : Automatically append missing allowed_sorts test methods to test files}
        {--diff : Scan only uncommitted controller, view, or test files in git}
        {--result : Save output to result file}';

    protected $description = 'Check that sortable headers (<x-sort-th> / Inertia <TH field>) are in allowedSorts of tableFilters()/requestFilter(), and that allowed_sorts tests cover them';

    /** @var Collection<string, string> view name => source */
    private Collection $views;

    /** @var array<string, string> view name => absolute path */
    private array $viewPaths = [];

    /** @var array<string, true>|null */
    private ?array $diffFiles = null;

    /** @var Collection<string, array{source: string, allowed: string[], methods: array<string, string[]>, renders: array<string, string[]>, enums: array<string, string[]>, fqcn: ?string}> class file => data */
    private Collection $classes;

    public function handle(): int
    {
        $this->diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $this->diffFiles === null) {
            return self::FAILURE;
        }

        $this->views = $this->collectViews();
        $this->classes = $this->collectClasses();

        $only = $this->option('only');
        $rows = [];
        $claimed = [];

        // 1. Classes first, then the views they reference.
        foreach ($this->classes as $file => $data) {
            $path = Str::after($file, base_path() . DIRECTORY_SEPARATOR);
            $classChanged = $this->isInDiff($file);

            $sortViews = $this->relatedViews($data['source'])
                ->filter(fn($name) => str_contains($this->views[$name], '<x-sort-th'))
                ->filter(fn($name) => ! $only || str_contains($name, $only));

            $anyViewChanged = $sortViews->contains(fn($name): bool => isset($this->viewPaths[$name]) && $this->isInDiff($this->viewPaths[$name]));
            if ($this->diffFiles !== null && ! $classChanged && ! $anyViewChanged) {
                continue;
            }

            preg_match_all('/\bview\(\s*[\'"]([^\'"]+)[\'"]/', $data['source'], $m);
            foreach (array_unique($m[1]) as $ref) {
                if (! $this->views->has($ref) && ! view()->exists($ref)) {
                    $rows[] = [$ref, $path, '<comment>NO VIEW</comment>', 'view does not exist'];
                }
            }

            foreach ($sortViews as $name) {
                $claimed[$name] = true;
                $fields = $this->viewFields($this->views[$name]);
                $missing = array_diff($fields, $data['allowed']);
                $unused = array_diff($data['allowed'], $fields);

                $rows[] = [
                    $name,
                    $path,
                    $missing ? '<error>FAIL</error>' : '<info>OK</info>',
                    trim(
                        ($missing ? 'missing: ' . implode(', ', $missing) . '. ' : '') .
                        ($unused ? 'unused: ' . implode(', ', $unused) : ''),
                    ),
                ];
            }
        }

        // 2. Sort views no class points at (skipped with --skip-view).
        if (! $this->option('skip-view')) {
            foreach ($this->views as $name => $source) {
                if (isset($claimed[$name]) || ! str_contains($source, '<x-sort-th') || ($only && ! str_contains($name, $only))) {
                    continue;
                }

                if ($this->diffFiles !== null && (! isset($this->viewPaths[$name]) || ! $this->isInDiff($this->viewPaths[$name]))) {
                    continue;
                }

                $rows[] = [$name, '-', '<error>NO CLASS</error>', 'no class with tableFilters() references this view'];
            }
        }

        $kinds = array_filter([
            $this->option('class') ? 'NO CLASS' : null,
            $this->option('view') ? 'NO VIEW' : null,
        ]);

        if ($kinds) {
            $rows = array_values(array_filter($rows, fn($r) => in_array(strip_tags($r[2]), $kinds, true)));
        }

        $total = count($rows);

        if ($this->option('skip-ok')) {
            $rows = array_values(array_filter($rows, fn($r) => strip_tags($r[2]) !== 'OK'));
        }

        if ($rows) {
            $this->table(['View', 'Class', 'Status', 'Detail'], $rows);
        } else {
            $this->info($kinds ? 'Nothing found.' : ($total ? 'All OK.' : 'No sortable views or classes found.'));
        }

        // A missing view is only a warning; a missing class or a sort mismatch fails.
        $failed = collect($rows)->contains(fn($r) => in_array(strip_tags($r[2]), ['FAIL', 'NO CLASS'], true));

        // --enum-strict = --view-inertia + --enum + --test-inertia, where literal arrays/strings fail.
        $strict = (bool) $this->option('enum-strict');

        if ($this->option('view-inertia') || $strict) {
            $failed = $this->reportInertiaViews() || $failed;
        }

        if ($this->option('enum') || $strict) {
            $failed = $this->reportEnums($strict) || $failed;
        }

        if ($this->option('test') || $this->option('test-fix')) {
            $failed = $this->reportTests($this->option('test-fix')) || $failed;
        }

        if ($this->option('test-inertia') || $strict) {
            $failed = $this->reportTests($this->option('test-fix'), inertia: true) || $failed;
        }

        $this->writeResultIfRequested(
            ['View', 'Class', 'Status', 'Detail'],
            array_map(fn(array $r): array => array_map(fn(mixed $cell): string => strip_tags((string) $cell), $r), $rows),
            $failed ? 'Sort checks failed.' : 'Sort checks passed.',
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function reportTests(bool $fix = false, bool $inertia = false): bool
    {
        $tests = collect();
        $testPaths = [];

        if (is_dir($dir = base_path('tests'))) {
            foreach (Finder::create()->files()->in($dir)->name('*Test.php') as $file) {
                $rel = Str::after($file->getRealPath(), base_path() . DIRECTORY_SEPARATOR);
                $tests[$rel] = $file->getContents();
                $testPaths[$rel] = $file->getRealPath();
            }
        }

        $rows = [];
        $failed = false;
        $strict = $inertia && $this->option('enum-strict');

        foreach ($this->classes as $file => $data) {
            if ($this->isInertia($data['source']) !== $inertia) {
                continue;
            }

            $name = $data['fqcn'] ?? Str::after($file, base_path() . DIRECTORY_SEPARATOR);
            $short = $data['fqcn'] ? class_basename($data['fqcn']) : null;
            $shared = $short && $this->classes->filter(fn($c) => $c['fqcn'] && class_basename($c['fqcn']) === $short)->count() > 1;
            $pattern = '/' . preg_quote((string) $data['fqcn'], '/') . '(?![\w\\\\])/';

            $keys = $short
                ? $tests->filter(function ($src, $path) use ($short, $shared, $pattern) {
                    $file = basename(str_replace('\\', '/', $path));

                    if ($file === "{$short}Test.php") {
                        return ! $shared || preg_match($pattern, $src);
                    }

                    return str_ends_with($file, "{$short}Test.php") && preg_match($pattern, $src);
                })->keys()
                : collect();

            if ($this->diffFiles !== null) {
                $anyTestChanged = $keys->contains(fn(string $rel): bool => isset($testPaths[$rel]) && $this->isInDiff($testPaths[$rel]));
                if (! $this->isInDiff($file) && ! $anyTestChanged) {
                    continue;
                }
            }

            $targets = $inertia ? $data['methods'] : ['' => $data['allowed']];

            foreach ($targets as $method => $allowed) {
                $method = (string) $method;
                $class = $name . ($inertia && $method !== '' ? "@{$method}" : '');
                $suffix = $inertia && count($targets) > 1 ? Str::snake($method) : null;

                if ($keys->isEmpty()) {
                    $rows[] = [$class, '-', '<error>NO TEST</error>', 'unit test not found'];
                    $failed = true;

                    continue;
                }

                $perFile = $tests->only($keys->all())->map(fn($src) => $this->sortTestBodies($src, $suffix))->filter();
                $bodies = $perFile->flatten();
                $testFiles = ($perFile->isNotEmpty() ? $perFile->keys() : $keys)->implode(', ');

                if ($bodies->isEmpty()) {
                    if ($fix && $short) {
                        $firstRel = $keys->first();

                        $patched = $inertia
                            ? $this->patchInertiaSortTest($testPaths[$firstRel], $tests[$firstRel], $data['fqcn'], $method, $allowed, $suffix, $data['enums'][$method] ?? [])
                            : $this->patchSortTest($testPaths[$firstRel], $tests[$firstRel], $short, $data['fqcn'], $allowed);

                        if ($patched) {
                            if ($this->isPreview()) {
                                $rows[] = [$class, $testFiles, '<info>PREVIEW</info>', count($allowed) . ' sorts would be added to test'];
                            } else {
                                $tests[$firstRel] = file_get_contents($testPaths[$firstRel]);
                                $rows[] = [$class, $testFiles, '<info>FIXED</info>', count($allowed) . ' sorts added to test'];
                            }

                            continue;
                        }
                    }

                    $rows[] = [$class, $testFiles, '<error>NO METHOD</error>', 'allowed_sorts test not found'];
                    $failed = true;

                    continue;
                }

                $body = $bodies->implode("\n");

                $enums = $inertia ? ($data['enums'][$method] ?? []) : [];
                $looped = array_values(array_filter($enums, fn(string $e): bool => (bool) preg_match('/\b' . preg_quote(class_basename($e), '/') . '::(?:cases|values)\(\)/', $body)));
                $viaEnum = array_merge(...array_map(fn($e) => $this->enumValues($e), $looped));

                $untested = array_values(array_filter(
                    $allowed,
                    fn($f) => ! in_array($f, $viaEnum, true) && ! str_contains($body, "'{$f}'") && ! str_contains($body, "\"{$f}\""),
                ));

                if ($untested) {
                    $rows[] = [$class, $testFiles, '<error>INCOMPLETE</error>', 'not covered by allowed_sorts test: ' . implode(', ', $untested)];
                    $failed = true;

                    continue;
                }

                if ($strict && count($looped) < count($enums)) {
                    $missing = array_map('class_basename', array_values(array_diff($enums, $looped)));
                    $rows[] = [$class, $testFiles, '<error>NO ENUM</error>', 'test lists sorts as strings, loop over ' . implode('::cases() and ', $missing) . '::cases() instead'];
                    $failed = true;

                    continue;
                }

                $rows[] = [
                    $class,
                    $testFiles,
                    '<info>OK</info>',
                    count($allowed) . ' sorts covered' . ($looped ? ' via ' . implode(', ', array_map('class_basename', $looped)) . '::cases()' : ''),
                ];
            }
        }

        $this->newLine();
        $this->line('<options=bold>Allowed sorts tests' . ($inertia ? ' (Inertia)' : '') . '</>');

        $total = count($rows);

        if ($this->option('skip-ok')) {
            $rows = array_values(array_filter($rows, fn($r) => strip_tags($r[2]) !== 'OK'));
        }

        if (! $rows) {
            $this->info($total ? 'All OK.' : ($inertia ? 'No Inertia controllers found.' : 'No classes found.'));

            return $failed;
        }

        $this->table(['Class', 'Test file', 'Status', 'Detail'], $rows);

        return $failed;
    }

    private function reportInertiaViews(): bool
    {
        $only = $this->option('only');
        $rows = [];
        $claimed = [];

        foreach ($this->classes as $file => $data) {
            if (! $this->isInertia($data['source'])) {
                continue;
            }

            $name = $data['fqcn'] ?? Str::after($file, base_path() . DIRECTORY_SEPARATOR);

            foreach ($data['renders'] as $method => $pages) {
                $class = "{$name}@{$method}";
                $allowed = $data['methods'][$method] ?? [];

                foreach (array_unique($pages) as $page) {
                    if ($only && ! str_contains($page, $only)) {
                        continue;
                    }

                    if (($entry = $this->pageFile($page)) === null) {
                        if ($this->diffFiles !== null && ! $this->isInDiff($file)) {
                            continue;
                        }

                        $rows[] = [$page, $class, '<comment>NO VIEW</comment>', 'page file not found'];

                        continue;
                    }

                    $files = $this->jsFiles($entry);
                    $claimed += array_fill_keys(array_keys($files), true);

                    if ($this->diffFiles !== null && ! $this->isInDiff($file) && ! $this->isInDiff($entry)) {
                        continue;
                    }

                    if (! $fields = $this->jsFields($files)) {
                        continue;
                    }

                    $missing = array_diff($fields, $allowed);
                    $unused = array_diff($allowed, $fields);

                    $rows[] = [
                        $page,
                        $class,
                        $missing ? '<error>FAIL</error>' : '<info>OK</info>',
                        trim(
                            ($missing ? 'missing: ' . implode(', ', $missing) . '. ' : '') .
                            ($unused ? 'unused: ' . implode(', ', $unused) : ''),
                        ),
                    ];
                }
            }
        }

        if (! $this->option('skip-view')) {
            foreach ($this->pageDirs() as $dir) {
                foreach (Finder::create()->files()->in($dir)->name(['*.tsx', '*.jsx']) as $f) {
                    $real = $f->getRealPath();
                    $page = Str::of($f->getRelativePathname())->beforeLast('.')->replace('\\', '/')->toString();

                    if (isset($claimed[$real]) || ($only && ! str_contains($page, $only)) || ! $this->jsFields([$real => $f->getContents()])) {
                        continue;
                    }

                    if ($this->diffFiles !== null && ! $this->isInDiff($real)) {
                        continue;
                    }

                    $rows[] = [$page, '-', '<error>NO CLASS</error>', 'no Inertia controller with allowedSorts renders this page'];
                }
            }
        }

        $kinds = array_filter([
            $this->option('class') ? 'NO CLASS' : null,
            $this->option('view') ? 'NO VIEW' : null,
        ]);

        if ($kinds) {
            $rows = array_values(array_filter($rows, fn($r) => in_array(strip_tags($r[2]), $kinds, true)));
        }

        $failed = collect($rows)->contains(fn($r) => in_array(strip_tags($r[2]), ['FAIL', 'NO CLASS'], true));
        $total = count($rows);

        if ($this->option('skip-ok')) {
            $rows = array_values(array_filter($rows, fn($r) => strip_tags($r[2]) !== 'OK'));
        }

        $this->newLine();
        $this->line('<options=bold>Inertia views</>');

        if ($rows) {
            $this->table(['Page', 'Class', 'Status', 'Detail'], $rows);
        } else {
            $this->info($kinds ? 'Nothing found.' : ($total ? 'All OK.' : 'No sortable Inertia pages found.'));
        }

        return $failed;
    }

    /** @return string[] existing resources/js/Pages (or pages) directories */
    private function pageDirs(): array
    {
        return array_values(array_unique(array_filter(
            array_map('realpath', [resource_path('js/Pages'), resource_path('js/pages')]),
        )));
    }

    private function pageFile(string $page): ?string
    {
        foreach ($this->pageDirs() as $dir) {
            foreach (['tsx', 'jsx'] as $ext) {
                if (is_file($path = "{$dir}/{$page}.{$ext}")) {
                    return realpath($path) ?: null;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, string> real path => source
     */
    private function jsFiles(string $entry): array
    {
        $out = [];
        $queue = [$entry];

        while ($queue) {
            $file = array_pop($queue);

            if (isset($out[$file])) {
                continue;
            }

            $out[$file] = (string) file_get_contents($file);

            preg_match_all('/(?:from|import)\s*\(?\s*[\'"]([^\'"]+)[\'"]/', $out[$file], $m);

            foreach (array_unique($m[1]) as $spec) {
                if ($dep = $this->resolveImport($file, $spec)) {
                    $queue[] = $dep;
                }
            }
        }

        return $out;
    }

    private function resolveImport(string $from, string $spec): ?string
    {
        $base = match (true) {
            str_starts_with($spec, '@/') => resource_path('js/' . substr($spec, 2)),
            str_starts_with($spec, '.') => dirname($from) . '/' . $spec,
            default => null,
        };

        if ($base === null) {
            return null;
        }

        foreach (['', '.tsx', '.jsx', '.ts', '.js', '/index.tsx', '/index.jsx', '/index.ts', '/index.js'] as $suffix) {
            if (is_file($base . $suffix)) {
                return realpath($base . $suffix) ?: null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $files
     * @return string[]
     */
    private function jsFields(array $files): array
    {
        $fields = [];

        foreach ($files as $source) {
            $source = preg_replace('~/\*.*?\*/~s', '', $source);

            preg_match_all('/<(?:TH|Th|SortTh|SortTH)\b(?:[^>]|=>)*?\sfield=\{?\s*[\'"]([^\'"]+)[\'"]/s', $source, $m);
            array_push($fields, ...$m[1]);
        }

        return array_values(array_unique($fields));
    }

    private function reportEnums(bool $strict = false): bool
    {
        $only = $this->option('only');
        $rows = [];

        foreach ($this->classes as $file => $data) {
            if (! $this->isInertia($data['source'])) {
                continue;
            }

            $name = $data['fqcn'] ?? Str::after($file, base_path() . DIRECTORY_SEPARATOR);

            foreach ($data['methods'] as $method => $allowed) {
                $class = "{$name}@{$method}";
                $enums = $data['enums'][$method] ?? [];

                if (! $enums) {
                    $pages = array_unique($data['renders'][$method] ?? []);

                    if ($only && ! str_contains($class, $only) && ! array_filter($pages, fn($p) => str_contains($p, $only))) {
                        continue;
                    }

                    if ($this->diffFiles !== null) {
                        $anyPageChanged = collect($pages)->contains(fn(string $p): bool => ($pf = $this->pageFile($p)) !== null && $this->isInDiff($pf));
                        if (! $this->isInDiff($file) && ! $anyPageChanged) {
                            continue;
                        }
                    }

                    $rows[] = [
                        '-',
                        $class,
                        $pages ? implode(', ', $pages) : '-',
                        $strict ? '<error>NO ENUM</error>' : '<comment>NO ENUM</comment>',
                        count($allowed) . " sorts in a literal array, use an enum: allowedSorts: array_column(SomeEnum::cases(), 'value')",
                    ];

                    continue;
                }

                foreach (array_unique($enums) as $enum) {
                    if (! enum_exists($enum)) {
                        $rows[] = [$enum, $class, '-', '<error>FAIL</error>', 'enum class not found'];

                        continue;
                    }

                    foreach (array_unique($data['renders'][$method] ?? []) as $page) {
                        if ($only && ! str_contains($page, $only)) {
                            continue;
                        }

                        if (($entry = $this->pageFile($page)) === null) {
                            if ($this->diffFiles !== null && ! $this->isInDiff($file)) {
                                continue;
                            }

                            $rows[] = [class_basename($enum), $class, $page, '<comment>NO VIEW</comment>', 'page file not found'];

                            continue;
                        }

                        if ($this->diffFiles !== null && ! $this->isInDiff($file) && ! $this->isInDiff($entry)) {
                            continue;
                        }

                        $short = class_basename($enum);
                        $found = $this->jsImporting($this->jsFiles($entry), $short);
                        $hint = "import { {$short} } from '@/generated/generated.ts/" . str_replace('\\', '/', Str::beforeLast($enum, '\\')) . "'";

                        $rows[] = [
                            $short,
                            $class,
                            $page,
                            $found ? '<info>OK</info>' : '<error>FAIL</error>',
                            $found
                                ? 'imported in ' . str_replace('\\', '/', Str::after($found, resource_path('js') . DIRECTORY_SEPARATOR))
                                : "not imported in the page or its components, expected e.g. {$hint}",
                        ];
                    }
                }
            }
        }

        $failKinds = $strict ? ['FAIL', 'NO ENUM'] : ['FAIL'];
        $failed = collect($rows)->contains(fn($r) => in_array(strip_tags($r[3]), $failKinds, true));
        $total = count($rows);

        if ($this->option('skip-ok')) {
            $rows = array_values(array_filter($rows, fn($r) => strip_tags($r[3]) !== 'OK'));
        }

        $this->newLine();
        $this->line('<options=bold>Inertia enums</>');

        if ($rows) {
            $this->table(['Enum', 'Class', 'Page', 'Status', 'Detail'], $rows);
        } else {
            $this->info($total ? 'All OK.' : 'No Inertia controllers with allowedSorts found.');
        }

        return $failed;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function jsImporting(array $files, string $name): ?string
    {
        foreach ($files as $path => $source) {
            $source = preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $source);

            if (preg_match('/\bimport\s+(?:type\s+)?(?:[\w$]+\s*,\s*)?\{[^}]*\b' . preg_quote($name, '/') . '\b[^}]*\}\s*from/s', $source)) {
                return $path;
            }
        }

        return null;
    }

    private function expressionAt(string $source, int $start): string
    {
        for ($depth = 0, $i = $start, $len = strlen($source); $i < $len; $i++) {
            $c = $source[$i];

            if (in_array($c, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($c, [')', ']', '}'], true)) {
                if ($depth-- === 0) {
                    break;
                }
            } elseif ($c === ',' && $depth === 0) {
                break;
            }
        }

        return trim(substr($source, $start, $i - $start));
    }

    private function resolveClass(string $source, string $name): string
    {
        if (str_contains($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (preg_match('/^use\s+([\w\\\\]+\\\\' . preg_quote($name, '/') . ')\s*;/m', $source, $m)) {
            return $m[1];
        }

        if (preg_match('/^use\s+([\w\\\\]+)\\\\\{[^}]*\b' . preg_quote($name, '/') . '\b[^}]*\}\s*;/m', $source, $m)) {
            return $m[1] . '\\' . $name;
        }

        preg_match('/^namespace\s+([^;]+);/m', $source, $ns);

        return isset($ns[1]) ? "{$ns[1]}\\{$name}" : $name;
    }

    /** @return string[] backing values of a backed enum's cases (empty when the enum does not exist) */
    private function enumValues(string $fqcn): array
    {
        if (! enum_exists($fqcn)) {
            return [];
        }

        $values = [];

        foreach ((new ReflectionEnum($fqcn))->getCases() as $case) {
            if ($case instanceof ReflectionEnumBackedCase) {
                $values[] = (string) $case->getBackingValue();
            }
        }

        return $values;
    }

    private function stripComments(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $out .= $token[1];
                }
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    private function methodAt(string $source, int $offset): string
    {
        preg_match_all('/function\s+(\w+)\s*\(/', substr($source, 0, $offset), $fn);

        return $fn[1] ? end($fn[1]) : '';
    }

    private function isInertia(string $source): bool
    {
        return (bool) preg_match('/Inertia::render\(|\binertia\(|Inertia\\\\Response/', $source);
    }

    /**
     * @param  string[]  $allowed
     * @param  array<int, string>  $enums
     */
    private function patchInertiaSortTest(string $path, string $src, ?string $fqcn, string $method, array $allowed, ?string $suffix, array $enums = []): bool
    {
        $route = $fqcn ? $this->inertiaRoute($fqcn, $method) : null;

        if ($route === null || str_contains($route->uri(), '{')) {
            return false;
        }

        $enum = count($enums) === 1 && ! array_diff($allowed, $this->enumValues($enums[0])) && ! array_diff($this->enumValues($enums[0]), $allowed)
            ? $enums[0]
            : null;

        $var = $enum ? '$sort->value' : '$field';
        $param = (string) $this->option('sort-param');
        $target = $route->getName()
            ? "route('{$route->getName()}', ['{$param}' => {$var}])"
            : "'/{$route->uri()}?{$param}=' . {$var}";

        $actingAs = str_contains($src, '$this->actingAs($this->user)') ? '$this->actingAs($this->user)->' : '$this->';
        $list = implode(', ', array_map(fn($f) => "'$f'", $allowed));
        $head = $enum
            ? 'foreach (' . class_basename($enum) . '::cases() as $sort) {'
            : "foreach ([\n            {$list},\n        ] as \$field) {";
        $testName = 'allowed_sorts' . ($suffix ? "_{$suffix}" : '') . '_test';
        $code = "\n    #[Test]\n    public function {$testName}(): void\n    {\n        {$head}\n            {$actingAs}get({$target})->assertOk();\n        }\n    }\n";

        $pos = strrpos($src, '}');
        if ($pos === false) {
            return false;
        }

        $new = substr($src, 0, $pos) . $code . "}\n";

        if (! str_contains($new, 'use PHPUnit\\Framework\\Attributes\\Test;')) {
            $new = preg_replace('/^(namespace [^;]+;\s*\n)/m', "$1\nuse PHPUnit\\Framework\\Attributes\\Test;", $new, 1);
        }

        if ($enum && ! str_contains($new, "use {$enum};")) {
            $new = preg_replace('/^(namespace [^;]+;\s*\n)/m', "$1\nuse {$enum};", $new, 1);
        }

        if ($this->isPreview()) {
            $line = substr_count(substr($src, 0, $pos), "\n") + 1;
            $this->previewLocation($path, $line, 'would add allowed_sorts test');

            return true;
        }

        return file_put_contents($path, $new) !== false;
    }

    private function inertiaRoute(string $fqcn, string $method): ?Route
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route->getActionName() === "{$fqcn}@{$method}" && in_array('GET', $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function patchSortTest(string $path, string $src, string $short, ?string $fqcn, array $allowed): bool
    {
        if (! preg_match('/Livewire::test\(\s*' . preg_quote($short, '/') . '::class\s*(,|\))/', $src, $mm, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $open = strpos($src, '(', $mm[0][1]);
        if ($open === false) {
            return false;
        }

        $inner = $this->parenBlock($src, $open);
        if ($inner === null) {
            return false;
        }

        $args = trim(preg_replace('/^\s*' . preg_quote($short, '/') . '::class\s*,?/', '', $inner));

        $actingAs = '';
        if (str_contains($src, '$this->actingAs($this->user)')) {
            $actingAs = "        \$this->actingAs(\$this->user);\n\n";
        }

        $list = implode(', ', array_map(fn($f) => "'$f'", $allowed));
        $mountArg = $args !== '' ? ", {$args}" : '';
        $method = "\n    #[Test]\n    public function allowed_sorts_test(): void\n    {\n{$actingAs}        foreach ([\n            {$list},\n        ] as \$field) {\n            Livewire::test({$short}::class{$mountArg})\n                ->set('sortField', \$field)\n                ->assertOk();\n        }\n    }\n";

        $pos = strrpos($src, '}');
        if ($pos === false) {
            return false;
        }

        $new = substr($src, 0, $pos) . $method . "}\n";

        foreach (['Livewire\\Livewire', 'PHPUnit\\Framework\\Attributes\\Test'] as $use) {
            if (! str_contains($new, "use {$use};")) {
                $new = preg_replace('/^(namespace [^;]+;\s*\n)/m', "$1\nuse {$use};", $new, 1);
            }
        }

        if ($fqcn && ! str_contains($new, "use {$fqcn};") && ! str_contains($new, '\\' . $short . '::class')) {
            $new = preg_replace('/^(namespace [^;]+;\s*\n)/m', "$1\nuse {$fqcn};", $new, 1);
        }

        if ($this->isPreview()) {
            $line = substr_count(substr($src, 0, $pos), "\n") + 1;
            $this->previewLocation($path, $line, 'would add allowed_sorts test');

            return true;
        }

        return file_put_contents($path, $new) !== false;
    }

    private function parenBlock(string $source, int $open): ?string
    {
        for ($depth = 0, $i = $open, $len = strlen($source); $i < $len; $i++) {
            if ($source[$i] === '(') {
                $depth++;
            } elseif ($source[$i] === ')' && --$depth === 0) {
                return substr($source, $open + 1, $i - $open - 1);
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function sortTestBodies(string $source, ?string $suffix = null): array
    {
        $patterns = [
            '/function\s+\w*allowed_?sorts?\w*\s*\(/i',
            '/\b(?:it|test)\(\s*([\'"])[^\'"]*allowed[ _]?sorts?[^\'"]*\1/i',
        ];

        $bodies = [];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $source, $m, PREG_OFFSET_CAPTURE);

            foreach ($m[0] as [$text, $offset]) {
                if ($suffix && ! str_contains(strtolower(str_replace([' ', '-'], '_', $text)), $suffix)) {
                    continue;
                }

                if (($body = $this->braceBlock($source, $offset)) !== null) {
                    $bodies[] = $body;
                }
            }
        }

        return $bodies;
    }

    private function braceBlock(string $source, int $from): ?string
    {
        $start = strpos($source, '{', $from);

        if ($start === false) {
            return null;
        }

        for ($depth = 0, $i = $start, $len = strlen($source); $i < $len; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return substr($source, $start, $i - $start + 1);
            }
        }

        return null;
    }

    /** @return Collection<string, string> */
    private function collectViews(): Collection
    {
        $out = collect();
        $this->viewPaths = [];

        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            $name = Str::of($file->getRelativePathname())->before('.blade.php')->replace(['/', '\\'], '.')->toString();
            $out[$name] = $file->getContents();
            $this->viewPaths[$name] = $file->getRealPath() ?: $file->getPathname();
        }

        return $out;
    }

    private function isInDiff(string $path): bool
    {
        if ($this->diffFiles === null) {
            return true;
        }

        return isset($this->diffFiles[$this->normalizeRelativePath($path)]);
    }

    /** @return Collection<string, array{source: string, allowed: string[], methods: array<string, string[]>, renders: array<string, string[]>, enums: array<string, string[]>, fqcn: ?string}> */
    private function collectClasses(): Collection
    {
        $out = collect();

        $dirs = array_filter(
            [app_path(), base_path('Modules'), base_path('modules'), base_path('app-modules'), base_path('packages'), ...$this->option('path')],
            fn(mixed $dir): bool => is_string($dir) && is_dir($dir),
        );

        foreach (Finder::create()->files()->in($dirs)->exclude('vendor')->name('*.php')->contains('/tableFilters|requestFilter/') as $file) {
            if ($file->getRealPath() === realpath(__FILE__)) {
                continue;
            }

            $source = $this->stripComments($file->getContents());

            $methods = [];

            foreach (['/(?:tableFilters|requestFilter)\(\s*\[(.*?)\]/s', '/allowedSorts\s*:\s*\[(.*?)\]/s'] as $regex) {
                preg_match_all($regex, $source, $blocks, PREG_OFFSET_CAPTURE);

                foreach ($blocks[1] as [$block, $offset]) {
                    $method = $this->methodAt($source, $offset);
                    $block = preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $block);

                    preg_match_all('/[\'"]([^\'"]+)[\'"]/', $block, $items);
                    $methods[$method] = array_values(array_unique([...($methods[$method] ?? []), ...$items[1]]));
                }
            }

            $enums = [];
            preg_match_all('/allowedSorts\s*:\s*(?=[^\[\s])/', $source, $exprs, PREG_OFFSET_CAPTURE);

            foreach ($exprs[0] as [$text, $offset]) {
                if (! preg_match('/([\w\\\\]+)::(?:cases|values)\(\)/', $this->expressionAt($source, $offset + strlen($text)), $em)) {
                    continue;
                }

                $method = $this->methodAt($source, $offset);
                $enum = $this->resolveClass($source, $em[1]);

                $enums[$method][] = $enum;
                $methods[$method] = array_values(array_unique([...($methods[$method] ?? []), ...$this->enumValues($enum)]));
            }

            if (! $methods) {
                continue;
            }

            $renders = [];
            preg_match_all('/(?:Inertia::render|\binertia)\(\s*[\'"]([^\'"]+)[\'"]/', $source, $r, PREG_OFFSET_CAPTURE);

            foreach ($r[1] as [$page, $offset]) {
                $renders[$this->methodAt($source, $offset)][] = $page;
            }

            $fqcn = preg_match('/^namespace\s+([^;]+);/m', $source, $ns) && preg_match('/\bclass\s+(\w+)/', $source, $cls)
                ? $ns[1] . '\\' . $cls[1]
                : null;

            $out[$file->getRealPath()] = [
                'source' => $source,
                'allowed' => array_values(array_unique(array_merge(...array_values($methods)))),
                'methods' => $methods,
                'renders' => $renders,
                'enums' => $enums,
                'fqcn' => $fqcn,
            ];
        }

        return $out;
    }

    /**
     * @return Collection<int, string>
     */
    private function relatedViews(string $source): Collection
    {
        $found = $this->views->keys()->filter(
            fn($name) => str_contains($source, "'{$name}'") || str_contains($source, "\"{$name}\""),
        )->values()->all();

        for ($i = 0; $i < count($found); $i++) {
            preg_match_all('/@include(?:If)?\(\s*[\'"]([^\'"]+)[\'"]/', $this->views[$found[$i]], $m);
            foreach ($m[1] as $child) {
                if ($this->views->has($child) && ! in_array($child, $found, true)) {
                    $found[] = $child;
                }
            }
        }

        return collect($found);
    }

    /** @return string[] */
    private function viewFields(string $source): array
    {
        $source = preg_replace('/\{\{--.*?--\}\}|<!--.*?-->/s', '', $source);

        preg_match_all('/<x-sort-th\b[^>]*?\sfield="([^"]+)"/s', $source, $m);

        return array_values(array_unique($m[1]));
    }
}
