<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\AwayShares;
use App\Core\Utils\PathNormalizer;

/**
 * An {@see AwayShares} that names the folders a test gives it. `$asked` lists each call's paths.
 */
final class FixedAwayShares implements AwayShares
{
    /** @var list<list<string>> */
    public array $asked = [];

    /** @param list<string> $points */
    public function __construct(private readonly array $points) {}

    #[\Override]
    public function holding(array $paths): array
    {
        $this->asked[] = $paths;

        return array_values(array_filter($this->points, static function (string $point) use ($paths): bool {
            foreach ($paths as $path) {
                if (PathNormalizer::isAncestorOrEqualOnDisk(PathNormalizer::normalize($point), $path)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
