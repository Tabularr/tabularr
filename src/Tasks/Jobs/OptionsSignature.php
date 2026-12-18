<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\Json;

/**
 * The canonical signature of a per-run options map or a plan, which two launches share when they
 * were configured the same way. Key order is an artifact of how the map was built, so it is sorted
 * away before comparison, and a nested map is sorted too, because a task option may be an object.
 */
final class OptionsSignature
{
    /** @param array<array-key, mixed> $options */
    public static function of(array $options): string
    {
        $canonical = self::canonicalize($options);

        return Json::encodeValue($canonical) ?? serialize($canonical);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[$key] = self::canonicalize($item);
        }
        if (!array_is_list($canonical)) {
            ksort($canonical);
        }

        return $canonical;
    }
}
