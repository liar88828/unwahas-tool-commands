<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use ReflectionEnum;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{ScansGitDiff, WritesCommandResult};

class FindEnumSort extends Command
{
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:enum-sort
        {--test : Also check that each controller unit test has an allowed sorts and filters test}
        {--skip-ok : Hide rows with OK status}
        {--diff : Scan only uncommitted controller or test files in git}
        {--result : Save output to result file}';

    protected $description = 'Check that controllers using requestFilter() use SortColumn/FilterKey enums and optionally have unit tests for allowed sorts and filters';

    /** @var array<string, true>|null */
    private ?array $diffFiles = null;

    public function handle(): int
    {
        $this->diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $this->diffFiles === null) {
            return self::FAILURE;
        }

        $controllersDir = app_path('Http/Controllers');
        if (! is_dir($controllersDir)) {
            $this->warn('Controllers directory not found.');

            return self::SUCCESS;
        }

        $checkTests = (bool) $this->option('test');
        $skipOk = (bool) $this->option('skip-ok');
        $unitTestIndex = $this->indexUnitTestFiles();

        $rows = [];
        $hasFailures = false;

        $finder = (new Finder())
            ->files()
            ->in($controllersDir)
            ->name('*.php')
            ->sortByName();

        foreach ($finder as $file) {
            $realPath = $file->getRealPath();
            if ($realPath === false || basename($realPath) === 'Controller.php') {
                continue;
            }

            $source = $file->getContents();
            if (! str_contains($source, 'requestFilter(')) {
                continue;
            }

            $relativePath = str_replace('\\', '/', Str::after($realPath, base_path() . DIRECTORY_SEPARATOR));
            $shortName = pathinfo($realPath, PATHINFO_FILENAME);
            $testPath = $this->resolveUnitTestPath($relativePath, $shortName, $unitTestIndex);

            if ($this->diffFiles !== null && ! $this->isInDiff($realPath) && ($testPath === null || ! $this->isInDiff($testPath))) {
                continue;
            }

            $calls = $this->extractRequestFilterCalls($source);
            foreach ($calls as $call) {
                $sortEnum = $this->extractEnumName($call['allowedSorts']);
                $filterEnum = $this->extractEnumName($call['allowedFilters']);

                $issues = [];
                if ($sortEnum === null) {
                    $issues[] = 'missing sort enum';
                }
                if ($filterEnum === null) {
                    $issues[] = 'missing filter enum';
                }

                $testStatus = '-';
                if ($checkTests) {
                    $testCheck = $this->checkUnitTest($testPath, $sortEnum, $filterEnum);
                    $testStatus = $testCheck['status'];
                    if (! $testCheck['ok']) {
                        $issues[] = $testCheck['detail'];
                    }
                }

                $isOk = $issues === [];
                if (! $isOk) {
                    $hasFailures = true;
                }

                if ($skipOk && $isOk) {
                    continue;
                }

                $statusBadge = $isOk ? '<info>OK</info>' : '<error>FAIL</error>';
                $detail = $isOk ? 'all checks passed' : implode('; ', $issues);

                if ($checkTests) {
                    $rows[] = [
                        $relativePath . '@' . $call['method'],
                        $sortEnum ?? '<comment>NO ENUM</comment>',
                        $filterEnum ?? '<comment>NO ENUM</comment>',
                        $testStatus,
                        $statusBadge,
                        $detail,
                    ];
                } else {
                    $rows[] = [
                        $relativePath . '@' . $call['method'],
                        $sortEnum ?? '<comment>NO ENUM</comment>',
                        $filterEnum ?? '<comment>NO ENUM</comment>',
                        $statusBadge,
                        $detail,
                    ];
                }
            }
        }

        $headers = $checkTests
            ? ['Controller@Method', 'Sort Enum', 'Filter Enum', 'Unit Test', 'Status', 'Detail']
            : ['Controller@Method', 'Sort Enum', 'Filter Enum', 'Status', 'Detail'];

        if ($rows === []) {
            $this->info('No matching controllers found.');
            $this->writeResultIfRequested($headers, [], 'No matching controllers found.');

            return self::SUCCESS;
        }

        $this->table($headers, $rows);

        $this->writeResultIfRequested(
            $headers,
            array_map(fn(array $row): array => array_map(fn(mixed $cell): string => strip_tags((string) $cell), $row), $rows),
            $hasFailures ? 'Enum sort checks failed.' : 'Enum sort checks passed.',
        );

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array{method: string, allowedSorts: ?string, allowedFilters: ?string}>
     */
    private function extractRequestFilterCalls(string $source): array
    {
        $calls = [];
        $offset = 0;

        while (($pos = strpos($source, 'requestFilter(', $offset)) !== false) {
            $argsStart = $pos + strlen('requestFilter(');
            $args = $this->extractBalancedContent($source, $argsStart);
            $method = $this->findEnclosingMethodName($source, $pos);

            $calls[] = [
                'method' => $method,
                'allowedSorts' => $this->extractNamedArgument($args, 'allowedSorts'),
                'allowedFilters' => $this->extractNamedArgument($args, 'allowedFilters'),
            ];

            $offset = $argsStart + strlen($args);
        }

        return $calls;
    }

    private function extractBalancedContent(string $source, int $start): string
    {
        $depth = 1;
        $length = strlen($source);
        $inSingle = false;
        $inDouble = false;

        for ($i = $start; $i < $length; $i++) {
            $char = $source[$i];
            $prev = $i > 0 ? $source[$i - 1] : '';

            if ($char === "'" && ! $inDouble && $prev !== '\\') {
                $inSingle = ! $inSingle;
            } elseif ($char === '"' && ! $inSingle && $prev !== '\\') {
                $inDouble = ! $inDouble;
            } elseif (! $inSingle && ! $inDouble) {
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                    if ($depth === 0) {
                        return substr($source, $start, $i - $start);
                    }
                }
            }
        }

        return substr($source, $start);
    }

    private function findEnclosingMethodName(string $source, int $pos): string
    {
        $before = substr($source, 0, $pos);
        if (preg_match_all('/\bfunction\s+([a-zA-Z0-9_]+)\s*\(/', $before, $matches) > 0) {
            return (string) end($matches[1]);
        }

        return 'unknown';
    }

    private function extractNamedArgument(string $args, string $name): ?string
    {
        if (preg_match('/\b' . preg_quote($name, '/') . '\s*:\s*(.+?)(?=,\s*[a-zA-Z_]+\s*:|$)/s', $args, $match) === 1) {
            return trim($match[1]);
        }

        return null;
    }

    private function extractEnumName(?string $expression): ?string
    {
        if ($expression === null) {
            return null;
        }

        if (preg_match('/([A-Z][a-zA-Z0-9_\\\\]+)::(?:values|cases)\s*\(/', $expression, $match) === 1) {
            return class_basename($match[1]);
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function indexUnitTestFiles(): array
    {
        $unitDir = base_path('tests/Unit');
        if (! is_dir($unitDir)) {
            return [];
        }

        $index = [];
        $finder = (new Finder())
            ->files()
            ->in($unitDir)
            ->name('*Test.php');

        foreach ($finder as $file) {
            $realPath = $file->getRealPath();
            if ($realPath === false) {
                continue;
            }

            $index[basename($realPath)] = $realPath;
        }

        return $index;
    }

    /**
     * @param  array<string, string>  $unitTestIndex
     */
    private function resolveUnitTestPath(string $controllerRelativePath, string $shortName, array $unitTestIndex): ?string
    {
        $subPath = Str::after($controllerRelativePath, 'app/Http/Controllers/');
        $directCandidate = base_path('tests/Unit/' . Str::replaceLast('.php', 'Test.php', $subPath));
        if (is_file($directCandidate)) {
            return $directCandidate;
        }

        return $unitTestIndex[$shortName . 'Test.php'] ?? null;
    }

    /**
     * @return array{ok: bool, status: string, detail: string}
     */
    private function checkUnitTest(?string $testPath, ?string $sortEnum, ?string $filterEnum): array
    {
        if ($testPath === null || ! is_file($testPath)) {
            return [
                'ok' => false,
                'status' => '<error>NO TEST FILE</error>',
                'detail' => 'missing unit test file',
            ];
        }

        $contents = file_get_contents($testPath);
        if ($contents === false) {
            return [
                'ok' => false,
                'status' => '<error>UNREADABLE</error>',
                'detail' => 'could not read unit test file',
            ];
        }

        $testBlock = $this->extractAllowedSortsTestBlock($contents);
        if ($testBlock === null) {
            return [
                'ok' => false,
                'status' => '<error>MISSING TEST</error>',
                'detail' => 'missing "allowed sorts and filters" test in ' . Str::after($testPath, base_path() . DIRECTORY_SEPARATOR),
            ];
        }

        $missingEnums = [];
        $missingLoops = [];

        foreach (array_filter([$sortEnum, $filterEnum]) as $enum) {
            if (! str_contains($testBlock, $enum)) {
                $missingEnums[] = $enum;

                continue;
            }

            if ($this->enumHasCases($enum) && ! $this->hasEnumLoop($testBlock, $enum)) {
                $missingLoops[] = $enum;
            }
        }

        if ($missingEnums !== []) {
            return [
                'ok' => false,
                'status' => '<comment>NO ENUM IN TEST</comment>',
                'detail' => 'test does not reference: ' . implode(', ', $missingEnums),
            ];
        }

        if ($missingLoops !== []) {
            return [
                'ok' => false,
                'status' => '<comment>NO LOOP IN TEST</comment>',
                'detail' => 'test does not loop over: ' . implode(', ', $missingLoops),
            ];
        }

        return [
            'ok' => true,
            'status' => '<info>OK</info>',
            'detail' => 'ok',
        ];
    }

    private function extractAllowedSortsTestBlock(string $contents): ?string
    {
        if (preg_match('/(?:test|it)\(\s*[\'"](?:allowed sorts and filters|allowed_sorts)[\'"]\s*,\s*function\s*\(\s*\)\s*\{/', $contents, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $match[0][1];
        $bracePos = strpos($contents, '{', $start);
        if ($bracePos === false) {
            return null;
        }

        $depth = 0;
        $length = strlen($contents);
        $inSingle = false;
        $inDouble = false;

        for ($i = $bracePos; $i < $length; $i++) {
            $char = $contents[$i];
            $prev = $i > 0 ? $contents[$i - 1] : '';

            if ($char === "'" && ! $inDouble && $prev !== '\\') {
                $inSingle = ! $inSingle;
            } elseif ($char === '"' && ! $inSingle && $prev !== '\\') {
                $inDouble = ! $inDouble;
            } elseif (! $inSingle && ! $inDouble) {
                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return substr($contents, $start, $i - $start + 1);
                    }
                }
            }
        }

        return substr($contents, $start);
    }

    private function enumHasCases(string $enumShortName): bool
    {
        $fqcn = 'App\\Data\\Enum\\' . $enumShortName;
        if (! enum_exists($fqcn)) {
            return true;
        }

        return count((new ReflectionEnum($fqcn))->getCases()) > 0;
    }

    private function hasEnumLoop(string $testBlock, string $enumShortName): bool
    {
        if (preg_match('/foreach\s*\(\s*' . preg_quote($enumShortName, '/') . '::cases\s*\(\s*\)\s+as\s+(\$[a-zA-Z0-9_]+)\s*\)/', $testBlock, $match) === 1) {
            return str_contains($testBlock, $match[1] . '->value');
        }

        return preg_match('/foreach\s*\(\s*' . preg_quote($enumShortName, '/') . '::values\s*\(\s*\)\s+as\s+\$[a-zA-Z0-9_]+\s*\)/', $testBlock) === 1;
    }

    private function isInDiff(string $path): bool
    {
        if ($this->diffFiles === null) {
            return true;
        }

        return isset($this->diffFiles[$this->normalizeRelativePath($path)]);
    }
}
