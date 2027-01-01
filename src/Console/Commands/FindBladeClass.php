<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\File;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindBladeClass extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    protected $signature = 'find:blade-class
                            {--path=resources/views : Path to scan for blade files}
                            {--ignore=* : Class names (short or FQCN) to skip}
                            {--diff : Scan only uncommitted blade files in git}
                            {--result : Save output to result file}';

    protected $description = 'Scan Blade files for their referenced class in the leading comment and report when it does not exist';

    /**
     * Class names to always skip (short name or FQCN).
     *
     * @var array<int, string>
     */
    protected array $ignoreList = [
        // 'SertifikatController',
    ];

    public function handle(): int
    {
        $basePath = base_path($this->option('path'));
        $ignoreList = array_merge($this->ignoreList, $this->option('ignore'));

        if (! File::isDirectory($basePath)) {
            $this->error("Path not found: {$basePath}");

            return self::FAILURE;
        }

        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;
        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $files = File::allFiles($basePath);
        $notExist = [];
        $noComment = [];
        $checked = 0;
        $skipped = 0;
        $explicitlyIgnored = 0;

        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($file->getPathname())])) {
                continue;
            }

            $contents = File::get($file->getPathname());
            $relativePath = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());

            // Route-based reference: {{-- route /pimpinan/dashboard --}}
            $routeUri = $this->extractRouteReference($contents);

            if ($routeUri !== null) {
                $checked++;

                if (! $this->routeUriExists($routeUri)) {
                    $notExist[] = [$relativePath, "route: /{$routeUri}", 'route not exist'];
                }

                continue;
            }

            // Class-based reference: class X@method
            $references = $this->extractClassReferences($contents);

            if (empty($references)) {
                $noComment[] = $relativePath;

                continue;
            }

            if ($references[0][0] === 'ignore') {
                $explicitlyIgnored++;

                continue;
            }

            $checked++;

            foreach ($references as [$shortName, $method]) {
                if (in_array($shortName, $ignoreList, true)) {
                    $skipped++;

                    continue;
                }

                $fqcn = $this->resolveFqcn($shortName);

                if ($fqcn && in_array($fqcn, $ignoreList, true)) {
                    $skipped++;

                    continue;
                }

                if (! $fqcn || ! class_exists($fqcn)) {
                    $notExist[] = [$relativePath, $shortName . ($method ? "@{$method}" : ''), 'class not exist'];

                    continue;
                }

                if ($method && ! method_exists($fqcn, $method)) {
                    $notExist[] = [$relativePath, "{$fqcn}@{$method}", 'method not exist'];
                }
            }
        }
        $this->newLine();
        $this->info("Checked {$checked} blade file(s). Skipped {$skipped} (ignored via --ignore). {$explicitlyIgnored} marked 'class ignore'. " . count($noComment) . ' had no class comment.');

        if (! empty($noComment)) {
            $this->newLine();
            $this->warn(count($noComment) . ' blade file(s) with no class comment:');
            foreach ($noComment as $path) {
                $this->line(" - {$path}");
            }
        }

        $headers = ['Blade File', 'Reference', 'Reason'];

        if (empty($notExist)) {
            $summary = 'All referenced classes/methods exist.';
            $this->newLine();
            $this->info($summary);
            $this->writeResultIfRequested($headers, $notExist, $summary);

            return self::SUCCESS;
        }

        $summary = count($notExist) . ' blade file(s) reference a class/method that does not exist.';
        $this->newLine();
        $this->warn(count($notExist) . ' blade file(s) reference a class/method that does not exist:');
        $this->table($headers, $notExist);
        $this->writeResultIfRequested($headers, $notExist, $summary);

        return self::FAILURE;
    }

    /**
     * Matches any of:
     *   <!-- class SertifikatController@index -->
     *   /** class MahasiswaController@index *\/
     *   {{-- class GroupWisudawanService@getBookPdf --}}
     *   {{-- class KaprodiController@dataWisudawan | class DekanController@dataWisudawan --}}
     *
     *   @php /** class KeuanganController@index * @var ... *\/ @endphp
     *   class ignore
     *
     * Returns an array of [shortClassName, method|null] pairs, [['ignore', null]], or [] if nothing found.
     *
     * @return array<int, array{string, string|null}>
     */
    protected function extractClassReferences(string $contents): array
    {
        if (preg_match('/class\s+ignore\b/i', $contents)) {
            return [['ignore', null]];
        }

        $searchIn = $contents;

        if (preg_match('/@php(.*?)@endphp/is', $contents, $phpBlock)) {
            // Only use the @php block if it actually contains a class reference;
            // otherwise fall through and search the whole file (covers the
            // {{-- --}} comment sitting outside/before the @php block, as above).
            if (preg_match('/class\s+[A-Za-z0-9_]+@[A-Za-z0-9_]+/', $phpBlock[1])) {
                $searchIn = $phpBlock[1];
            }
        }

        preg_match_all('/class\s+([A-Za-z0-9_]+)@([A-Za-z0-9_]+)/', $searchIn, $matches, PREG_SET_ORDER);

        if (empty($matches)) {
            return [];
        }

        return array_map(fn($m) => [$m[1], $m[2]], $matches);
    }

    protected function resolveFqcn(string $shortName): ?string
    {
        $controllersPath = app_path('Http/Controllers');

        if (! File::isDirectory($controllersPath)) {
            return null;
        }

        foreach (File::allFiles($controllersPath) as $file) {
            if ($file->getFilenameWithoutExtension() === $shortName) {
                $relative = str_replace(
                    [$controllersPath . DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR, '.php'],
                    ['', '\\', ''],
                    $file->getPathname(),
                );

                return 'App\\Http\\Controllers\\' . $relative;
            }
        }

        return null;
    }

    /**
     * Matches a leading comment like:
     *   {{-- route /pimpinan/dashboard --}}
     * Returns the route URI (without leading slash) or null.
     */
    protected function extractRouteReference(string $contents): ?string
    {
        if (preg_match('#route\s+/?([A-Za-z0-9\-_/{}]+)#', $contents, $matches)) {
            return ltrim($matches[1], '/');
        }

        return null;
    }

    protected function routeUriExists(string $uri): bool
    {
        $uri = trim($uri, '/');
        /** @var RouteCollection $routes */
        $routes = app('router')->getRoutes();

        foreach ($routes->getRoutes() as $route) {
            if (trim($route->uri(), '/') === $uri) {
                return true;
            }
        }

        return false;
    }
}
