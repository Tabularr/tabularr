<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;

/**
 * Reads a variable out of the process environment without assuming the caller spelled it the
 * way the operating system did, and hands the environment to a child in a shape that spawns.
 *
 * A Windows environment variable name is case-insensitive to the operating system, and
 * nothing normalizes it, so the block a process inherits carries whatever spelling put it
 * there. A service inherits its block from the Service Control Manager, which builds it from
 * `HKLM\SYSTEM\...\Session Manager\Environment`, where the value is registered as `Path`,
 * while an interactive shell hands its children `PATH`.
 *
 * `getenv()` does not always cover that. Measured on 2026-08-15 against the bundled
 * FrankenPHP, with the same binary and script and only the spelling in the block differing:
 *
 * | SAPI                  | block says `PATH`                                       | block says `Path`        |
 * |-----------------------|---------------------------------------------------------|--------------------------|
 * | `cli`                 | both spellings resolve                                  | both spellings resolve   |
 * | `frankenphp`, worker  | `getenv('PATH')` resolves, `getenv('Path')` is `false`  | `getenv('PATH')` is `false` |
 *
 * The worker SAPI answers from its own copy of the environment and matches the key exactly,
 * so under a Windows service `getenv('PATH')` returns `false` for a process that has a PATH
 * in its PEB, MKVToolNix and all. Nothing errors:
 * {@see \App\Core\Process\ToolLocator} concluded the search path was empty and the settings
 * page reported all six external tools missing on a box where every one was installed, while
 * the CLI-side task workers found and ran them.
 *
 * The asymmetry is why it survived. A development host passes on both counts, because an
 * interactive shell spells it `PATH` and every CLI entry point is case-insensitive, so the
 * fault appears in the web process of a service install, which is the one shape a developer
 * does not run.
 *
 * Only variables someone else named belong here: `PATH`, `PATHEXT` and
 * `NUMBER_OF_PROCESSORS`. The app's own, such as `TABULARR_DATA_DIR`, `APP_LAUNCH_ID` and the
 * `MERCURE_*` names, are written by this project's installers and supervisors under this
 * project's spelling, so they have no casing to disagree about and keep using plain
 * `getenv()`.
 *
 * The fallback is gated on Windows. On POSIX a name is case-sensitive, `path` and `PATH` are
 * two variables, and answering one with the other would be a defect rather than a repair.
 */
final class ProcessEnvironment
{
    private function __construct() {}

    /**
     * One environment variable, or null when this process has no such variable.
     *
     * It returns null rather than `false`, because every caller treats an absent variable
     * and a present empty one the same way, and `string|false` invites the `== ''`
     * comparison that conflates them.
     */
    public static function get(string $name): ?string
    {
        // The common case and the cheap one: a single lookup rather than materializing the
        // whole block. Only a miss pays for the scan below.
        $exact = getenv($name);
        if (is_string($exact)) {
            return $exact;
        }

        return self::lookup($name, getenv(), self::namesAreCaseInsensitive());
    }

    /**
     * The resolution rule, over a supplied environment.
     *
     * It is separate from {@see get()} because the failing case cannot be arranged inside
     * PHPUnit. The CLI SAPI this suite runs under resolves both spellings, so a test going
     * through the real environment would pass whatever this class did. Here the environment
     * and the platform are arguments, so the rule is pinned directly and the end-to-end
     * proof is left to a real FrankenPHP worker.
     *
     * @param array<array-key, string> $environment A key is an int when the variable's name
     *                                             is made of digits alone.
     * @param bool $namesAreCaseInsensitive Whether the platform treats `Path` and `PATH` as
     *                                      one variable, which is true only on Windows.
     */
    public static function lookup(string $name, array $environment, bool $namesAreCaseInsensitive): ?string
    {
        if (array_key_exists($name, $environment)) {
            return $environment[$name];
        }

        if (!$namesAreCaseInsensitive) {
            return null;
        }

        foreach ($environment as $key => $value) {
            // The key is cast because PHP stores a name made of digits alone as an int
            // array key, and `strcasecmp()` takes strings.
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The number of UTF-16 units PHP on Windows copies a child's environment into.
     *
     * It is the size of the stack buffer in `php_win32_cp_env_any_to_w()`, which every
     * `proc_open()` given an environment array calls. {@see spawnableOn()} has what happens
     * past it.
     */
    public const int WINDOWS_ENVIRONMENT_BUFFER = 32_760;

    /**
     * This process's environment with `$overrides` on top, in the shape `proc_open()` needs.
     *
     * Use it for any child that must inherit the environment and add to it. Passing
     * `getenv()` to `proc_open()` directly breaks when a variable is named with digits alone,
     * which {@see shapeForChild()} explains. It fails rather than returning a block that
     * {@see spawnable()} refuses, so no caller reaches `proc_open()` without the check.
     *
     * @param array<string, string> $overrides Variables to add or replace.
     * @return Result<array<string, string>>
     */
    public static function forChild(array $overrides = []): Result
    {
        return self::spawnable(self::shapeForChild(getenv(), $overrides));
    }

    /**
     * `$environment` back, or a failure when this platform's `proc_open()` cannot pass it.
     *
     * Call it on any environment array built without {@see forChild()}, before `proc_open()`.
     *
     * @param array<string, string> $environment
     * @return Result<array<string, string>>
     */
    public static function spawnable(array $environment): Result
    {
        return self::spawnableOn($environment, self::namesAreCaseInsensitive());
    }

    /**
     * The rule behind {@see spawnable()}, over a supplied platform.
     *
     * It is an invariant with two failure modes, both inside PHP on Windows. PHP copies the
     * block, one `NAME=value` entry at a time, into a buffer of
     * {@see WINDOWS_ENVIRONMENT_BUFFER} units and checks the room left against the entry it
     * just copied rather than the next one. An entry that runs past the end overflows the
     * stack, and the spawning process dies with 0xC0000409 and no output. Once the entry
     * just copied would not fit in the room left, PHP stops, and the child starts without
     * every later variable, `SystemRoot`, `PATH` and `TABULARR_DATA_DIR` included.
     *
     * So the limit is not a per-variable size. It depends on the variables before the large
     * one and on its name. Measured on PHP 8.5.7 NTS x64 on 2026-09-25: a variable added
     * last to a 9,287-byte environment crashed the spawner at a 23,527-byte value, and a
     * 20,000-byte variable early in the block left the child 9 of its 112 variables.
     *
     * An entry is counted in bytes, which is never fewer than the UTF-16 units PHP writes, so
     * a non-ASCII value is refused early rather than late. PHP leaves out a variable whose
     * value is empty, and so does the count. The platform is an argument so a test can pin
     * both answers.
     *
     * @param array<string, string> $environment
     * @param bool $windowsHost Whether `proc_open()` runs on Windows.
     * @return Result<array<string, string>>
     */
    public static function spawnableOn(array $environment, bool $windowsHost): Result
    {
        if (!$windowsHost) {
            return Result::successWithArray($environment);
        }

        $entries = [];
        foreach ($environment as $name => $value) {
            if ($value !== '') {
                $entries[] = ['name' => (string) $name, 'units' => strlen((string) $name) + strlen($value) + 2];
            }
        }

        $used = 0;
        $last = count($entries) - 1;
        foreach ($entries as $index => $entry) {
            if ($used + $entry['units'] > self::WINDOWS_ENVIRONMENT_BUFFER) {
                return self::unspawnable($environment, 'passing it would crash this process');
            }

            $used += $entry['units'];
            if ($index < $last && $used + $entry['units'] >= self::WINDOWS_ENVIRONMENT_BUFFER) {
                return self::unspawnable(
                    $environment,
                    'PHP would leave out the ' . ($last - $index) . ' variables after ' . $entry['name'],
                );
            }
        }

        return Result::successWithArray($environment);
    }

    /**
     * The rule behind {@see forChild()}, over a supplied environment.
     *
     * A variable named with digits alone is left out. PHP stores such a name under an int
     * key, `proc_open()` writes an int-keyed entry as its bare value with no name, and Windows
     * then refuses the whole block, so every spawn fails with "CreateProcess failed: The
     * parameter is incorrect". The known source is the helper variable Symfony Process sets
     * for the `cmd.exe` it starts, which ParaTest's Windows workers carry whenever its random
     * hex prefix comes out all digits. No child of this app reads one.
     *
     * @param array<array-key, string> $environment A key is an int when the name is digits alone.
     * @param array<string, string> $overrides Variables to add or replace.
     * @return array<string, string>
     */
    public static function shapeForChild(array $environment, array $overrides = []): array
    {
        $shaped = [];
        foreach ($environment as $name => $value) {
            if (is_string($name)) {
                $shaped[$name] = $value;
            }
        }

        return array_replace($shaped, $overrides);
    }

    /**
     * The failure {@see spawnableOn()} returns, naming the largest variable and its size.
     *
     * @param array<string, string> $environment
     * @return Result<never>
     */
    private static function unspawnable(array $environment, string $consequence): Result
    {
        $total = 0;
        $largestName = '';
        $largestLength = -1;
        foreach ($environment as $name => $value) {
            $total += strlen((string) $name) + strlen($value) + 2;
            if (strlen($value) > $largestLength) {
                $largestName = (string) $name;
                $largestLength = strlen($value);
            }
        }

        return Result::commandFailure(sprintf(
            'Refusing to start a child process: its environment does not fit the %s-character buffer PHP on Windows copies it into, and %s. '
            . 'The environment is %s bytes, and its largest variable is %s with a %s-byte value.',
            CountFormatter::format(self::WINDOWS_ENVIRONMENT_BUFFER),
            $consequence,
            CountFormatter::format($total),
            LogText::name($largestName),
            CountFormatter::format($largestLength),
        ))->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether this is Windows, where the operating system folds case on variable names. */
    private static function namesAreCaseInsensitive(): bool
    {
        return HostPlatform::current()->isWindows();
    }
}
