<?php

declare(strict_types=1);

namespace App\Config\Cli;

/**
 * Splits a raw `$argv` into option tokens. It is the one grammar every entry script's
 * command line is read with.
 *
 * {@see CliArgsParser} validates and casts these tokens at boot, and
 * {@see \App\Tasks\Cli\CliTaskRunner} picks its own keys out of the same tokens. Two
 * grammars disagreed once: getopt's stops at the first positional token, so the path after
 * `--file` ended the parse and hid every `--option` behind it, and a requested preview ran
 * for real.
 *
 * The rules:
 *
 *  - `--key=value` splits at the first `=`.
 *  - `--key value` takes the next token as the value unless it begins with `-`.
 *  - `--key` followed by another option, or by nothing, is the flag value `true`.
 *  - A token not beginning with `-` is skipped, and parsing continues.
 *  - Surrounding matching quotes are stripped from a value.
 *  - Leading dashes come off the key, so `-h` reads as `h`.
 */
final class ArgvTokenizer
{
    /**
     * @param array<array-key, string> $argv the raw command-line arguments, where argv[0] is
     *        the script name. Reindexed before use.
     * @return list<array{key: string, value: string|true}> in command-line order
     */
    public static function tokenize(array $argv): array
    {
        $argv = array_values($argv);
        $count = count($argv);
        $tokens = [];

        // Skip element 0: argv[0] is the script name, never an option.
        for ($i = 1; $i < $count; $i++) {
            $arg = $argv[$i];

            if (!str_starts_with($arg, '-')) {
                continue;
            }

            if (str_contains($arg, '=')) {
                [$keyPart, $value] = explode('=', $arg, 2);
                $tokens[] = ['key' => ltrim($keyPart, '-'), 'value' => self::unquote($value)];
                continue;
            }

            if ($i + 1 < $count && !str_starts_with($argv[$i + 1], '-')) {
                $tokens[] = ['key' => ltrim($arg, '-'), 'value' => self::unquote($argv[$i + 1])];
                $i++;
                continue;
            }

            $tokens[] = ['key' => ltrim($arg, '-'), 'value' => true];
        }

        return $tokens;
    }

    /** The value without one pair of matching surrounding quotes, when it has them. */
    private static function unquote(string $value): string
    {
        if (strlen($value) >= 2) {
            $quote = $value[0];
            if (($quote === "'" || $quote === '"') && substr($value, -1) === $quote) {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }
}
