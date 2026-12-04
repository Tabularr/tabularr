<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

/**
 * Applies a JSON Merge Patch, RFC 7396, to a decoded JSON object.
 *
 * A member of the patch replaces the target's member, a `null` removes it, and an object
 * merges into an object member recursively. A list replaces the member whole. A v1 `PATCH`
 * reads its body through {@see JsonBody} and {@see BodyFields}, and uses this for a member
 * that is itself an object, such as a task preset's `options`.
 */
final class MergePatch
{
    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public static function apply(array $target, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($target[$key]);
                continue;
            }
            if (!is_array($value) || !self::isObject($value)) {
                $target[$key] = $value;
                continue;
            }
            $current = $target[$key] ?? null;
            $base = is_array($current) && self::isObject($current) ? self::stringKeyed($current) : [];
            $target[$key] = self::apply($base, self::stringKeyed($value));
        }

        return $target;
    }

    /** @param array<mixed> $value */
    private static function isObject(array $value): bool
    {
        return $value === [] || !array_is_list($value);
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value): array
    {
        $keyed = [];
        foreach ($value as $key => $item) {
            $keyed[(string) $key] = $item;
        }

        return $keyed;
    }
}
