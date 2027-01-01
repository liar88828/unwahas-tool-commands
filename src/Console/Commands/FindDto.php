<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesIgnoreComments, HandlesPreview, ScansGitDiff, WritesCommandResult};

/**
 * End-to-end Inertia DTO scanner (`php artisan find:dto`).
 */
class FindDto extends Command
{
    use HandlesIgnoreComments;
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:dto
    {--controllers=app/Http/Controllers : Directory to scan for controllers}
    {--pages=resources/js/pages : Directory to scan for Inertia pages}
    {--data=app/Data : Directory containing PHP Spatie Data DTOs}
    {--generated=resources/js/generated/generated.ts : Directory containing generated TypeScript DTOs}
    {--over= : Report over-engineered nested DTO relations in app/Data with <= N properties (e.g. --over=1, --over=2)}
    {--view : Audit TSX view Props interfaces for non-DTO object/array/Record prop types}
    {--report : Show only rows with problems}
    {--diff : Scan only uncommitted controller, page, or DTO files in git}
    {--result : Save output to result file}';

    protected $description = 'Verify Inertia pages, generated TypeScript DTOs, backend service ->through() transformations, flat DTO design, and PHP Spatie Data classes';

    /**
     * Cache of parsed PHP files (absolute path => contents).
     *
     * @var array<string, string>
     */
    private array $fileCache = [];

    public function handle(): int
    {
        $controllersDir = base_path((string) $this->option('controllers'));
        $pagesDir = base_path((string) $this->option('pages'));
        $dataDir = base_path((string) $this->option('data'));
        $generatedDir = base_path((string) $this->option('generated'));

        if (! is_dir($pagesDir)) {
            $this->error("Directory not found: {$pagesDir}");

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $generatedIndex = $this->indexGeneratedTypes($generatedDir);
        $phpDtoIndex = $this->indexPhpDataClasses($dataDir);
        $scanViews = (bool) $this->option('view');

        $rows = [];
        $problemCount = 0;
        $pageToController = [];

        // 1. Scan all controllers for Inertia::render(...) calls (Steps 1 -> 4)
        if (is_dir($controllersDir)) {
            $controllerFinder = Finder::create()
                ->files()
                ->in($controllersDir)
                ->name('*.php')
                ->sortByName();

            foreach ($controllerFinder as $ctrlFile) {
                $ctrlCode = $this->readFile($ctrlFile->getRealPath());
                $ctrlRel = 'app/Http/Controllers/' . str_replace('\\', '/', $ctrlFile->getRelativePathname());
                $ctrlChanged = $diffFiles !== null && isset($diffFiles[$this->normalizeRelativePath($ctrlFile->getRealPath())]);

                foreach ($this->extractInertiaRenders($ctrlCode) as $render) {
                    if ($this->hasIgnoreComment($ctrlCode, $render['offset'])) {
                        continue;
                    }

                    $ctrlLocation = "{$ctrlRel}:{$render['line']}";
                    $page = $render['page'];
                    $pageFile = $this->resolvePageFile($pagesDir, $page);

                    if ($pageFile === null) {
                        if ($diffFiles !== null && ! $ctrlChanged) {
                            continue;
                        }

                        $problemCount++;
                        $rows[] = [$page, $ctrlLocation, '-', 'STEP 1: page file not found'];

                        continue;
                    }

                    $pageChanged = $diffFiles !== null && isset($diffFiles[$this->normalizeRelativePath($pageFile)]);
                    if ($diffFiles !== null && ! $ctrlChanged && ! $pageChanged) {
                        continue;
                    }

                    $viewRel = 'resources/js/pages/' . str_replace('\\', '/', ltrim(str_replace($pagesDir, '', $pageFile), '/\\'));
                    $pageToController[$viewRel] = $ctrlLocation;

                    $propsArg = trim($render['propsArg']);

                    if ($propsArg !== '' && ! str_starts_with($propsArg, '[')) {
                        $problemCount++;
                        $rows[] = [$viewRel, $ctrlLocation, '-', "STEP 1: Inertia::render props must be ['key' => ...]"];
                    }

                    $tsxCode = $this->readFile($pageFile);
                    $propsInterface = $this->detectPropsInterfaceName($tsxCode);
                    $tsxPropTypes = $this->extractTsxPropTypes($tsxCode, $propsInterface);
                    $generatedImports = $this->findGeneratedImports($tsxCode);

                    $methodBody = $this->extractEnclosingMethodBody($ctrlCode, $render['offset']);
                    $passedProps = $this->extractPassedProps($render['propsArg'], $ctrlCode, $methodBody);

                    $checkedAnyDtoProp = false;

                    foreach ($tsxPropTypes as $propName => $propMeta) {
                        if ($this->isIgnoredPropName($propName)) {
                            continue;
                        }

                        $dtoName = $propMeta['dto'];

                        if ($dtoName === null) {
                            continue;
                        }

                        $checkedAnyDtoProp = true;
                        $propLabel = $propMeta['paginated'] ? "{$propName}: PaginatedData<{$dtoName}>" : "{$propName}: {$dtoName}";
                        $viewLocation = $this->formatViewLine($tsxCode, $viewRel, $propName);

                        // Step 2: Check TSX import & generated TS existence
                        if (! isset($generatedImports[$dtoName])) {
                            $problemCount++;
                            $suggestion = $this->suggestGeneratedDto($dtoName, $generatedIndex);
                            $rows[] = [$viewLocation, $ctrlLocation, $propLabel, "STEP 2: not imported from @/generated ({$suggestion})"];

                            continue;
                        }

                        // Step 4: Check PHP Spatie Data class in app/Data
                        $phpDto = $phpDtoIndex[$dtoName] ?? null;

                        if ($phpDto === null) {
                            $problemCount++;
                            $rows[] = [$viewLocation, $ctrlLocation, $propLabel, "STEP 4: missing PHP Data class {$dtoName} in app/Data"];

                            continue;
                        }

                        if (! $phpDto['hasTypeScript']) {
                            $problemCount++;
                            $rows[] = [$viewLocation, $ctrlLocation, $propLabel, "STEP 4: missing #[TypeScript] on {$phpDto['relative']}"];

                            continue;
                        }

                        if (! isset($generatedIndex[$dtoName])) {
                            $problemCount++;
                            $rows[] = [$viewLocation, $ctrlLocation, $propLabel, "STEP 2: {$dtoName} not in generated.ts (run php artisan typescript:transform)"];

                            continue;
                        }

                        // Step 3: Check backend controller/service transformation
                        $expr = $passedProps[$propName] ?? null;

                        if ($expr !== null) {
                            $step3Error = $this->verifyBackendTransformation(
                                expr: $expr,
                                dtoName: $dtoName,
                                expectPaginated: $propMeta['paginated'],
                                ctrlCode: $ctrlCode,
                                ctrlMethodBody: $methodBody,
                            );

                            if ($step3Error !== null) {
                                $problemCount++;
                                $rows[] = [$viewLocation, $ctrlLocation, $propLabel, $step3Error];

                                continue;
                            }
                        }

                        if (! $this->option('report')) {
                            $rows[] = [$viewLocation, $ctrlLocation, $propLabel, 'OK'];
                        }
                    }

                    if (! $checkedAnyDtoProp && ! $this->option('report')) {
                        $rows[] = [$viewRel, $ctrlLocation, '-', 'OK'];
                    }
                }
            }
        }

        // 2. Scan all TSX pages/components for any remaining manual local DTO interfaces (Step 2)
        $pageFinder = Finder::create()
            ->files()
            ->in($pagesDir)
            ->name(['*.tsx', '*.ts'])
            ->notName(['*_old*', '*.old.*'])
            ->sortByName();

        foreach ($pageFinder as $file) {
            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getRealPath())])) {
                continue;
            }

            $relativePath = str_replace('\\', '/', $file->getRelativePathname());
            $viewRel = "resources/js/pages/{$relativePath}";
            $ctrlRef = $pageToController[$viewRel] ?? '-';
            $code = $this->readFile($file->getRealPath());
            $propsInterface = $this->detectPropsInterfaceName($code);
            $manualTypes = $this->findManualDtoDeclarations($code, $propsInterface);

            foreach ($manualTypes as $item) {
                $problemCount++;
                $suggestion = $this->suggestGeneratedDto($item['name'], $generatedIndex);

                $rows[] = [
                    "{$viewRel}:{$item['line']}",
                    $ctrlRef,
                    $item['name'],
                    "STEP 2: MANUAL DTO ({$suggestion})",
                ];
            }

            if ($scanViews) {
                $tsxPropTypes = $this->extractTsxPropTypes($code, $propsInterface);

                foreach ($tsxPropTypes as $propName => $propMeta) {
                    if ($this->isIgnoredPropName($propName) || $propMeta['dto'] !== null) {
                        continue;
                    }

                    if ($this->isAllowedNonDtoPropType($propMeta['rawType'])) {
                        continue;
                    }

                    $viewLocation = $this->formatViewLine($code, $viewRel, $propName);
                    if (preg_match('/^\s*' . preg_quote($propName, '/') . '\??\s*:/m', $code, $pm, PREG_OFFSET_CAPTURE)
                        && $this->hasIgnoreComment($code, $pm[0][1])) {
                        continue;
                    }

                    $problemCount++;
                    $rows[] = [
                        $viewLocation,
                        $ctrlRef,
                        "{$propName}: {$propMeta['rawType']}",
                        'VIEW: non-DTO complex prop type (use Spatie Data DTO)',
                    ];
                }
            }
        }

        // 2b. Scan TSX pages/components for useSWR<DtoType>(Controller.method(...).url) (Steps 1 -> 4)
        foreach ($pageFinder as $file) {
            $pageChanged = $diffFiles !== null && isset($diffFiles[$this->normalizeRelativePath($file->getRealPath())]);
            $relativePath = str_replace('\\', '/', $file->getRelativePathname());
            $code = $this->readFile($file->getRealPath());
            $generatedImports = $this->findGeneratedImports($code);

            foreach ($this->extractSwrCalls($code) as $swr) {
                if ($this->hasIgnoreComment($code, $swr['offset'])) {
                    continue;
                }

                $dtoName = $swr['dto'];
                $tsxLocation = "resources/js/pages/{$relativePath}:{$swr['line']}";
                $endpointLabel = "{$swr['controller']}.{$swr['method']}(): {$dtoName}";
                $ctrlPath = $this->findControllerFile($controllersDir, $swr['controller']);
                $ctrlChanged = $diffFiles !== null && $ctrlPath !== null && isset($diffFiles[$this->normalizeRelativePath($ctrlPath)]);

                if ($diffFiles !== null && ! $pageChanged && ! $ctrlChanged) {
                    continue;
                }

                $ctrlCode = $ctrlPath !== null ? $this->readFile($ctrlPath) : null;
                $ctrlMethod = $ctrlCode !== null ? $this->extractNamedMethod($ctrlCode, $swr['method']) : null;
                $ctrlLocation = $ctrlPath !== null
                    ? 'app/Http/Controllers/' . str_replace('\\', '/', ltrim(str_replace($controllersDir, '', $ctrlPath), '/\\')) . ($ctrlMethod !== null ? ":{$ctrlMethod['line']}" : '')
                    : "{$swr['controller']}::{$swr['method']}";

                // Step 2: Check TSX import & generated TS
                if (! isset($generatedImports[$dtoName])) {
                    $problemCount++;
                    $suggestion = $this->suggestGeneratedDto($dtoName, $generatedIndex);
                    $rows[] = [$tsxLocation, $ctrlLocation, $endpointLabel, "STEP 2: not imported from @/generated ({$suggestion})"];

                    continue;
                }

                if (! isset($phpDtoIndex[$dtoName])) {
                    $problemCount++;
                    $rows[] = [$tsxLocation, $ctrlLocation, $endpointLabel, "STEP 4: missing PHP Data class {$dtoName} in app/Data"];

                    continue;
                }

                if (! isset($generatedIndex[$dtoName])) {
                    $problemCount++;
                    $rows[] = [$tsxLocation, $ctrlLocation, $endpointLabel, "STEP 2: {$dtoName} not in generated.ts (run php artisan typescript:transform)"];

                    continue;
                }

                // Step 3: Trace Controller::method() -> Service -> nested Service/helper
                if ($ctrlCode === null || $ctrlMethod === null) {
                    continue;
                }

                $expectedDto = $this->resolveInnerApiResponseDto($dtoName, $phpDtoIndex) ?? $dtoName;
                $step3Error = $this->verifyBackendTransformation(
                    expr: $ctrlMethod['body'],
                    dtoName: $expectedDto,
                    expectPaginated: false,
                    ctrlCode: $ctrlCode,
                    ctrlMethodBody: $ctrlMethod['body'],
                );

                if ($step3Error !== null) {
                    $problemCount++;
                    $rows[] = [$tsxLocation, $ctrlLocation, $endpointLabel, $step3Error];

                    continue;
                }

                if (! $this->option('report')) {
                    $rows[] = [$tsxLocation, $ctrlLocation, $endpointLabel, 'OK'];
                }
            }
        }

        // 3. Optionally report over-engineered nested DTO relations in app/Data (--over=N)
        $overOption = $this->option('over');
        $hasBareOver = in_array('--over', $_SERVER['argv'] ?? [], true);

        if ($overOption !== null || $hasBareOver) {
            $maxProps = max(1, (int) ($overOption ?: 1));

            foreach ($phpDtoIndex as $parentClass => $parentMeta) {
                if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($parentMeta['path'])])) {
                    continue;
                }

                if (str_contains($this->readFile($parentMeta['path']), '@ignore-FindDto')) {
                    continue;
                }

                foreach ($parentMeta['relations'] as $relation) {
                    $childClass = $relation['dto'];
                    $childMeta = $phpDtoIndex[$childClass] ?? null;

                    if ($childMeta === null) {
                        continue;
                    }

                    $propCount = count($childMeta['props']);

                    if ($propCount <= $maxProps) {
                        $problemCount++;
                        $propDesc = $childMeta['props'] ? implode(', ', $childMeta['props']) : '0 properties';
                        $rows[] = [
                            $parentMeta['relative'],
                            '-',
                            "{$parentClass}::{$relation['prop']} -> {$childClass} ({$propCount} prop)",
                            "OVER-ENGINEERED RELATION (<= {$maxProps}: {$propDesc})",
                        ];
                    }
                }
            }
        }

        $headers = ['View:Line', 'Controller:Line', 'Prop / Type', 'Status'];
        $summary = count($rows) . " row(s), {$problemCount} problem(s) found.";
        $this->table($headers, $rows);
        $this->info($summary);
        $this->writeResultIfRequested($headers, $rows, $summary);

        return $problemCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function readFile(string $path): string
    {
        return $this->fileCache[$path] ??= (string) file_get_contents($path);
    }

    /**
     * Index all PHP Spatie Data classes in `app/Data`.
     *
     * @return array<string, array{path: string, relative: string, hasTypeScript: bool, extendsData: bool, props: array<int, string>, relations: array<int, array{prop: string, dto: string}>}>
     */
    private function indexPhpDataClasses(string $dataDir): array
    {
        $index = [];

        if (! is_dir($dataDir)) {
            return $index;
        }

        foreach (File::allFiles($dataDir) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = $this->readFile($file->getRealPath());

            if (! preg_match('/class\s+(\w+)\s+extends\s+Data\b/', $code, $m)) {
                continue;
            }

            $className = $m[1];
            $index[$className] = [
                'path' => $file->getRealPath(),
                'relative' => 'app/Data/' . str_replace('\\', '/', $file->getRelativePathname()),
                'hasTypeScript' => (bool) preg_match('/#\[\s*TypeScript\b/', $code),
                'extendsData' => true,
                'props' => $this->extractDtoProperties($code),
                'relations' => $this->extractDtoRelations($code),
            ];
        }

        return $index;
    }

    /**
     * Extract nested DTO relations referenced by a Spatie Data class (via type hints or #[DataCollectionOf]).
     *
     * @return array<int, array{prop: string, dto: string}>
     */
    private function extractDtoRelations(string $code): array
    {
        $relations = [];

        if (preg_match('/public\s+function\s+__construct\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
            $openParen = strpos($code, '(', $m[0][1]);
            $params = $openParen !== false ? $this->balanced($code, $openParen) : null;

            if ($params !== null) {
                // Direct DTO property type hint: `public ?BukuWisudawanUserData $user = null`
                if (preg_match_all('/\b(?:public|protected|private)\s+\??([A-Z]\w*)\s+(\$\w+)/', $params, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $relations[] = [
                            'prop' => $match[2],
                            'dto' => $match[1],
                        ];
                    }
                }

                // Collection DTO attribute: `#[DataCollectionOf(ChildData::class)] ... public array $items`
                if (preg_match_all('/#\[DataCollectionOf\(\s*([A-Z]\w*)::class\s*\)\](?:(?!\$).)*?(\$\w+)/s', $params, $colMatches, PREG_SET_ORDER)) {
                    foreach ($colMatches as $match) {
                        $relations[] = [
                            'prop' => $match[2],
                            'dto' => $match[1],
                        ];
                    }
                }
            }
        }

        return $relations;
    }

    /**
     * Extract promoted constructor property names (or public properties) from a Spatie Data class.
     *
     * @return array<int, string>
     */
    private function extractDtoProperties(string $code): array
    {
        $props = [];

        if (preg_match('/public\s+function\s+__construct\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
            $openParen = strpos($code, '(', $m[0][1]);
            $params = $openParen !== false ? $this->balanced($code, $openParen) : null;

            if ($params !== null && preg_match_all('/\b(?:public|protected|private)\s+[^$]*(\$\w+)/', $params, $pm)) {
                return $pm[1];
            }
        }

        if (preg_match_all('/^\s*public\s+(?!function\b)[^$]*(\$\w+)/m', $code, $pm)) {
            $props = $pm[1];
        }

        return $props;
    }

    /**
     * Index all exported TypeScript types/interfaces generated by spatie/laravel-typescript-transformer.
     *
     * @return array<string, string>
     */
    private function indexGeneratedTypes(string $generatedDir): array
    {
        $index = [];

        if (! is_dir($generatedDir)) {
            return $index;
        }

        foreach (File::allFiles($generatedDir) as $file) {
            if ($file->getExtension() !== 'ts') {
                continue;
            }

            $contents = $this->readFile($file->getRealPath());
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $importPath = '@/generated/generated.ts/' . preg_replace('/(?:\/index)?\.ts$/', '', $relative);

            if (preg_match_all('/^\s*export\s+(?:type|interface)\s+(\w+)/m', $contents, $matches)) {
                foreach ($matches[1] as $typeName) {
                    $index[$typeName] = $importPath;
                }
            }
        }

        return $index;
    }

    /**
     * Extract all `Inertia::render('page', <propsArg>)` calls from a controller file.
     *
     * @return array<int, array{page: string, propsArg: string, offset: int, line: int}>
     */
    private function extractInertiaRenders(string $code): array
    {
        $renders = [];

        if (! preg_match_all('/Inertia::render\(\s*[\'"]([^\'"]+)[\'"]/', $code, $matches, PREG_OFFSET_CAPTURE)) {
            return $renders;
        }

        foreach ($matches[0] as $i => [$fullMatch, $offset]) {
            $page = $matches[1][$i][0];
            $openParen = strpos($code, '(', $offset);
            $callBlock = $openParen !== false ? $this->balanced($code, $openParen) : null;

            $propsArg = '';
            if ($callBlock !== null) {
                $inner = substr($callBlock, 1, -1);
                $commaPos = $this->findTopLevelComma($inner);

                if ($commaPos !== false) {
                    $propsArg = trim(substr($inner, $commaPos + 1));
                }
            }

            $renders[] = [
                'page' => $page,
                'propsArg' => $propsArg,
                'offset' => $offset,
                'line' => substr_count($code, "\n", 0, $offset) + 1,
            ];
        }

        return $renders;
    }

    private function formatViewLine(string $tsxCode, string $viewRel, string $propName): string
    {
        if (preg_match('/^\s*' . preg_quote($propName, '/') . '\??\s*:/m', $tsxCode, $m, PREG_OFFSET_CAPTURE)) {
            $line = substr_count($tsxCode, "\n", 0, $m[0][1]) + 1;

            return "{$viewRel}:{$line}";
        }

        return $viewRel;
    }

    private function resolvePageFile(string $pagesDir, string $page): ?string
    {
        foreach (['tsx', 'ts', 'jsx'] as $ext) {
            $candidate = "{$pagesDir}/{$page}.{$ext}";

            if (File::exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Parse the page's Props interface and map each prop name to its referenced DTO type and pagination flag.
     *
     * @return array<string, array{rawType: string, dto: ?string, paginated: bool}>
     */
    private function extractTsxPropTypes(string $tsxCode, ?string $propsInterface): array
    {
        $props = [];
        $body = $this->findPropsInterfaceBody($tsxCode, $propsInterface);

        if ($body === null) {
            return $props;
        }

        foreach ($this->splitTopLevelPropEntries($body) as $line) {
            $line = trim((string) preg_replace('/\/\/.*$/', '', $line));

            if ($line === '' || ! preg_match('/^(\w+)\??\s*:\s*(.+)$/s', $line, $m)) {
                continue;
            }

            $propName = $m[1];
            $rawType = trim((string) preg_replace('/\s+/', ' ', $m[2]));

            $paginated = false;
            $dto = null;

            if (preg_match('/\bPaginatedData<\s*(\w+)\s*>/', $rawType, $pm)) {
                $paginated = true;
                $dto = $this->normalizeDtoCandidate($pm[1]);
            } elseif (preg_match('/\bRecord<[^,]+,\s*(\w+)\s*>/', $rawType, $rm)) {
                $dto = $this->normalizeDtoCandidate($rm[1]);
            } elseif (preg_match('/^(\w+)(?:\[\])?(?:\s*\|\s*null|\s*\|\s*undefined)*$/', $rawType, $dm)) {
                $dto = $this->normalizeDtoCandidate($dm[1]);
            }

            $props[$propName] = [
                'rawType' => $rawType,
                'dto' => $dto,
                'paginated' => $paginated,
            ];
        }

        return $props;
    }

    private function findPropsInterfaceBody(string $tsxCode, ?string $propsInterface): ?string
    {
        if ($propsInterface !== null) {
            $name = preg_quote($propsInterface, '/');

            if (preg_match('/(?:interface\s+' . $name . '\s*\{|type\s+' . $name . '\s*=\s*\{)/', $tsxCode, $m, PREG_OFFSET_CAPTURE)) {
                $bracePos = strpos($tsxCode, '{', $m[0][1]);

                if ($bracePos !== false) {
                    $block = $this->balanced($tsxCode, $bracePos);

                    return $block !== null ? substr($block, 1, -1) : null;
                }
            }
        }

        if (preg_match('/(?:interface\s+\w*Props\s*\{|type\s+\w*Props\s*=\s*\{)/', $tsxCode, $m, PREG_OFFSET_CAPTURE)) {
            $bracePos = strpos($tsxCode, '{', $m[0][1]);

            if ($bracePos !== false) {
                $block = $this->balanced($tsxCode, $bracePos);

                return $block !== null ? substr($block, 1, -1) : null;
            }
        }

        return null;
    }

    private function normalizeDtoCandidate(string $typeName): ?string
    {
        $primitives = [
            'string', 'number', 'boolean', 'any', 'unknown', 'never', 'void', 'null', 'undefined', 'object',
            'Record', 'Array', 'Partial', 'Required', 'Readonly',
            'LucideIcon', 'ReactNode', 'ReactElement', 'ComponentType',
        ];

        if (in_array($typeName, $primitives, true)) {
            return null;
        }

        return $typeName;
    }

    private function isIgnoredPropName(string $propName): bool
    {
        return in_array($propName, ['filters', 'flash', 'errors', 'auth', 'title', 'menu', 'submenu', 'children', 'className'], true);
    }

    /**
     * Split a TypeScript interface/type body into top-level property entries, respecting nested braces/angles/parens.
     *
     * @return array<int, string>
     */
    private function splitTopLevelPropEntries(string $body): array
    {
        $entries = [];
        $current = '';
        $braceDepth = 0;
        $parenDepth = 0;
        $angleDepth = 0;
        $bracketDepth = 0;
        $quote = null;
        $len = strlen($body);

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];

            if ($quote !== null) {
                $current .= $ch;
                if ($ch === $quote && ($i === 0 || $body[$i - 1] !== '\\')) {
                    $quote = null;
                }

                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $current .= $ch;

                continue;
            }

            if ($ch === '{') {
                $braceDepth++;
            } elseif ($ch === '}') {
                $braceDepth = max(0, $braceDepth - 1);
            } elseif ($ch === '(') {
                $parenDepth++;
            } elseif ($ch === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($ch === '[') {
                $bracketDepth++;
            } elseif ($ch === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
            } elseif ($ch === '<') {
                $angleDepth++;
            } elseif ($ch === '>' && ($i === 0 || $body[$i - 1] !== '=')) {
                $angleDepth = max(0, $angleDepth - 1);
            }

            $atTop = $braceDepth === 0 && $parenDepth === 0 && $angleDepth === 0 && $bracketDepth === 0;

            if ($atTop && ($ch === ';' || $ch === "\n")) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $entries[] = $trimmed;
                }
                $current = '';

                continue;
            }

            $current .= $ch;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $entries[] = $trimmed;
        }

        return $entries;
    }

    private function isAllowedNonDtoPropType(string $rawType): bool
    {
        if (str_contains($rawType, '=>') || str_starts_with($rawType, 'React.Dispatch<') || str_starts_with($rawType, 'Dispatch<')) {
            return true;
        }

        // Tuple of primitives, e.g. [number, number]
        if (preg_match('/^\[(?:\s*(?:string|number|boolean|null|undefined)\s*,?)+\]$/', $rawType)) {
            return true;
        }

        // Parenthesized union of DTOs, e.g. (CertificateItemData | PrestasiData | SkpiRecordData)[]
        if (preg_match('/^\(([^)]+)\)(?:\[\])?(?:\s*\|\s*(?:null|undefined))*$/', $rawType, $um)) {
            $unionParts = array_map('trim', explode('|', $um[1]));
            $allDto = collect($unionParts)->every(
                fn(string $p): bool => (bool) preg_match('/^[A-Z]\w*Data$/', $p),
            );
            if ($allDto) {
                return true;
            }
        }

        $parts = array_map('trim', explode('|', $rawType));

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(?:string|number|boolean|null|undefined|void|never|unknown|ReactNode|ReactElement|LucideIcon)(?:\[\])?$/', $part)) {
                continue;
            }

            if (preg_match('/^(?:\'[^\']*\'|"[^"]*"|\d+)$/', $part)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Extract passed prop expressions from the 2nd argument of `Inertia::render(...)`.
     *
     * @return array<string, string>
     */
    private function extractPassedProps(string $propsArg, string $ctrlCode, string $methodBody): array
    {
        $props = [];
        $propsArg = trim($propsArg);

        if ($propsArg === '') {
            return $props;
        }

        // Array literal: ['alurList' => ...]
        if ($propsArg[0] === '[') {
            $inner = substr($propsArg, 1, -1);

            foreach ($this->splitTopLevelCommas($inner) as $entry) {
                if (preg_match('/^\s*[\'"](\w+)[\'"]\s*=>\s*(.+)$/s', $entry, $m)) {
                    $props[$m[1]] = $this->resolveLocalVariable(trim($m[2]), $methodBody);
                }
            }

            return $props;
        }

        // compact('biodata', 'dosenPembimbing', ...)
        if (str_starts_with($propsArg, 'compact(')) {
            if (preg_match_all('/[\'"](\w+)[\'"]/', $propsArg, $m)) {
                foreach ($m[1] as $varName) {
                    $props[$varName] = $this->resolveLocalVariable('$' . $varName, $methodBody);
                }
            }

            return $props;
        }

        // Variable assigned from a service call: `$data = $this->service->getData(); return Inertia::render(..., $data);`
        $resolvedExpr = $this->resolveLocalVariable($propsArg, $methodBody);

        if (preg_match('/\$this->(\w+)->(\w+)\s*\(/', $resolvedExpr, $m)) {
            $target = $this->resolveServiceMethod($ctrlCode, $m[1], $m[2]);

            if ($target !== null) {
                foreach ($this->extractReturnedArrayKeys($target['methodBody']) as $key => $valExpr) {
                    $props[$key] = $valExpr;
                }
            }
        }

        return $props;
    }

    private function resolveLocalVariable(string $expr, string $methodBody): string
    {
        if (preg_match('/^\$(\w+)$/', $expr, $m)) {
            $var = preg_quote($m[1], '/');

            if (preg_match('/\$' . $var . '\s*=\s*([^;]+);/s', $methodBody, $assign)) {
                return trim($assign[1]);
            }
        }

        return $expr;
    }

    /**
     * Extract `'key' => expr` entries from return array literals inside a service method body.
     *
     * @return array<string, string>
     */
    private function extractReturnedArrayKeys(string $methodBody): array
    {
        $result = [];

        if (! preg_match('/return\s*\[/s', $methodBody, $m, PREG_OFFSET_CAPTURE)) {
            return $result;
        }

        $bracketPos = strpos($methodBody, '[', $m[0][1]);

        if ($bracketPos === false) {
            return $result;
        }

        $arr = $this->balanced($methodBody, $bracketPos);

        if ($arr === null) {
            return $result;
        }

        foreach ($this->splitTopLevelCommas(substr($arr, 1, -1)) as $entry) {
            if (preg_match('/^\s*[\'"](\w+)[\'"]\s*=>\s*(.+)$/s', $entry, $kv)) {
                $result[$kv[1]] = $this->resolveLocalVariable(trim($kv[2]), $methodBody);
            }
        }

        return $result;
    }

    /**
     * Step 3: Verify that the backend expression or target service/controller method transforms data using `$dtoName`.
     */
    private function verifyBackendTransformation(
        string $expr,
        string $dtoName,
        bool $expectPaginated,
        string $ctrlCode,
        string $ctrlMethodBody,
    ): ?string {
        // Direct reference in controller expression
        if ($this->codeTransformsWithDto($expr, $dtoName, $expectPaginated)) {
            return null;
        }

        // Check if expression is an inline `->paginate(...)` in controller without `->through(...)`
        if ($expectPaginated && str_contains($expr, '->paginate(') && ! str_contains($expr, '->through(')) {
            return "STEP 3: missing ->through({$dtoName}) on paginate()";
        }

        // Follow `$this->serviceProp->method(...)`
        if (preg_match('/\$this->(\w+)->(\w+)\s*\(/', $expr, $m)) {
            $target = $this->resolveServiceMethod($ctrlCode, $m[1], $m[2]);

            if ($target !== null) {
                return $this->verifyTargetMethodBody(
                    target: $target,
                    dtoName: $dtoName,
                    expectPaginated: $expectPaginated,
                );
            }
        }

        // Follow `$this->helperMethod(...)` on the same controller
        if (preg_match('/\$this->(\w+)\s*\(/', $expr, $m)) {
            $helper = $this->extractNamedMethod($ctrlCode, $m[1]);

            if ($helper !== null) {
                // If the controller helper delegates to `$this->serviceProp->method(...)`, follow it
                if (preg_match('/\$this->(\w+)->(\w+)\s*\(/', $helper['body'], $sm)) {
                    $target = $this->resolveServiceMethod($ctrlCode, $sm[1], $sm[2]);

                    if ($target !== null) {
                        return $this->verifyTargetMethodBody(
                            target: $target,
                            dtoName: $dtoName,
                            expectPaginated: $expectPaginated,
                        );
                    }
                }

                return $this->verifyCodeBlock(
                    body: $helper['body'],
                    dtoName: $dtoName,
                    expectPaginated: $expectPaginated,
                    locationLabel: "self::{$m[1]}:{$helper['line']}",
                );
            }
        }

        if ($this->codeTransformsWithDto($ctrlMethodBody, $dtoName, $expectPaginated)) {
            return null;
        }

        return null;
    }

    /**
     * @param  array{className: string, relativePath: string, methodName: string, methodLine: int, methodBody: string, fullCode: string}  $target
     */
    private function verifyTargetMethodBody(array $target, string $dtoName, bool $expectPaginated): ?string
    {
        $body = $target['methodBody'];

        // Follow 1-hop service-to-service delegation (`return $this->otherService->method(...)`)
        if (preg_match('/return\s+\$this->(\w+)->(\w+)\s*\(/', $body, $delegated)) {
            $nextTarget = $this->resolveServiceMethod($target['fullCode'], $delegated[1], $delegated[2]);

            if ($nextTarget !== null) {
                return $this->verifyTargetMethodBody($nextTarget, $dtoName, $expectPaginated);
            }
        }

        // Also include bodies of private/protected helper methods called via `$this->helper(` inside the service
        if (preg_match_all('/\$this->(\w+)\s*\(/', $body, $calls)) {
            foreach (array_unique($calls[1]) as $calledMethod) {
                $sub = $this->extractNamedMethod($target['fullCode'], $calledMethod);

                if ($sub !== null) {
                    $body .= "\n" . $sub['body'];
                }
            }
        }

        $label = "{$target['className']}::{$target['methodName']} ({$target['relativePath']}:{$target['methodLine']})";

        return $this->verifyCodeBlock($body, $dtoName, $expectPaginated, $label);
    }

    private function verifyCodeBlock(string $body, string $dtoName, bool $expectPaginated, string $locationLabel): ?string
    {
        if ($expectPaginated) {
            $hasPaginate = (bool) preg_match('/->(?:paginate|simplePaginate|cursorPaginate)\s*\(/', $body);
            $hasThrough = str_contains($body, '->through(') || str_contains($body, "{$dtoName}::collect(");

            if ($hasPaginate && ! $hasThrough) {
                return "STEP 3: missing ->through({$dtoName}) in {$locationLabel}";
            }

            if (! $this->codeReferencesDto($body, $dtoName)) {
                return "STEP 3: missing {$dtoName} transformation in {$locationLabel}";
            }

            return null;
        }

        if (! $this->codeReferencesDto($body, $dtoName)) {
            return "STEP 3: missing {$dtoName} in {$locationLabel}";
        }

        return null;
    }

    private function codeTransformsWithDto(string $code, string $dtoName, bool $expectPaginated): bool
    {
        if (! $this->codeReferencesDto($code, $dtoName)) {
            return false;
        }

        if ($expectPaginated) {
            return str_contains($code, '->through(') || str_contains($code, "{$dtoName}::collect(");
        }

        return true;
    }

    private function codeReferencesDto(string $code, string $dtoName): bool
    {
        return (bool) preg_match('/\b' . preg_quote($dtoName, '/') . '\b/', $code);
    }

    /**
     * Resolve `$this->$propertyName->$methodName()` on a controller to the target service file & method body.
     *
     * @return array{className: string, relativePath: string, methodName: string, methodLine: int, methodBody: string, fullCode: string}|null
     */
    private function resolveServiceMethod(string $ctrlCode, string $propertyName, string $methodName): ?array
    {
        $propPattern = '/(?:protected|private|public)\s+(?:readonly\s+)?(\??[A-Za-z_\\\\]\w*)\s+\$' . preg_quote($propertyName, '/') . '\b/';

        if (! preg_match($propPattern, $ctrlCode, $m)) {
            return null;
        }

        $shortOrFqcn = ltrim($m[1], '?\\');
        $fqcn = $this->resolveImportedClass($ctrlCode, $shortOrFqcn);

        $relativePath = str_replace('\\', '/', preg_replace('/^App\\\\/', 'app/', $fqcn)) . '.php';
        $fullPath = base_path($relativePath);

        if (! File::exists($fullPath)) {
            return null;
        }

        $serviceCode = $this->readFile($fullPath);
        $method = $this->extractNamedMethod($serviceCode, $methodName);

        if ($method === null) {
            return null;
        }

        $shortClass = class_basename($fqcn);

        return [
            'className' => $shortClass,
            'relativePath' => $relativePath,
            'methodName' => $methodName,
            'methodLine' => $method['line'],
            'methodBody' => $method['body'],
            'fullCode' => $serviceCode,
        ];
    }

    private function resolveImportedClass(string $code, string $typeName): string
    {
        if (str_contains($typeName, '\\')) {
            return $typeName;
        }

        // Direct use statement: `use App\Http\Services\AlurPendaftaranService;`
        if (preg_match('/^\s*use\s+([^;{]+\\\\' . preg_quote($typeName, '/') . ')\s*;/m', $code, $m)) {
            return trim($m[1]);
        }

        // Grouped use statement: `use App\Http\Services\Observability\{UserTracerService, ...};`
        if (preg_match_all('/^\s*use\s+([^;{]+)\\\\\{([^}]+)\}\s*;/m', $code, $grouped, PREG_SET_ORDER)) {
            foreach ($grouped as $g) {
                $prefix = trim($g[1]);
                foreach (explode(',', $g[2]) as $item) {
                    $item = trim($item);
                    if ($item === $typeName || str_ends_with($item, "\\{$typeName}")) {
                        return "{$prefix}\\{$item}";
                    }
                }
            }
        }

        // Fallback: check common service namespaces
        foreach (["App\\Http\\Services\\{$typeName}", "App\\Services\\{$typeName}"] as $candidate) {
            $rel = str_replace('\\', '/', preg_replace('/^App\\\\/', 'app/', $candidate)) . '.php';
            if (File::exists(base_path($rel))) {
                return $candidate;
            }
        }

        return $typeName;
    }

    /**
     * Extract a named method's body and declaration line from PHP source code.
     *
     * @return array{line: int, body: string}|null
     */
    private function extractNamedMethod(string $code, string $methodName): ?array
    {
        if (! preg_match('/\bfunction\s+' . preg_quote($methodName, '/') . '\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $offset = $m[0][1];
        $line = substr_count($code, "\n", 0, $offset) + 1;
        $parenPos = strpos($code, '(', $offset);
        $params = $parenPos !== false ? $this->balanced($code, $parenPos) : null;
        $searchFrom = $params !== null ? $parenPos + strlen($params) : $offset;
        $bracePos = strpos($code, '{', $searchFrom);

        if ($bracePos === false) {
            return null;
        }

        $body = $this->balanced($code, $bracePos) ?? '';

        return [
            'line' => $line,
            'body' => $body,
        ];
    }

    private function extractEnclosingMethodBody(string $code, int $offset): string
    {
        $before = substr($code, 0, $offset);

        if (! preg_match_all('/\bfunction\s+([A-Za-z_]\w*)\s*\(/', $before, $matches)) {
            return '';
        }

        $methodName = end($matches[1]);

        return $this->extractNamedMethod($code, $methodName)['body'] ?? '';
    }

    /**
     * Detect the Props interface name used by the default-exported React page component.
     */
    private function detectPropsInterfaceName(string $code): ?string
    {
        if (preg_match('/export\s+default\s+function\s+\w+\s*\([^)]*:\s*(\w+)/s', $code, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Find local object interface/type declarations that look like manual DTOs.
     *
     * @return array<int, array{name: string, line: int}>
     */
    private function findManualDtoDeclarations(string $code, ?string $propsInterface): array
    {
        $results = [];

        $pattern = '/^\s*(?:export\s+)?(?:interface\s+(\w+)(?:\s+extends\s+[^{]+)?\s*\{|type\s+(\w+)\s*=\s*\{)/m';

        if (! preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE)) {
            return $results;
        }

        foreach ($matches[0] as $i => [$fullMatch, $offset]) {
            $name = $matches[1][$i][0] !== '' ? $matches[1][$i][0] : $matches[2][$i][0];

            if ($name === '' || $this->isPropsInterface($name, $propsInterface)) {
                continue;
            }

            if ($this->hasIgnoreComment($code, $offset)) {
                continue;
            }

            $line = substr_count($code, "\n", 0, $offset) + 1;

            $results[] = [
                'name' => $name,
                'line' => $line,
            ];
        }

        return $results;
    }

    private function isPropsInterface(string $name, ?string $propsInterface): bool
    {
        if ($propsInterface !== null && $name === $propsInterface) {
            return true;
        }

        return str_ends_with($name, 'Props');
    }

    private function hasIgnoreComment(string $code, int $offset): bool
    {
        return $this->hasIgnoreAtOffset($code, $offset);
    }

    /**
     * Extract type names imported from `@/generated/generated.ts/...`.
     *
     * @return array<string, string> Map of TypeName => import path
     */
    private function findGeneratedImports(string $code): array
    {
        $imported = [];

        if (preg_match_all('/import\s+(?:type\s+)?\{([^}]+)\}\s+from\s+[\'"](@\/generated\/[^\'"]+)[\'"]/', $code, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $block = $m[1];
                $path = $m[2];

                foreach (explode(',', $block) as $part) {
                    $clean = trim(preg_replace('/\btype\s+/', '', $part) ?? '');

                    if ($clean !== '') {
                        $imported[$clean] = $path;
                    }
                }
            }
        }

        return $imported;
    }

    /**
     * Suggest an existing generated Spatie Data TypeScript type when a match exists.
     *
     * @param  array<string, string>  $generatedIndex
     */
    private function suggestGeneratedDto(string $name, array $generatedIndex): string
    {
        $candidates = [
            $name,
            "{$name}Data",
            preg_replace('/(?:Item|Detail|Row)$/', '', $name) . 'Data',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== 'Data' && isset($generatedIndex[$candidate])) {
                return "Use {$candidate} ({$generatedIndex[$candidate]})";
            }
        }

        return 'Create Spatie Data DTO & run typescript:transform';
    }

    /**
     * Return the bracket-balanced text starting at `$start`, skipping string literals.
     */
    private function balanced(string $s, int $start): ?string
    {
        $depth = 0;
        $quote = null;
        $len = strlen($s);

        for ($i = $start; $i < $len; $i++) {
            $c = $s[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '[' || $c === '{' || $c === '(') {
                $depth++;
            } elseif ($c === ']' || $c === '}' || $c === ')') {
                if (--$depth === 0) {
                    return substr($s, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    private function findTopLevelComma(string $s): int|false
    {
        $depth = 0;
        $quote = null;
        $len = strlen($s);

        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '[' || $c === '{' || $c === '(') {
                $depth++;
            } elseif ($c === ']' || $c === '}' || $c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                return $i;
            }
        }

        return false;
    }

    /**
     * Split a string on top-level commas.
     *
     * @return array<int, string>
     */
    private function splitTopLevelCommas(string $s): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $len = strlen($s);
        $last = 0;

        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '[' || $c === '{' || $c === '(') {
                $depth++;
            } elseif ($c === ']' || $c === '}' || $c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = substr($s, $last, $i - $last);
                $last = $i + 1;
            }
        }

        $tail = trim(substr($s, $last));

        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    /**
     * Extract `useSWR<DtoType>(Controller.method(...).url, ...)` calls from TSX source code.
     *
     * @return array<int, array{dto: string, controller: string, method: string, line: int, offset: int}>
     */
    private function extractSwrCalls(string $code): array
    {
        $calls = [];
        $pattern = '/useSWR<\s*(\w+)\s*>\(\s*(\w+)\.(\w+)\s*\(/';

        if (! preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE)) {
            return $calls;
        }

        foreach ($matches[0] as $i => [$full, $offset]) {
            $dto = $matches[1][$i][0];

            if ($this->normalizeDtoCandidate($dto) === null) {
                continue;
            }

            $calls[] = [
                'dto' => $dto,
                'controller' => $matches[2][$i][0],
                'method' => $matches[3][$i][0],
                'line' => substr_count($code, "\n", 0, $offset) + 1,
                'offset' => $offset,
            ];
        }

        return $calls;
    }

    private function findControllerFile(string $controllersDir, string $controllerName): ?string
    {
        if (! is_dir($controllersDir)) {
            return null;
        }

        foreach (File::allFiles($controllersDir) as $file) {
            if ($file->getFilename() === "{$controllerName}.php") {
                return $file->getRealPath();
            }
        }

        return null;
    }

    /**
     * For `*ApiResponseData` wrapper DTOs, resolve the inner `$data` DTO class name if present.
     *
     * @param  array<string, array{path: string, relative: string, hasTypeScript: bool, extendsData: bool, props: array<int, string>, relations: array<int, array{prop: string, dto: string}>}>  $phpDtoIndex
     */
    private function resolveInnerApiResponseDto(string $dtoName, array $phpDtoIndex): ?string
    {
        if (! str_ends_with($dtoName, 'ApiResponseData')) {
            return null;
        }

        $meta = $phpDtoIndex[$dtoName] ?? null;

        if ($meta === null) {
            return null;
        }

        foreach ($meta['relations'] as $relation) {
            if ($relation['prop'] === '$data') {
                return $relation['dto'];
            }
        }

        return null;
    }
}
