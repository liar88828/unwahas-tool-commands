<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands\Concerns;

use Symfony\Component\Console\Input\InputOption;

trait HandlesPreview
{
    protected function specifyParameters(): void
    {
        parent::specifyParameters();

        if (! $this->getDefinition()->hasOption('preview')) {
            $this->addOption(
                'preview',
                null,
                InputOption::VALUE_NONE,
                'Preview changes without modifying files',
            );
        }
    }

    protected function isPreview(): bool
    {
        return $this->hasOption('preview') && (bool) $this->option('preview');
    }

    protected function previewLocation(string $path, ?int $line = null, ?string $detail = null): void
    {
        $relative = str_replace('\\', '/', ltrim(str_replace(base_path(), '', $path), '\\/'));
        $location = $line !== null ? "{$relative}:{$line}" : $relative;
        $suffix = $detail !== null && $detail !== '' ? " — {$detail}" : '';

        $this->line("  <fg=cyan>PREVIEW</> {$location}{$suffix}");
    }

    protected function firstChangedLine(string $original, string $updated): int
    {
        $oldLines = preg_split('/\R/', $original) ?: [];
        $newLines = preg_split('/\R/', $updated) ?: [];
        $max = max(count($oldLines), count($newLines));

        for ($i = 0; $i < $max; $i++) {
            if (($oldLines[$i] ?? null) !== ($newLines[$i] ?? null)) {
                return $i + 1;
            }
        }

        return 1;
    }
}
