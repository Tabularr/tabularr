<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\ProcessEnvironment;

/**
 * The command that starts a PHP child process of a test, under the PHP the test itself runs on,
 * or under the PHP of the Linux package when the gate names it.
 *
 * What PHP does after a fatal error differs between versions: PHP 8.6, which the Linux package
 * runs, frees a function's objects before the shutdown functions run, while 8.5, which this
 * computer and the gate run, keeps them. A test of what a process does after a fatal error
 * therefore starts its child through here and carries `#[Group('package-php')]`, and the gate runs
 * that group a second time with {@see VARIABLE} naming the package's runtime, as
 * docs/MERGE_GATES.md "Package PHP tests" says. The runtime is FrankenPHP, so the child runs as
 * `frankenphp php-cli`, and on Windows it runs inside the WSL distribution {@see WSL_VARIABLE}
 * names, with every path in its arguments and its variables written as WSL reads it.
 */
final class ChildPhp
{
    /** The package's runtime binary, which a run of the group under the package's PHP names. */
    public const string VARIABLE = 'TABULARR_TEST_CHILD_PHP';

    /** The WSL distribution that runs that binary on Windows. */
    public const string WSL_VARIABLE = 'TABULARR_TEST_CHILD_PHP_WSL';

    /** The group of the tests whose children run under the package's PHP too. */
    public const string GROUP = 'package-php';

    /** Whether this run's children run under the package's PHP. */
    public static function isThePackages(): bool
    {
        return (string) getenv(self::VARIABLE) !== '';
    }

    /**
     * The argv that runs `$script` with `$arguments`, each `-d` setting of `$settings` given to PHP,
     * and the environment it runs with, which is this process's own with `$environment` added, or
     * null for this process's own unchanged.
     *
     * @param array<string, string> $settings PHP settings, such as ['memory_limit' => '32M']
     * @param list<string> $arguments
     * @param array<string, string> $environment variables to add, whose paths reach a WSL child as WSL reads them
     * @return array{list<string>|string, array<string, string>|null}
     */
    public static function command(string $script, array $arguments = [], array $settings = [], array $environment = []): array
    {
        $runtime = (string) getenv(self::VARIABLE);
        $options = [];
        foreach ($settings as $name => $value) {
            $options[] = '-d';
            $options[] = $name . '=' . $value;
        }
        if ($runtime === '') {
            return [[PHP_BINARY, ...$options, $script, ...$arguments], $environment === [] ? null : self::withOwn($environment)];
        }
        $distribution = (string) getenv(self::WSL_VARIABLE);
        if (PHP_OS_FAMILY !== 'Windows' || $distribution === '') {
            return [[$runtime, 'php-cli', ...$options, $script, ...$arguments], $environment === [] ? null : self::withOwn($environment)];
        }
        $paths = array_map(self::inWsl(...), [$script, ...$arguments]);
        // WSL hands a Windows variable to the distribution only when WSLENV names it, and `/p`
        // writes a path as the distribution reads it.
        $shared = array_map(static fn(string $name, string $value): string => $name . (self::isWindowsPath($value) ? '/p' : ''), array_keys($environment), $environment);
        $own = (string) getenv('WSLENV');

        // A command line rather than an argv, because PHP starts an argv on Windows in a way that
        // leaves wsl.exe reading its first option as the program to run.
        return [
            CommandLine::fromPrefix(['wsl.exe', '-d', $distribution, '--exec', self::inWsl($runtime), 'php-cli'])->withAll([...$options, ...$paths])->render(),
            self::withOwn($environment + ($shared === [] ? [] : ['WSLENV' => implode(':', [...($own === '' ? [] : [$own]), ...$shared])])),
        ];
    }

    /** A Windows path as WSL mounts it, such as `/mnt/s/Temp/x` for `S:\Temp\x`, and anything else as it is. */
    public static function inWsl(string $value): string
    {
        if (!self::isWindowsPath($value)) {
            return $value;
        }

        return '/mnt/' . strtolower($value[0]) . str_replace('\\', '/', substr($value, 2));
    }

    private static function isWindowsPath(string $value): bool
    {
        return preg_match('#^[A-Za-z]:[\\\\/]#', $value) === 1;
    }

    /**
     * This process's environment with `$environment` added, shaped as {@see ProcessEnvironment::forChild()}
     * shapes every child's, so a name that Windows refuses in a block never reaches it.
     *
     * @param array<string, string> $environment
     * @return array<string, string>
     */
    private static function withOwn(array $environment): array
    {
        $shaped = ProcessEnvironment::forChild($environment);
        if ($shaped->isFailure()) {
            throw new \RuntimeException($shaped->getMessage());
        }

        return $shaped->getValue();
    }
}
