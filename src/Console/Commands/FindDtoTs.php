<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use ReflectionClass;
use ReflectionNamedType;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\{LiteralTypeScriptType, TypeScript, TypeScriptType};
use Symfony\Component\Finder\Finder;
use Throwable;
use Unwahas\Tool\Console\Commands\Concerns\{HandlesPreview, ScansGitDiff, WritesCommandResult};

class FindDtoTs extends Command
{
    use HandlesPreview;
    use ScansGitDiff;
    use WritesCommandResult;

    /**
     * @var array<class-string, string>
     */
    private const array SPECIAL_TYPE_MAP = [
        Carbon::class => 'Date',
        UploadedFile::class => 'File',
    ];

    protected $signature = 'find:dto-ts
        {--path=app/Data : Directory to scan for Spatie Data classes}
        {--all : Include DTOs that already have #[TypeScript] and valid Carbon/UploadedFile types}
        {--fix : Automatically add #[TypeScript] and #[TypeScriptType] for Carbon/UploadedFile properties}
        {--diff : Scan only uncommitted files in git}
        {--result : Save output to result file}';

    protected $description = 'Find Spatie Laravel Data DTO classes missing #[TypeScript] or #[TypeScriptType] on Carbon/UploadedFile properties';

    public function handle(): int
    {
        if (! class_exists(Data::class)) {
            $this->error('spatie/laravel-data is required to run find:dto-ts.');

            return self::FAILURE;
        }

        $relativeBase = trim((string) $this->option('path'), '/\\');
        $targetDir = base_path($relativeBase);

        if (! is_dir($targetDir)) {
            $this->error("Directory not found: {$targetDir}");

            return self::FAILURE;
        }

        $showAll = (bool) $this->option('all');
        $preview = $this->isPreview();
        $shouldFix = $preview || (bool) $this->option('fix');
        $diffFiles = $this->option('diff') ? $this->getUncommittedGitFiles() : null;

        if ($this->option('diff') && $diffFiles === null) {
            return self::FAILURE;
        }

        $finder = Finder::create()
            ->files()
            ->in($targetDir)
            ->name('*.php')
            ->sortByName();

        $rows = [];
        $totalDataClasses = 0;
        $okCount = 0;
        $missingCount = 0;
        $fixedCount = 0;

        foreach ($finder as $file) {
            $filePath = $file->getRealPath();
            if ($filePath === false) {
                continue;
            }

            if ($diffFiles !== null && ! isset($diffFiles[$this->normalizeRelativePath($filePath)])) {
                continue;
            }

            $contents = file_get_contents($filePath);
            if ($contents === false) {
                continue;
            }

            $fqcn = $this->extractClassName($contents);
            if ($fqcn === null || ! class_exists($fqcn)) {
                continue;
            }

            try {
                $reflection = new ReflectionClass($fqcn);
            } catch (Throwable) {
                continue;
            }

            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Data::class)) {
                continue;
            }

            $totalDataClasses++;
            $hasTypeScript = ! empty($reflection->getAttributes(TypeScript::class));
            $missingSpecialProps = $this->findMissingSpecialTypeProps($reflection);
            $missingDataCollectionProps = $this->findMissingDataCollectionTypeProps($reflection);

            $issues = [];
            if (! $hasTypeScript) {
                $issues[] = 'MISSING #[TypeScript]';
            }
            if ($missingSpecialProps !== []) {
                $issues[] = 'MISSING #[LiteralTypeScriptType] on: ' . implode(', ', array_keys($missingSpecialProps));
            }
            if ($missingDataCollectionProps !== []) {
                $issues[] = 'MISSING #[TypeScriptType] on DataCollectionOf: ' . implode(', ', array_keys($missingDataCollectionProps));
            }

            if ($issues === []) {
                $okCount++;
                if (! $showAll) {
                    continue;
                }
                $status = 'OK';
            } elseif ($shouldFix && $this->applyFixes($filePath, $contents, ! $hasTypeScript, $missingSpecialProps, $missingDataCollectionProps, $preview)) {
                $fixedCount++;
                $okCount++;
                $status = $preview ? 'WOULD FIX' : 'FIXED';
            } else {
                $missingCount++;
                $status = implode(' | ', $issues);
            }

            $relativeFile = $relativeBase . '/' . str_replace('\\', '/', $file->getRelativePathname());
            $rows[] = [
                $fqcn,
                $relativeFile,
                $status,
            ];
        }

        if ($rows !== []) {
            $this->table(['Class', 'File', 'Status'], $rows);
        }

        $this->newLine();
        $summary = "Scanned {$totalDataClasses} Data DTO(s): {$okCount} OK, {$missingCount} with issues";
        if ($fixedCount > 0) {
            $summary .= $preview ? " ({$fixedCount} would be fixed, preview mode)" : " ({$fixedCount} fixed)";
        }
        $this->info($summary . '.');
        $this->writeResultIfRequested(['Class', 'File', 'Status'], $rows, $summary . '.');

        return $missingCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function extractClassName(string $contents): ?string
    {
        if (! preg_match('/namespace\s+([^;]+);/', $contents, $nsMatch)) {
            return null;
        }

        if (! preg_match('/^\s*(?:final\s+|readonly\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)/m', $contents, $classMatch)) {
            return null;
        }

        return trim($nsMatch[1]) . '\\' . trim($classMatch[1]);
    }

    /**
     * Find Carbon and UploadedFile properties that do not have #[TypeScriptType(...)].
     *
     * @param  ReflectionClass<Data>  $reflection
     * @return array<string, string> Map of property name => expected attribute string
     */
    private function findMissingSpecialTypeProps(ReflectionClass $reflection): array
    {
        $missing = [];

        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            if (! ($type instanceof ReflectionNamedType)) {
                continue;
            }

            $tsType = self::SPECIAL_TYPE_MAP[$type->getName()] ?? null;
            if ($tsType === null) {
                continue;
            }

            if (! empty($property->getAttributes(LiteralTypeScriptType::class))) {
                continue;
            }

            $missing[$property->getName()] = $type->allowsNull()
                ? "#[LiteralTypeScriptType('{$tsType} | null')]"
                : "#[LiteralTypeScriptType('{$tsType}')]";
        }

        return $missing;
    }

    /**
     * Find properties with #[DataCollectionOf(Foo::class)] missing #[TypeScriptType('Foo[]')].
     *
     * @param  ReflectionClass<Data>  $reflection
     * @return array<string, string> Map of property name => expected attribute string
     */
    private function findMissingDataCollectionTypeProps(ReflectionClass $reflection): array
    {
        $missing = [];

        foreach ($reflection->getProperties() as $property) {
            $dataCollectionAttrs = $property->getAttributes(DataCollectionOf::class);
            if ($dataCollectionAttrs === []) {
                continue;
            }

            if (! empty($property->getAttributes(TypeScriptType::class)) || ! empty($property->getAttributes(LiteralTypeScriptType::class))) {
                continue;
            }

            $args = $dataCollectionAttrs[0]->getArguments();
            $targetClass = $args[0] ?? $args['class'] ?? null;
            if (! is_string($targetClass) || $targetClass === '') {
                continue;
            }

            $shortClass = class_basename($targetClass);
            $allowsNull = $property->getType()?->allowsNull() ?? false;

            $missing[$property->getName()] = $allowsNull
                ? "#[TypeScriptType('{$shortClass}[] | null')]"
                : "#[TypeScriptType('{$shortClass}[]')]";
        }

        return $missing;
    }

    /**
     * @param  array<string, string>  $missingSpecialProps
     * @param  array<string, string>  $missingDataCollectionProps
     */
    private function applyFixes(
        string $filePath,
        string $contents,
        bool $addTypeScriptAttr,
        array $missingSpecialProps,
        array $missingDataCollectionProps,
        bool $preview = false,
    ): bool {
        $updated = $contents;

        if ($addTypeScriptAttr) {
            $updated = $this->ensureImport($updated, TypeScript::class);

            if (! preg_match('/^([ \t]*)(?:final\s+|readonly\s+)*class\s+[A-Za-z_][A-Za-z0-9_]*/m', $updated, $classMatch, PREG_OFFSET_CAPTURE)) {
                return false;
            }

            $indent = $classMatch[1][0];
            $classPos = $classMatch[0][1];
            $updated = substr($updated, 0, $classPos) . "{$indent}#[TypeScript]" . PHP_EOL . substr($updated, $classPos);
        }

        if ($missingSpecialProps !== []) {
            $updated = $this->ensureImport($updated, LiteralTypeScriptType::class);

            foreach ($missingSpecialProps as $propName => $attribute) {
                $existingTypeScriptTypePattern = '/^[ \t]*#\[TypeScriptType\((?:\'|"|)(?:Date|File)[^\]]*\]\r?\n(?=([ \t]*)(?:public|protected|private)\s+(?:readonly\s+)?\??(?:\\\\?[A-Za-z0-9_]+\\\\)*(?:Carbon|UploadedFile)\s+\$' . preg_quote($propName, '/') . '\b)/m';
                $updated = preg_replace($existingTypeScriptTypePattern, '', $updated) ?? $updated;

                $pattern = '/^([ \t]*)(?:public|protected|private)\s+(?:readonly\s+)?\??(?:\\\\?[A-Za-z0-9_]+\\\\)*(?:Carbon|UploadedFile)\s+\$' . preg_quote($propName, '/') . '\b/m';
                $updated = preg_replace_callback(
                    $pattern,
                    static fn(array $match): string => "{$match[1]}{$attribute}" . PHP_EOL . $match[0],
                    $updated,
                    1,
                ) ?? $updated;
            }
        }

        if ($missingDataCollectionProps !== []) {
            $updated = $this->ensureImport($updated, TypeScriptType::class);

            foreach ($missingDataCollectionProps as $propName => $attribute) {
                $pattern = '/^([ \t]*)(#\[[^\]]*\bDataCollectionOf\b[^\]]*\][^\r\n]*\r?\n(?:[ \t]*#\[[^\]]*\][^\r\n]*\r?\n)*[ \t]*(?:public|protected|private)\s+[^\r\n;=,]*\$' . preg_quote($propName, '/') . '\b)/m';
                $updated = preg_replace_callback(
                    $pattern,
                    static fn(array $match): string => "{$match[1]}{$attribute}" . PHP_EOL . $match[1] . $match[2],
                    $updated,
                    1,
                ) ?? $updated;
            }
        }

        if ($preview) {
            if ($updated !== $contents) {
                $this->previewLocation(
                    $filePath,
                    $this->firstChangedLine($contents, $updated),
                    'would add TypeScript attributes',
                );

                return true;
            }

            return false;
        }

        return file_put_contents($filePath, $updated) !== false;
    }

    private function ensureImport(string $contents, string $fqcn): string
    {
        $shortName = class_basename($fqcn);
        if (str_contains($contents, $fqcn) || preg_match('/^use\s+[^;]*\b' . preg_quote($shortName, '/') . '\b/m', $contents)) {
            return $contents;
        }

        $importLine = "use {$fqcn};";

        if (preg_match_all('/^use\s+[^;]+;\r?\n/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            $lastMatch = end($matches[0]);
            $insertPos = $lastMatch[1] + strlen($lastMatch[0]);

            return substr($contents, 0, $insertPos) . $importLine . PHP_EOL . substr($contents, $insertPos);
        }

        if (preg_match('/^namespace\s+[^;]+;\r?\n/m', $contents, $nsMatch, PREG_OFFSET_CAPTURE)) {
            $insertPos = $nsMatch[0][1] + strlen($nsMatch[0][0]);

            return substr($contents, 0, $insertPos) . PHP_EOL . $importLine . PHP_EOL . substr($contents, $insertPos);
        }

        return $contents;
    }
}
