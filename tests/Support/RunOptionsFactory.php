<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Cli\RunOptions;

/**
 * A real {@see RunOptions} carrying the master options a test wants, instead of a mock.
 *
 * Most tests that touch a run flag care that the run is a dry run, or that formatting is off,
 * rather than how the value got there. Building the real object gets that with no stubbing, and
 * gets it through the same {@see RunOptions::setScriptDefaults()} path a live run uses, so a key
 * this codebase does not know fails the test instead of being answered by a mock.
 *
 * Use a mock only where the test is about how many times a flag is read, or needs a value to
 * change between reads.
 */
final class RunOptionsFactory
{
    /**
     * @param array<string, mixed> $options Keyed by {@see \App\Config\Cli\OptionSpecRegistry}
     *                                      overrideKey ('dry_run', 'delay_seconds', 'include_extensions', …),
     *                                      as a run's own options are.
     */
    public static function with(array $options = []): RunOptions
    {
        self::refuseUnknown(array_keys($options), 'overrideKey');
        $runOptions = new RunOptions([]);
        if ($options !== []) {
            $runOptions->setScriptDefaults($options);
        }

        return $runOptions;
    }

    /**
     * A RunOptions whose values came from an explicit command line, keyed by cliKey, as in
     * 'dry-run' or 'remove-temp-tracks'. That is the half of the chain {@see with()} cannot reach,
     * because a CLI flag outranks every per-run default.
     *
     * @param array<string, mixed> $cliArguments
     */
    public static function fromCli(array $cliArguments): RunOptions
    {
        self::refuseUnknown(array_keys($cliArguments), 'cliKey');

        return new RunOptions($cliArguments);
    }

    /**
     * Throws for a key no option has, which {@see RunOptions} would ignore, so a renamed option
     * cannot leave a test setting nothing.
     *
     * @param list<array-key> $keys
     * @param 'overrideKey'|'cliKey' $field
     */
    private static function refuseUnknown(array $keys, string $field): void
    {
        $known = [];
        foreach ((new \App\Config\Cli\OptionSpecRegistry())->all() as $spec) {
            $known[(string) $spec->{$field}] = true;
        }
        foreach ($keys as $key) {
            if (!isset($known[(string) $key])) {
                \PHPUnit\Framework\Assert::fail('No run option has the ' . $field . ' "' . $key . '".');
            }
        }
    }
}
