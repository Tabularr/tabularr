<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * A class that re-implements path normalization. Exactly what the rule forbids.
 */
final class DuplicatePathNormalizer
{
    public function normalize(string $path): string
    {
        return \rtrim(\str_replace('\\', '/', $path), '/');
    }
}

final class AliasedPathNormalizer
{
    public function normalizePath(string $value): string
    {
        return \rtrim(\str_replace('\\', '/', \trim($value)), '/');
    }
}

final class InlinePathNormalizer
{
    /**
     * @param list<string> $paths
     * @return list<string>
     */
    public function normalizeAll(array $paths): array
    {
        return \array_map(
            static fn(string $value): string => \rtrim(\str_replace('\\', '/', \trim($value)), '/'),
            $paths,
        );
    }
}

final class TrimlessPathNormalizer
{
    /** Dropping the whitespace trim() does not make the copy a different operation. */
    public function comparablePath(string $value): string
    {
        return \rtrim(\str_replace('\\', '/', $value), '/');
    }
}

/** Canonical normalization in a plain function. No class scope to inspect. */
function normalize_outside_a_class(string $value): string
{
    return \rtrim(\str_replace('\\', '/', \trim($value)), '/');
}
