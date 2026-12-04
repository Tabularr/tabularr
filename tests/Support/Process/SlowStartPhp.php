<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * A PHP CLI prefix whose child starts late, as a PHP start under load does, for a caller that
 * runs `-r <code>`.
 *
 * The prefix runs a wrapper that waits, then runs the code that followed the caller's `-r` with
 * the `$argv` that code would have had. Everything the caller's code prints, such as a ready
 * mark, comes after the wait, so only the start is slow. The wrapper is itself `-r` code, so no
 * file of the test's is open while a child runs.
 */
final class SlowStartPhp
{
    private function __construct() {}

    /** @return non-empty-list<string> */
    public static function prefix(float $delaySeconds): array
    {
        $wrapper = 'usleep(' . (int) ($delaySeconds * 1e6) . ');'
            . ' $at = array_search("-r", $argv, true);'
            . ' $code = $argv[$at + 1];'
            . ' $rest = array_slice($argv, $at + 2);'
            . ' if (($rest[0] ?? null) === "--") { array_shift($rest); }'
            . ' $argv = ["Standard input code", ...$rest];'
            . ' $argc = count($argv);'
            . ' eval($code);';

        return [PHP_BINARY, '-n', '-r', $wrapper, '--'];
    }
}
