<?php

declare(strict_types=1);

namespace Unwahas\Tool\Console\Commands\Concerns;

trait HandlesIgnoreComments
{
    /**
     * Default ignore tag for the current command (e.g. @ignore-FindDto).
     */
    protected function ignoreTag(): string
    {
        return '@ignore-' . class_basename($this);
    }

    /**
     * Build the full list of ignore tags to match.
     *
     * @param  array<int, string>  $extraTags
     * @return array<int, string>
     */
    protected function resolveIgnoreTags(array $extraTags = []): array
    {
        return array_values(array_unique(array_filter([
            $this->ignoreTag(),
            ...$extraTags,
        ])));
    }

    /**
     * Check whether the given 1-based line number or its preceding line contains an ignore tag.
     *
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $extraTags
     */
    protected function isLineIgnored(array $lines, int $lineNumber, array $extraTags = []): bool
    {
        $current = $lines[$lineNumber - 1] ?? '';
        $previous = $lines[$lineNumber - 2] ?? '';
        $context = $previous . "\n" . $current;

        foreach ($this->resolveIgnoreTags($extraTags) as $tag) {
            if ($tag !== '' && str_contains($context, $tag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the line at $offset or its preceding line contains an ignore tag.
     *
     * @param  array<int, string>  $extraTags
     */
    protected function hasIgnoreAtOffset(string $content, int $offset, array $extraTags = []): bool
    {
        $lineStart = strrpos(substr($content, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart;
        $prevLineStart = $lineStart > 0 ? (strrpos(substr($content, 0, $lineStart), "\n") ?: 0) : 0;
        $lineEnd = strpos($content, "\n", $offset);
        $lineEnd = $lineEnd === false ? strlen($content) : $lineEnd;
        $context = substr($content, $prevLineStart, $lineEnd - $prevLineStart);

        foreach ($this->resolveIgnoreTags($extraTags) as $tag) {
            if ($tag !== '' && str_contains($context, $tag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the entire file content contains any of the given ignore tags.
     *
     * @param  array<int, string>  $extraTags
     */
    protected function isFileIgnored(string $content, array $extraTags = []): bool
    {
        foreach ($extraTags as $tag) {
            if ($tag !== '' && str_contains($content, $tag)) {
                return true;
            }
        }

        return false;
    }
}
