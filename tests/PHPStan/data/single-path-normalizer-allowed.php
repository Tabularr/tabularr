<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Stands in for App\Core\Utils\PathNormalizer. The one class allowed to declare
 * `normalize(string $path)`. Allowlisted in the rule's test, so not flagged.
 */
final class AllowedPathNormalizer
{
    public static function normalize(string $path): string
    {
        return \rtrim(\str_replace('\\', '/', \trim($path)), '/');
    }
}

/**
 * Neither of these is `normalize(string $path)`, so neither is flagged even though
 * this class is NOT allowlisted. The rule matches on the specific signature only.
 */
final class UnrelatedNormalizeMethods
{
    // Different parameter name → not a path normalizer.
    public function normalize(string $value): string
    {
        return \strtolower($value);
    }

    // Different parameter type → not a path normalizer.
    public function normalizeId(int $path): int
    {
        return \abs($path);
    }
}
