<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\Model\MountMap;
use App\Core\Utils\Cast;

/**
 * Parses a raw `$argv` array into the associative option array that
 * {@see \App\Config\Config} consumes.
 *
 * It is the command-line front end. It is stateless and reads every option definition from
 * {@see OptionSpecRegistry}, so the set of accepted flags, their value types and the
 * `--help` text all come from one table.
 *
 * The parser deliberately prints and exits on `--help`, on an unknown option and on an
 * invalid value, which is normal CLI behavior. What must not exit is a constructor.
 */
final class CliArgsParser
{
    /** @var array<string, OptionSpec> Indexed by cliKey for O(1) lookup. */
    private readonly array $byCliKey;

    /**
     * @param MountMap|null $mountMap the Windows-mount topology used to rewrite a
     *     drive-lettered CLI path to its Linux mount before the scanners consume it. Null,
     *     which is what a test passes, means paths are taken as given with no mapping. In
     *     production {@see \App\Kernel\Bootstrap} passes the resolved map.
     */
    public function __construct(
        private readonly OptionSpecRegistry $registry,
        private readonly ?MountMap $mountMap = null,
    ) {
        $byCliKey = [];
        foreach ($this->registry->all() as $spec) {
            $byCliKey[$spec->cliKey] = $spec;
        }
        $this->byCliKey = $byCliKey;
    }

    /**
     * Parse command-line arguments into a configuration array keyed by cliKey.
     *
     * @param string[] $argv the raw command-line arguments, where argv[0] is the script name
     * @param string $scriptName the script name, without .php, used in the help and error
     *        messages
     * @return array<string, mixed> the parsed configuration
     */
    public function parse(array $argv, string $scriptName): array
    {
        if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
            $this->showHelp($scriptName);
        }

        $args = [];
        foreach (ArgvTokenizer::tokenize($argv) as ['key' => $key, 'value' => $value]) {
            // Help is already handled above.
            if ($key === 'help' || $key === 'h') {
                continue;
            }

            // Validate.
            $spec = $this->byCliKey[$key] ?? null;
            if ($spec === null) {
                fprintf(
                    STDERR,
                    "Unknown option: --%s\nRun '%s --help' for usage.\n",
                    $key,
                    $scriptName . '.php',
                );
                exit(1);
            }

            // Store value.
            if ($spec->isRepeatable()) {
                if (!isset($args[$key]) || !is_array($args[$key])) {
                    $args[$key] = [];
                }

                // It splits only a string value, never a boolean flag, and only when the
                // value contains a newline.
                if (is_string($value) && $value !== '' && (str_contains($value, "\n") || str_contains($value, "\r"))) {
                    // Normalize the line endings, then split.
                    $normalized = str_replace(["\r\n", "\r"], "\n", $value);
                    $lines = explode("\n", $normalized);

                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue; // skip empty lines & comments
                        }
                        $args[$key][] = $this->normalizeValue($spec, $line);
                    }
                } else {
                    // A single value.
                    $args[$key][] = $this->normalizeValue($spec, $value);
                }
            } else {
                if (isset($args[$key])) {
                    fprintf(STDERR, "Option --%s cannot be repeated.\n", $key);
                    exit(1);
                }
                $args[$key] = $this->normalizeValue($spec, $value);
            }
        }

        return $args;
    }

    /**
     * Cast and sanitize a single value according to its option spec.
     */
    private function normalizeValue(OptionSpec $spec, mixed $value): mixed
    {
        if ($value === true || $value === null) {
            return $value;
        }

        if ($spec->isPath()) {
            $rawPath = Cast::toString($value);
            $converted = $this->mountMap !== null ? $this->mountMap->mapClientToServer($rawPath) : $rawPath;
            $sanitized = $this->sanitizePath($converted);
            if ($sanitized === false) {
                $this->invalidOption($spec->cliKey, 'invalid path');
            }
            // Without /u, which would drop a whole path that is not UTF-8.
            return preg_replace('/[\x00-\x1F\x7F]/', '', Cast::toString($sanitized));
        }

        if ($spec->type === OptionSpec::TYPE_REPEATABLE || $spec->type === OptionSpec::TYPE_STRING) {
            // This removes control characters alone, with no HTML escaping and no entity
            // conversion.
            return preg_replace('/[\x00-\x1F\x7F]/', '', Cast::toString($value));
        }

        if ($spec->type === OptionSpec::TYPE_INT) {
            if (!is_numeric($value) || (int) $value < 0) {
                $this->invalidOption($spec->cliKey, 'must be non-negative integer');
            }
            return Cast::toInt($value);
        }

        // Interpret the value as a boolean.
        $lower = strtolower(Cast::toString($value));
        if (in_array($lower, ['true', 'yes', '1', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['false', 'no', '0', 'off'], true)) {
            return false;
        }
        $this->invalidOption($spec->cliKey, 'expects true/false/yes/no/1/0 or no value (flag)');
    }

    private function invalidOption(string $option, string $msg): never
    {
        fprintf(STDERR, "Invalid value for --%s: %s\n", $option, $msg);
        exit(1);
    }

    /**
     * A path option with any null byte removed, or false for an empty one or one holding a
     * character a shell would act on that names nothing on disk.
     *
     * Only such a path is asked of the disk. A question about a path on a silent hard mount
     * waits in the kernel, so asking every path held `run.php --dir` there with no limit.
     */
    private function sanitizePath(string $path): string|false
    {
        if ($path === '') {
            return false;
        }

        if (preg_match('/[;`<>]/', $path) && !file_exists($path) && !is_dir($path)) {
            echo 'Invalid characters in path. Aborting...';
            return false;
        }

        return str_replace("\0", '', $path);
    }

    private function showHelp(string $scriptName): never
    {
        $script = $scriptName . '.php';

        echo "Usage: $script [options]\n\n";
        echo "To start $script on this copy of Tabularr:\n";
        foreach (ScriptCommand::current($scriptName) as $line) {
            echo "  $line\n";
        }
        echo "\nOptions:\n";

        $helpLines = [];
        foreach ($this->registry->all() as $spec) {
            if ($spec->helpText === '') {
                continue; // hidden / parse-only options
            }
            $helpLines[] = ['--' . $spec->cliKey . ' ' . $spec->helpArg, $spec->helpText];
        }
        $helpLines[] = ['--help, -h', 'Show this help message'];

        $maxLen = max(array_map(static fn(array $row): int => strlen($row[0]), $helpLines));

        foreach ($helpLines as [$flag, $desc]) {
            printf("  %-{$maxLen}s   %s\n", $flag, $desc);
        }

        echo "\nExample for --filters:\n";
        echo "  --filters 'mediainfo:Video[1].Format=HEVC'\n";
        echo "  --filters 'mediainfo:AudioCount>1'\n";
        echo "\n";

        exit(0);
    }
}
