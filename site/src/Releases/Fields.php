<?php

declare(strict_types=1);

namespace Site\Releases;

/**
 * Checks one mapping of `releases.yaml` against the kinds of its keys.
 */
final class Fields
{
    /** Text that must not be blank. */
    public const string TEXT = 'text';

    /** Text that may be blank. */
    public const string BLANK = 'blank';

    /** Text that may be blank or left out. */
    public const string OPTIONAL = 'optional';

    /** A list, which its owner checks. */
    public const string LIST = 'list';

    /**
     * The problems with a mapping: an unknown key, a missing key, or a value of the wrong kind.
     *
     * @param array<string, self::*> $keys Each key with its kind.
     * @return list<string>
     */
    public static function check(mixed $data, array $keys, string $where): array
    {
        if (!is_array($data) || array_is_list($data)) {
            return [$where . ' is not a mapping of keys'];
        }

        $problems = [];
        foreach (array_keys($data) as $key) {
            if (!isset($keys[$key])) {
                $problems[] = sprintf('%s has the unknown key "%s"', $where, $key);
            }
        }

        foreach ($keys as $key => $kind) {
            $value = $data[$key] ?? null;
            if (!array_key_exists($key, $data)) {
                if ($kind !== self::OPTIONAL) {
                    $problems[] = sprintf('%s is missing the key "%s"', $where, $key);
                }
            } elseif ($kind === self::LIST) {
                if (!is_array($value) || !array_is_list($value)) {
                    $problems[] = sprintf('%s has a "%s" that is not a list', $where, $key);
                }
            } elseif (!is_string($value) && !is_int($value)) {
                $problems[] = sprintf('%s has a "%s" that is not text', $where, $key);
            } elseif ($kind === self::TEXT && trim((string) $value) === '') {
                $problems[] = sprintf('%s has a blank "%s"', $where, $key);
            }
        }

        return $problems;
    }

    /**
     * The trimmed text of a key `check()` passed, or blank when it is left out.
     *
     * @param array<mixed> $data
     */
    public static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
