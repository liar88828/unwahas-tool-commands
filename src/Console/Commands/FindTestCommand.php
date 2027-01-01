<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{File, Route};
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Finder\{Finder, SplFileInfo};
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindTestCommand extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:test
        {method? : Method name to search for}
        {--path=tests : Directory to search for tests}
        {--scan=* : Directories to scan for methods (default: Http/Controllers, Http/Services)}
        {--empty : Only show methods that have NO test coverage}
        {--error : Scan Error/ErrorTest test files and report missing error test coverage}
        {--exceptTest=* : Exclude test files whose namespace or path contains given string(s), e.g. ErrorTest}
        {--pest : Match Pest tests (test()/it()) instead of PHPUnit test methods}
        {--relation : Report model relations that have no test in {Model}Test.php}
        {--all : Check every relation method when using --relation, not only the marked ones}
        {--format= : Format a raw Pest/PHPUnit error file (e.g. result-error.txt) and save to result directory}
        {--test:check : Check test files for generic $this->service or $this->controller instead of specific names}
        {--fix : Automatically rename $this->service and $this->controller when used with --test:check}
        {--diff : Scan only uncommitted files in git}
        {--result : Save output to result file}';

    private const RELATION_MARKER = 'must be have test relation';

    private const RELATION_TYPES = 'BelongsToMany|BelongsTo|HasOneThrough|HasManyThrough|HasOne|HasMany|MorphToMany|MorphTo|MorphOne|MorphMany';

    protected $description = 'Find unit/feature test methods that call a given method, or scan all Controllers/Services for test coverage';

    /**
     * Cached map of "Class@method" => array of route needle strings.
     *
     * @var array<string, array<int, string>>|null
     */
    protected ?array $routeNeedlesMap = null;

    /**
     * Collected rows for --result output.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    protected array $resultRows = [];

    /**
     * @var array<string, true>|null
     */
    protected ?array $diffFiles = null;

    public function handle(): int
    {
        $this->resultRows = [];
        $this->diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;

        if ($this->option('diff') && $this->diffFiles === null) {
            return self::FAILURE;
        }

        $formatFile = $this->option('format');
        if (is_string($formatFile) && $formatFile !== '') {
            return $this->formatErrorFile($formatFile);
        }

        if ($this->option('relation')) {
            return $this->scanRelations();
        }

        if ($this->option('test:check')) {
            return $this->checkTestProperties();
        }

        $method = $this->argument('method');

        if (is_string($method) && $method !== '') {
            $this->findSingleMethod($method);

            return self::SUCCESS;
        }

        $this->scanAll();

        return self::SUCCESS;
    }

    protected function findSingleMethod(string $method): void
    {
        $testPath = base_path((string) $this->option('path'));
        $errorOnly = (bool) $this->option('error');
        $callers = $this->findCallersInTests($method, $testPath, null, $errorOnly);
        $label = $errorOnly ? 'error test' : 'test';

        if (empty($callers)) {
            $this->warn("No {$label} found calling method: {$method}");

            return;
        }

        if ($this->option('empty')) {
            $this->warn("Method {$method} already has {$label} coverage.");

            return;
        }

        foreach ($callers as $c) {
            $this->line("{$c['file']} :: {$c['test']}");
        }
    }

    protected function scanAll(): void
    {
        $scanDirs = $this->option('scan') ?: [
            app_path('Http/Controllers'),
            app_path('Http/Services'),
        ];

        $testPath = base_path((string) $this->option('path'));
        $emptyOnly = (bool) $this->option('empty');
        $errorOnly = (bool) $this->option('error');

        $totalEmpty = 0;

        foreach ($scanDirs as $dir) {
            if (! is_dir($dir)) {
                $this->warn("Skipping missing directory: {$dir}");

                continue;
            }

            $totalEmpty += $this->scanDirectory($dir, $testPath, $emptyOnly, $errorOnly);
        }

        $label = $errorOnly ? 'error test' : 'test';
        $summary = "Total methods without {$label} coverage: {$totalEmpty}";

        if ($emptyOnly || $errorOnly) {
            $this->newLine();
            $this->comment($summary);
        }

        $this->writeResultIfRequested(
            ['Class', 'Method', 'Status', 'Test Count'],
            $this->resultRows,
            $summary,
        );
    }

    protected function scanRelations(): int
    {
        $tests = collect(File::allFiles(base_path((string) $this->option('path'))))
            ->filter(fn(SplFileInfo $f): bool => $f->getExtension() === 'php')
            ->groupBy(fn(SplFileInfo $f): string => $f->getFilename());

        $missing = [];
        $checked = 0;

        foreach (File::allFiles(app_path('Models')) as $file) {
            if ($this->diffFiles !== null && ! isset($this->diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $model = $file->getFilenameWithoutExtension();
            $lines = preg_split('/\R/', $file->getContents()) ?: [];

            foreach ($lines as $i => $line) {
                if (! preg_match('/function\s+(\w+)\s*\(/', $line, $m)) {
                    continue;
                }

                $method = $m[1];
                $prev = trim($lines[$i - 1] ?? '');
                $window = $line . ' ' . ($lines[$i + 1] ?? '')
                    . (preg_match('/^(\/\/|\*|#)/', $prev) ? ' ' . $prev : '');

                $marked = stripos($window, self::RELATION_MARKER) !== false;
                $isRelation = (bool) preg_match('/\)\s*:\s*\??(' . self::RELATION_TYPES . ')\b/', $window);

                if (! $marked && ! ($this->option('all') && $isRelation)) {
                    continue;
                }

                $checked++;
                $testFiles = $tests->get($model . 'Test.php');

                if (! $testFiles) {
                    $missing[] = [$model, $method, 'no ' . $model . 'Test.php'];

                    continue;
                }

                $found = $testFiles->contains(
                    fn(SplFileInfo $t): bool => (bool) preg_match('/(->|\'|")' . preg_quote($method, '/') . '\b/', $t->getContents()),
                );

                if (! $found) {
                    $missing[] = [$model, $method, 'not referenced in ' . $model . 'Test.php'];
                }
            }
        }

        $this->line("Checked {$checked} relation(s).");

        if ($checked === 0) {
            $this->warn('Nothing matched. Check the marker comment, or use --all.');
        }

        if (empty($missing)) {
            $this->info('All checked relations have tests.');

            return self::SUCCESS;
        }

        $this->warn(count($missing) . ' relation(s) without test:');
        $this->table(['Model', 'Relation', 'Problem'], $missing);

        return self::FAILURE;
    }

    protected function formatErrorFile(string $path): int
    {
        $resolved = is_file($path) ? $path : base_path($path);
        if (! is_file($resolved)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $raw = (string) file_get_contents($resolved);
        $raw = str_starts_with($raw, "\xFF\xFE")
            ? mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE')
            : (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $raw = (string) preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $raw);

        $blocks = preg_split('/(?=^\s*FAILED\s+)/m', $raw) ?: [];
        $rows = [];
        $reportLines = [];

        foreach ($blocks as $block) {
            $block = trim($block);
            if (! str_starts_with($block, 'FAILED')) {
                continue;
            }

            $lines = preg_split('/\R/', $block) ?: [];
            $header = trim((string) preg_replace('/^FAILED\s+/', '', $lines[0] ?? ''));

            $location = '-';
            $messageLines = [];
            foreach (array_slice($lines, 1) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, 'Stack trace:') || preg_match('/^#\d+\s+/', $trimmed)) {
                    continue;
                }
                if (preg_match('/^at\s+(tests[\\\\\/].+:\d+)/', $trimmed, $locMatch)) {
                    $location = str_replace('\\', '/', $locMatch[1]);
                    break;
                }
                if (preg_match('/^\d+\s+vendor[\\\\\/]/', $trimmed) || preg_match('/^\d+▕/', $trimmed) || str_starts_with($trimmed, '➜')) {
                    continue;
                }
                $messageLines[] = $trimmed;
            }

            $summaryMessage = implode(' ', array_slice($messageLines, 0, 3));
            if (mb_strlen($summaryMessage) > 160) {
                $summaryMessage = mb_substr($summaryMessage, 0, 157) . '...';
            }

            $index = count($rows) + 1;
            $rows[] = [$index, $header, $location, $summaryMessage !== '' ? $summaryMessage : '-'];

            $reportLines[] = "[{$index}] {$header}";
            $reportLines[] = "    Location : {$location}";
            $reportLines[] = '    Error    : ' . ($summaryMessage !== '' ? $summaryMessage : '-');
            $reportLines[] = '';
        }

        if (empty($rows)) {
            $this->warn('No FAILED test blocks found in ' . $resolved);

            return self::SUCCESS;
        }

        $this->error(count($rows) . ' failed test(s) parsed:');
        $this->table(['#', 'Test', 'Location', 'Error'], $rows);

        $outputName = pathinfo($resolved, PATHINFO_FILENAME) . '-formatted.txt';
        $resultPath = $this->resolveResultDirectory() . DIRECTORY_SEPARATOR . $outputName;

        if ($this->isPreview()) {
            $this->previewLocation($resultPath, null, 'would save formatted result');

            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($resultPath));
        File::put(
            $resultPath,
            'Total failed test(s): ' . count($rows) . PHP_EOL . str_repeat('=', 60) . PHP_EOL . PHP_EOL . implode(PHP_EOL, $reportLines),
        );

        $this->info("Saved formatted result to {$resultPath}");

        return self::SUCCESS;
    }

    protected function checkTestProperties(): int
    {
        $testPath = base_path((string) $this->option('path'));
        if (! is_dir($testPath)) {
            $this->error("Directory not found: {$testPath}");

            return self::FAILURE;
        }

        $preview = $this->isPreview();
        $shouldFix = $preview || (bool) $this->option('fix');
        $fixedFiles = 0;
        $violations = [];
        $files = File::allFiles($testPath);

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if ($this->diffFiles !== null && ! isset($this->diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $contents = $file->getContents();
            $relativePath = str_replace('\\', '/', ltrim(str_replace(base_path(), '', $file->getPathname()), '\\/'));
            $lines = preg_split('/\R/', $contents) ?: [];

            $resolvedMap = [];
            foreach (['service', 'controller'] as $genericKey) {
                if (preg_match('/\$this->' . $genericKey . '\s*=\s*(?:new\s+([A-Za-z0-9_]+)\b|app\(\s*([A-Za-z0-9_]+)::class\s*\))/', $contents, $classMatch)) {
                    $className = $classMatch[1] !== '' ? $classMatch[1] : $classMatch[2];
                    $resolvedMap[$genericKey] = lcfirst($className);
                }
            }

            if ($shouldFix && ! empty($resolvedMap)) {
                $updated = $contents;
                foreach ($resolvedMap as $genericKey => $specificProp) {
                    $updated = (string) preg_replace('/\$this->' . preg_quote($genericKey, '/') . '\b/', '$this->' . $specificProp, $updated);
                }

                if ($updated !== $contents) {
                    if ($preview) {
                        $this->previewLocation(
                            $file->getPathname(),
                            $this->firstChangedLine($contents, $updated),
                            'would rename generic property',
                        );
                    } else {
                        File::put($file->getPathname(), $updated);
                        $lines = preg_split('/\R/', $updated) ?: [];
                    }
                    $fixedFiles++;
                }
            }

            foreach ($lines as $i => $line) {
                if (! preg_match('/\$this->(service|controller)\b/', $line, $match)) {
                    continue;
                }

                $genericKey = $match[1];
                $generic = '$this->' . $genericKey;
                $suggested = isset($resolvedMap[$genericKey])
                    ? '$this->' . $resolvedMap[$genericKey]
                    : 'specific name (e.g. $this->pimpinanService)';

                $violations[] = [$relativePath, $i + 1, $generic, $suggested];
            }
        }

        if ($shouldFix && $fixedFiles > 0) {
            $this->info($preview ? "Preview: would fix {$fixedFiles} test file(s). No files were modified." : "Fixed {$fixedFiles} test file(s).");
        }

        if (empty($violations)) {
            $this->info('All test files use specific property names (no generic $this->service or $this->controller found).');

            return self::SUCCESS;
        }

        $summary = count($violations) . ' generic $this->service/$this->controller usage(s) found.';
        $this->warn($summary);
        $this->table(['File', 'Line', 'Property', 'Suggested'], $violations);

        $this->writeResultIfRequested(
            ['File', 'Line', 'Property', 'Suggested'],
            $violations,
            $summary,
            'FindTestCommand-test-check.txt',
        );

        return self::FAILURE;
    }

    protected function scanDirectory(string $dir, string $testPath, bool $emptyOnly, bool $errorOnly = false): int
    {
        $finder = (new Finder())->files()->in($dir)->name('*.php');
        $emptyCount = 0;
        $missingLabel = $errorOnly ? 'no error test found' : 'no test found';

        foreach ($finder as $file) {
            if ($this->diffFiles !== null && ! isset($this->diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $class = $this->resolveClassName($file->getPathname());

            if (! $class || ! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || $reflection->isInterface()) {
                continue;
            }

            $lines = [];
            $shortName = $reflection->getShortName();
            $hasDedicatedErrorFile = $errorOnly ? $this->hasErrorTestFileForClass($shortName, $testPath) : true;

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->class !== $class || $m->isConstructor()) {
                    continue;
                }

                if ($this->isDeprecated($m)) {
                    continue;
                }

                $callers = $this->findCallersInTests($m->getName(), $testPath, $class, $errorOnly);
                $count = count($callers);

                if ($count === 0) {
                    $emptyCount++;
                    $lines[] = "  <fg=red>✗</> {$m->getName()}()  -- {$missingLabel}";
                    $this->resultRows[] = [$class, $m->getName(), 'MISSING', 0];
                } elseif (! $emptyOnly) {
                    $lines[] = "  <fg=green>✓</> {$m->getName()}()  -- {$count} " . ($errorOnly ? 'error test(s)' : 'test(s)');
                    foreach ($callers as $c) {
                        $lines[] = "      {$c['file']} :: {$c['test']}";
                    }
                    $this->resultRows[] = [$class, $m->getName(), 'COVERED', $count];
                }
            }

            if (! empty($lines)) {
                $suffix = ($errorOnly && ! $hasDedicatedErrorFile)
                    ? " <fg=yellow>[missing {$shortName}ErrorTest.php]</>"
                    : '';
                $this->info("\n{$class}{$suffix}");
                foreach ($lines as $line) {
                    $this->line($line);
                }
            }
        }

        return $emptyCount;
    }

    protected function hasErrorTestFileForClass(string $shortClassName, string $testPath): bool
    {
        if (! is_dir($testPath)) {
            return false;
        }

        $expectedName = "{$shortClassName}ErrorTest.php";
        $finder = (new Finder())->files()->in($testPath)->name($expectedName);

        return $finder->hasResults();
    }

    protected function isDeprecated(ReflectionMethod $method): bool
    {
        foreach ($method->getAttributes() as $attribute) {
            $name = $attribute->getName();

            if ($name === 'Deprecated' || str_ends_with($name, '\\Deprecated')) {
                return true;
            }
        }

        $doc = $method->getDocComment();

        if ($doc && str_contains($doc, '@deprecated')) {
            return true;
        }

        return false;
    }

    /**
     * @return array<int, array{file: string, test: string}>
     */
    protected function findCallersInTests(
        string $method,
        string $testPath,
        ?string $class = null,
        bool $errorOnly = false,
    ): array {
        $results = [];

        if (! is_dir($testPath)) {
            return $results;
        }

        $rawExcept = $this->input->hasOption('exceptTest') ? $this->input->getOption('exceptTest') : [];
        /** @var array<int, string> $exceptNamespaces */
        $exceptNamespaces = array_values(array_filter((array) $rawExcept, 'is_string'));

        $needles = ["->{$method}("];
        if ($errorOnly && $class !== null) {
            $needles = array_values(array_unique([
                ...$needles,
                ...$this->getRouteNeedlesForAction("{$class}@{$method}"),
            ]));
        }

        $finder = (new Finder())->files()->in($testPath)->name('*.php');
        $usePest = (bool) $this->option('pest');

        foreach ($finder as $file) {
            $relativePath = $file->getRelativePathname();
            $content = $file->getContents();

            if ($errorOnly && ! $this->isErrorTestFile($relativePath, $content)) {
                continue;
            }

            if (! $this->containsAny($content, $needles)) {
                continue;
            }

            if (! empty($exceptNamespaces) && $this->shouldExcludeFile($relativePath, $content, $exceptNamespaces)) {
                continue;
            }

            $entries = $this->extractTestEntries($content, $usePest);

            foreach ($entries as $i => $entry) {
                $nextOffset = $entries[$i + 1]['offset'] ?? strlen($content);
                $body = substr($content, $entry['offset'], $nextOffset - $entry['offset']);

                if ($this->containsAny($body, $needles)) {
                    $results[] = [
                        'file' => $relativePath,
                        'test' => $entry['name'],
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * @return array<int, array{name: string, offset: int}>
     */
    protected function extractTestEntries(string $content, bool $usePest): array
    {
        if ($usePest) {
            preg_match_all('/(?:^|\s)(?:test|it)\s*\(\s*([\'"])([^\'"]+)\1/m', $content, $matches, PREG_OFFSET_CAPTURE);

            return array_map(
                static fn(array $match, int $i): array => [
                    'name' => $matches[2][$i][0],
                    'offset' => $match[1],
                ],
                $matches[0],
                array_keys($matches[0]),
            );
        }

        preg_match_all('/public\s+function\s+(test_\w+)\s*\([^)]*\)\s*:?\s*\w*\s*\{/', $content, $matches, PREG_OFFSET_CAPTURE);

        return array_map(
            static fn(array $match): array => [
                'name' => $match[0],
                'offset' => $match[1],
            ],
            $matches[1],
        );
    }

    protected function isErrorTestFile(string $relativePath, string $content): bool
    {
        if (preg_match('/(?:^|[\\\\\/])Error(?:Test)?(?:[\\\\\/]|$)|ErrorTest\.php$/i', $relativePath) === 1) {
            return true;
        }

        if (preg_match('/namespace\s+(.+?);/', $content, $nsMatch) === 1) {
            return stripos($nsMatch[1], 'Error') !== false;
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function getRouteNeedlesForAction(string $action): array
    {
        if ($this->routeNeedlesMap === null) {
            $this->routeNeedlesMap = [];

            foreach (Route::getRoutes() as $route) {
                $actionName = $route->getActionName();
                if (! str_contains($actionName, '@')) {
                    continue;
                }

                $needles = $this->routeNeedlesMap[$actionName] ?? [];

                $httpVerbs = ['get', 'post', 'put', 'patch', 'delete', 'getJson', 'postJson', 'putJson', 'patchJson', 'deleteJson'];

                $name = $route->getName();
                if (is_string($name) && $name !== '') {
                    foreach ($httpVerbs as $verb) {
                        $needles[] = "->{$verb}(route('{$name}'";
                        $needles[] = "->{$verb}(route(\"{$name}\"";
                    }
                }

                $uri = '/' . ltrim($route->uri(), '/');
                if ($uri !== '/' && ! str_contains($uri, '{')) {
                    foreach ($httpVerbs as $verb) {
                        $needles[] = "->{$verb}('{$uri}'";
                        $needles[] = "->{$verb}(\"{$uri}\"";
                    }
                }

                $this->routeNeedlesMap[$actionName] = array_values(array_unique($needles));
            }
        }

        return $this->routeNeedlesMap[$action] ?? [];
    }

    /**
     * @param  array<int, string>  $needles
     */
    protected function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $needles
     */
    protected function shouldExcludeFile(string $relativePath, string $content, array $needles): bool
    {
        $target = preg_match('/namespace\s+(.+?);/', $content, $nsMatch)
            ? $nsMatch[1]
            : $relativePath;

        foreach ($needles as $needle) {
            if (str_contains($target, $needle) || str_contains($relativePath, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function resolveClassName(string $path): ?string
    {
        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            return null;
        }

        if (! preg_match('/namespace\s+(.+?);/', $contents, $nsMatch)) {
            return null;
        }

        if (! preg_match('/class\s+(\w+)/', $contents, $classMatch)) {
            return null;
        }

        return $nsMatch[1] . '\\' . $classMatch[1];
    }
}
