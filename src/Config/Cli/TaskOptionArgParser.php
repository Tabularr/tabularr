<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NulByteSweep;

/**
 * Parses the repeatable `--option key=value` flag into a task-options map.
 *
 * It is one generic flag rather than a named CLI flag per knob. Task-specific options are
 * open-ended, because every task has its own, and the alternative is a shared namespace of
 * global flags such as `--diff`, `--ignore`, `--auto-trim` and `--remux` that one or two
 * tasks read, alongside a `--modified` nothing reads at all. See
 * docs/TASK_ENGINE.md "Task options".
 *
 * The task's declared type for the key picks the {@see OptionValueShape}, so a value is read
 * as a list only for an option declared as one. A key with no declared shape reads as a scalar.
 *
 * `--option force_remux=true` gives the bool true, a scalar.
 * `--option bitrate_threshold_kbps=5000` gives the int 5000, a scalar.
 * `--option languages='["en","eng"]'` gives the list ['en','eng'] for a list option.
 * `--option languages=en,eng` gives the same list, through the comma shorthand.
 * `--option upgrades_json='[{"type":"radarr"}]'` gives that text unchanged for a text option.
 *
 * The comma shorthand means a literal comma inside one list item needs JSON, as
 * `--option exclude_filenames='["a,b"]'`.
 */
final class TaskOptionArgParser
{
    /**
     * @param mixed $raw the `--option` values: a list from the CLI runner, a single string
     *                   for one value, and null for none. Anything that is not a string
     *                   is skipped.
     * @param array<string, OptionValueShape> $shapes The shape each declared key takes.
     * @return array<string, mixed>
     */
    public function parse(mixed $raw, array $shapes = []): array
    {
        if ($raw === null || $raw === false) {
            return [];
        }

        $entries = is_array($raw) ? $raw : [$raw];

        $options = [];
        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                continue;
            }

            // Split at the first '=' alone, because a value may legitimately contain one,
            // such as a regex or a JSON object.
            $position = strpos($entry, '=');
            if ($position === false) {
                continue;
            }

            $key = trim(substr($entry, 0, $position));
            $value = trim(substr($entry, $position + 1));
            if ($key === '' || !self::nulByteSweep($key, $value)->isClean()) {
                continue;
            }

            $options[$key] = self::parseValue($value, $shapes[$key] ?? OptionValueShape::Scalar);
        }

        return $options;
    }

    /**
     * The refusal of each `--option` whose value holds a NUL byte once it is read as JSON, which
     * writes the byte as `\u0000`, at Warning and naming the option, for the caller to log.
     * {@see parse()} leaves such an option out whole, whatever its shape, because a text option
     * can hold JSON that the task reads later, and the run goes on with the other options.
     *
     * @return list<Result<string>>
     */
    public function nulByteRefusals(mixed $raw): array
    {
        $refusals = [];
        foreach ((is_array($raw) ? $raw : [$raw]) as $entry) {
            $position = is_string($entry) ? strpos($entry, '=') : false;
            if (!is_string($entry) || $position === false) {
                continue;
            }
            $sweep = self::nulByteSweep(trim(substr($entry, 0, $position)), trim(substr($entry, $position + 1)));
            array_push($refusals, ...$sweep->refusals);
        }

        return $refusals;
    }

    /** The value read as JSON when it is JSON, else as text, swept for a NUL byte. */
    private static function nulByteSweep(string $key, string $value): NulByteSweep
    {
        $decoded = Json::decodeValue($value, $jsonError);

        return NulByteSweep::of($jsonError === null ? $decoded : $value, 'The value of --option ' . $key);
    }

    /** Keys that could not be understood, for a caller that wants to complain loudly. */
    /**
     * @param mixed $raw
     * @return list<string>
     */
    public function malformed(mixed $raw): array
    {
        if ($raw === null || $raw === false) {
            return [];
        }

        $bad = [];
        foreach ((is_array($raw) ? $raw : [$raw]) as $entry) {
            if (!is_string($entry) || !str_contains($entry, '=') || trim(substr($entry, 0, (int) strpos($entry, '='))) === '') {
                $bad[] = is_string($entry) ? $entry : gettype($entry);
            }
        }

        return $bad;
    }

    private static function parseValue(string $value, OptionValueShape $shape): mixed
    {
        if ($value === '' || $shape === OptionValueShape::Text) {
            return $value;
        }

        $decoded = Json::decodeValue($value, $jsonError);
        if ($shape === OptionValueShape::List) {
            if ($jsonError === null && is_array($decoded)) {
                return $decoded;
            }

            return array_values(array_filter(
                array_map('trim', explode(',', $value)),
                static fn(string $part): bool => $part !== '',
            ));
        }

        return $jsonError === null && !is_array($decoded) ? $decoded : $value;
    }
}
