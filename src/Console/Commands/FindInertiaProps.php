<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindInertiaProps extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:inertia-props
        {controller? : Controller and method, e.g. MasterSoalController@index}
        {--execute : Execute the changes instead of only scanning}
        {--only-invalid : Only show invalid, skipped, or changed results}
        {--diff : Scan only uncommitted controller or page files in git}
        {--result : Save output to result file}';

    protected $description = 'Scan and update Inertia React Props types';

    public function handle(): int
    {
        $controllerAction = $this->argument('controller');

        if ($controllerAction !== null) {
            return $this->scanControllerAction($controllerAction);
        }

        return $this->scanAllControllers();
    }

    /**
     * Scan a single Controller@method.
     */
    private function scanControllerAction(
        string $controllerAction,
    ): int {
        try {
            [$controller, $method] = $this->parseControllerAction(
                $controllerAction,
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $propsType = $this->makePropsTypeName(
            controller: $controller,
            method: $method,
        );

        $controllerPath = $this->findController($controller);

        if ($controllerPath === null) {
            $this->error(
                "Controller [{$controller}] not found.",
            );

            return self::FAILURE;
        }

        $controllerContent = File::get($controllerPath);

        $render = $this->findInertiaRenderPage(
            content: $controllerContent,
            method: $method,
        );

        if ($render === null) {
            $this->error(
                "Method [{$controller}@{$method}] does not contain a valid Inertia::render().",
            );

            return self::FAILURE;
        }

        $tsxPath = $this->findReactPage(
            $render['page'],
        );

        if ($tsxPath === null) {
            $this->error(
                "React page for [{$render['page']}] was not found.",
            );

            return self::FAILURE;
        }

        $result = $this->processProps(
            tsxPath: $tsxPath,
            propsType: $propsType,
            inertiaProps: $render['props'],
        );

        $controllerRelativePath = $this->relativePath(
            $controllerPath,
        );

        $viewPath = $this->relativePath(
            $tsxPath,
        );

        // Already valid
        if ($result['valid']) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'VALID',
            );

            return self::SUCCESS;
        }

        // Scan only
        if (! $this->option('execute') && ! $this->isPreview()) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'INVALID',
            );

            $this->newLine();

            $this->components->info(
                'Scan only. No files were changed.',
            );

            $this->line(
                'Use <comment>--execute</comment> to apply the changes.',
            );

            return self::FAILURE;
        }

        // Cannot safely update
        if (! $result['can_execute']) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'SKIPPED',
            );

            $this->error(
                'The Props type could not be safely changed.',
            );

            return self::FAILURE;
        }

        // Replacement failed
        if ($result['updated_content'] === null) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'SKIPPED',
            );

            $this->error(
                'No replacement was made.',
            );

            return self::FAILURE;
        }

        // Execute update (or preview)
        if ($this->isPreview()) {
            $original = File::exists($tsxPath) ? File::get($tsxPath) : '';
            $this->previewLocation(
                $tsxPath,
                $this->firstChangedLine($original, (string) $result['updated_content']),
                'would update Props type',
            );

            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'PREVIEW',
            );

            $this->newLine();
            $this->components->info('Preview mode: no files were modified.');

            return self::SUCCESS;
        }

        File::put(
            $tsxPath,
            $result['updated_content'],
        );

        $this->displayResult(
            controller: $controller,
            method: $method,
            controllerPath: $controllerRelativePath,
            viewPath: $viewPath,
            result: $result,
            status: 'UPDATED',
        );

        return self::SUCCESS;
    }

    /**
     * Scan all controllers containing Inertia::render().
     */
    private function scanAllControllers(): int
    {
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $controllersPath = app_path('Http/Controllers');

        $files = File::allFiles($controllersPath);

        $total = 0;
        $valid = 0;
        $invalid = 0;
        $changed = 0;
        $skipped = 0;

        $this->newLine();

        $this->components->info(
            $this->option('execute')
                ? 'Scanning all controllers and executing changes...'
                : 'Scanning all controllers...',
        );

        $this->newLine();

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $controllerChanged = $diffFiles !== null && isset($diffFiles[$this->normalizeRelativePath($file->getPathname())]);
            $controller = $file->getFilenameWithoutExtension();

            $controllerContent = File::get(
                $file->getPathname(),
            );

            $methods = $this->findInertiaMethods(
                $controllerContent,
            );

            foreach ($methods as $method) {
                if ($diffFiles !== null && ! $controllerChanged) {
                    $render = $this->findInertiaRenderPage(
                        content: $controllerContent,
                        method: $method,
                    );
                    $tsxPath = $render !== null ? $this->findReactPage($render['page']) : null;
                    $pageChanged = $tsxPath !== null && isset($diffFiles[$this->normalizeRelativePath($tsxPath)]);

                    if (! $pageChanged) {
                        continue;
                    }
                }

                $total++;

                $result = $this->processControllerAction(
                    controller: $controller,
                    method: $method,
                    controllerPath: $file->getPathname(),
                    controllerContent: $controllerContent,
                );

                match ($result) {
                    'valid' => $valid++,
                    'invalid' => $invalid++,
                    'changed' => $changed++,
                    default => $skipped++,
                };
            }
        }

        $this->newLine();

        $this->components->info(
            'Scan completed.',
        );

        $resultRows = [
            ['Total', $total],
            ['Valid', $valid],
            ['Invalid', $invalid],
            ['Changed', $changed],
            ['Skipped', $skipped],
        ];
        $this->table(['Result', 'Count'], $resultRows);
        $this->writeResultIfRequested(['Result', 'Count'], $resultRows, "Scanned {$total} Inertia action(s): {$valid} valid, {$invalid} invalid, {$changed} changed, {$skipped} skipped.");

        if (! $this->option('execute')) {
            $this->newLine();

            $this->components->info(
                'Scan only. No files were changed.',
            );

            if ($invalid > 0) {
                $this->line(
                    'Use <comment>--execute</comment> to apply valid changes.',
                );
            }
        }

        return $invalid > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * Find all controller methods containing Inertia::render().
     *
     * @return list<string>
     */
    private function findInertiaMethods(
        string $content,
    ): array {
        preg_match_all(
            '/(?:public\s+|protected\s+|private\s+)?function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\([^)]*\)/',
            $content,
            $matches,
        );

        $methods = [];

        foreach ($matches[1] as $method) {
            $methodContent = $this->getMethodContent(
                content: $content,
                method: $method,
            );

            if (
                $methodContent !== null
                && str_contains(
                    $methodContent,
                    'Inertia::render(',
                )
            ) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    /**
     * Extract the content of a PHP method.
     */
    private function getMethodContent(string $content, string $method): ?string
    {
        $pattern = sprintf(
            '/(?:public\s+|protected\s+|private\s+)?function\s+%s\s*\([^)]*\)\s*(?::\s*[^{]+)?\s*\{/s',
            preg_quote($method, '/'),
        );

        if (! preg_match(
            $pattern,
            $content,
            $match,
            PREG_OFFSET_CAPTURE,
        )) {
            return null;
        }

        $start = $match[0][1]
            + strlen($match[0][0]);

        $length = strlen($content);
        $depth = 1;

        for ($i = $start; $i < $length; $i++) {
            if ($content[$i] === '{') {
                $depth++;
            } elseif ($content[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr(
                        $content,
                        $start,
                        $i - $start,
                    );
                }
            }
        }

        return null;
    }

    /**
     * @return 'valid'|'invalid'|'changed'|'skipped'
     */
    private function processControllerAction(
        string $controller,
        string $method,
        string $controllerPath,
        string $controllerContent,
    ): string {
        $propsType = $this->makePropsTypeName(
            controller: $controller,
            method: $method,
        );

        $render = $this->findInertiaRenderPage(
            content: $controllerContent,
            method: $method,
        );

        if ($render === null) {
            return 'skipped';
        }

        $tsxPath = $this->findReactPage(
            $render['page'],
        );

        if ($tsxPath === null) {
            $this->warn(
                "{$controller}@{$method}: React page not found [{$render['page']}]",
            );

            return 'skipped';
        }

        $result = $this->processProps(
            tsxPath: $tsxPath,
            propsType: $propsType,
            inertiaProps: $render['props'],
        );

        $controllerRelativePath = $this->relativePath(
            $controllerPath,
        );

        $viewPath = $this->relativePath(
            $tsxPath,
        );

        // VALID
        if ($result['valid']) {
            if (! $this->option('only-invalid')) {
                $this->displayResult(
                    controller: $controller,
                    method: $method,
                    controllerPath: $controllerRelativePath,
                    viewPath: $viewPath,
                    result: $result,
                    status: 'VALID',
                );
            }

            return 'valid';
        }

        // INVALID / SCAN ONLY
        if (! $this->option('execute') && ! $this->isPreview()) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'INVALID',
            );

            return 'invalid';
        }

        // Cannot safely execute
        if (! $result['can_execute']) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'SKIPPED',
            );

            return 'skipped';
        }

        // Execute replacement
        if ($result['updated_content'] === null) {
            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'SKIPPED',
            );

            return 'skipped';
        }

        if ($this->isPreview()) {
            $original = File::exists($tsxPath) ? File::get($tsxPath) : '';
            $this->previewLocation(
                $tsxPath,
                $this->firstChangedLine($original, (string) $result['updated_content']),
                'would update Props type',
            );

            $this->displayResult(
                controller: $controller,
                method: $method,
                controllerPath: $controllerRelativePath,
                viewPath: $viewPath,
                result: $result,
                status: 'PREVIEW',
            );

            return 'changed';
        }

        File::put(
            $tsxPath,
            $result['updated_content'],
        );

        $this->displayResult(
            controller: $controller,
            method: $method,
            controllerPath: $controllerRelativePath,
            viewPath: $viewPath,
            result: $result,
            status: 'UPDATED',
        );

        return 'changed';
    }

    /**
     * @param  list<string>  $inertiaProps
     * @return array{
     *     valid: bool,
     *     can_execute: bool,
     *     current_types: list<string>,
     *     expected_type: string,
     *     updated_content: string|null,
     * }
     */
    private function processProps(
        string $tsxPath,
        string $propsType,
        array $inertiaProps,
    ): array {
        $content = File::get($tsxPath);

        $currentTypes = $this->findPropsTypes(
            $content,
        );

        $valid = count($currentTypes) === 1
            && $currentTypes[0] === $propsType;

        if ($valid) {
            return [
                'valid' => true,
                'can_execute' => true,
                'current_types' => $currentTypes,
                'expected_type' => $propsType,
                'updated_content' => null,
            ];
        }

        /*
         * We only execute if exactly one component Props
         * type was found.
         */
        $canExecute = count($currentTypes) === 1;

        $updatedContent = null;

        if ($canExecute) {
            $updatedContent = $this->replacePropsType(
                content: $content,
                currentPropsType: $currentTypes[0],
                propsType: $propsType,
            );
        }

        return [
            'valid' => false,
            'can_execute' => $canExecute
                && $updatedContent !== null
                && $updatedContent !== $content,
            'current_types' => $currentTypes,
            'expected_type' => $propsType,
            'updated_content' => $updatedContent,
        ];
    }

    /**
     * Find Props types used by React components.
     *
     * @return list<string>
     */
    private function findPropsTypes(
        string $content,
    ): array {
        $pattern = '/export\s+default\s+function\s+\w+\s*\(\s*\{.*?\}\s*:\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)/s';

        preg_match_all(
            $pattern,
            $content,
            $matches,
        );

        return array_values(
            array_unique(
                $matches[1],
            ),
        );
    }

    /**
     * Find the Inertia page and props inside a controller method.
     *
     * @return array{
     *     page: string,
     *     props: list<string>
     * }|null
     */
    private function findInertiaRenderPage(
        string $content,
        string $method,
    ): ?array {
        $methodContent = $this->getMethodContent(
            content: $content,
            method: $method,
        );

        if ($methodContent === null) {
            return null;
        }

        $renderPattern = '/Inertia::render\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*\[(.*?)\]\s*\)/s';

        if (! preg_match(
            $renderPattern,
            $methodContent,
            $renderMatch,
        )) {
            return null;
        }

        $page = $renderMatch[1];
        $propsContent = $renderMatch[2];

        preg_match_all(
            '/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*=>/',
            $propsContent,
            $propMatches,
        );

        return [
            'page' => $page,
            'props' => $propMatches[1],
        ];
    }

    /**
     * Find React page from the Inertia page name.
     */
    private function findReactPage(
        string $page,
    ): ?string {
        $basePath = resource_path('js/pages');

        $relativePath = str_replace(
            '/',
            DIRECTORY_SEPARATOR,
            $page,
        );

        foreach (
            [
                'tsx',
                'ts',
                'jsx',
                'js',
            ] as $extension
        ) {
            $path = $basePath
                . DIRECTORY_SEPARATOR
                . $relativePath
                . '.'
                . $extension;

            if (File::exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Find a controller by filename.
     */
    private function findController(
        string $controller,
    ): ?string {
        $controllersPath = app_path(
            'Http/Controllers',
        );

        foreach (File::allFiles($controllersPath) as $file) {
            if (
                $file->getFilenameWithoutExtension()
                === $controller
            ) {
                return $file->getPathname();
            }
        }

        return null;
    }

    /**
     * Parse Controller@method.
     *
     * @return array{0: string, 1: string}
     */
    private function parseControllerAction(
        string $controllerAction,
    ): array {
        if (! str_contains(
            $controllerAction,
            '@',
        )) {
            throw new RuntimeException(
                'Invalid format. Use Controller@method, e.g. MasterSoalController@index.',
            );
        }

        [$controller, $method] = explode(
            '@',
            $controllerAction,
            2,
        );

        if (
            $controller === ''
            || $method === ''
        ) {
            throw new RuntimeException(
                'Invalid format. Use Controller@method, e.g. MasterSoalController@index.',
            );
        }

        return [
            $controller,
            $method,
        ];
    }

    /**
     * Generate the expected Props type.
     */
    private function makePropsTypeName(
        string $controller,
        string $method,
    ): string {
        return $controller . ucfirst($method);
    }

    /**
     * Replace the existing Props type.
     */
    private function replacePropsType(
        string $content,
        string $currentPropsType,
        string $propsType,
    ): ?string {
        $patterns = [
            '/(\}\s*:\s*)'
                . preg_quote($currentPropsType, '/')
                . '(\s*\)\s*\{)/',

            '/(\}\s*:\s*)'
                . preg_quote($currentPropsType, '/')
                . '(\s*\)\s*=>)/',

            '/(\}\s*:\s*)'
                . preg_quote($currentPropsType, '/')
                . '(\s*[,])/',
        ];

        foreach ($patterns as $pattern) {
            $updated = preg_replace(
                $pattern,
                '$1' . $propsType . '$2',
                $content,
                1,
            );

            if (
                $updated !== null
                && $updated !== $content
            ) {
                return $updated;
            }
        }

        return null;
    }

    /**
     * @param array{
     *     valid: bool,
     *     can_execute: bool,
     *     current_types: list<string>,
     *     expected_type: string,
     *     updated_content: string|null,
     * } $result
     */
    private function displayResult(
        string $controller,
        string $method,
        string $controllerPath,
        string $viewPath,
        array $result,
        string $status,
    ): void {
        $currentProps = $result['current_types'] === []
            ? '<none>'
            : implode(', ', $result['current_types']);

        $statusOutput = match ($status) {
            'VALID' => '<fg=green>VALID</>',
            'UPDATED' => '<fg=green>UPDATED</>',
            'INVALID' => '<fg=yellow>INVALID</>',
            'SKIPPED' => '<fg=red>SKIPPED</>',
            default => $status,
        };

        $this->newLine();

        $this->line("Controller : {$controller}");
        $this->line("Method     : {$method}");
        $this->line("Location   : {$controllerPath}");
        $this->line("View       : {$viewPath}");

        $this->newLine();

        $this->line("Props      : {$currentProps}");
        $this->line("Expected   : {$result['expected_type']}");
        $this->line("Status     : {$statusOutput}");
    }

    private function relativePath(string $path): string
    {
        return str_replace(
            base_path() . DIRECTORY_SEPARATOR,
            '',
            $path,
        );
    }
}
