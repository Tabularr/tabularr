<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Platform\HostPlatform;

/**
 * How to invoke a PHP CLI script from inside this app, whatever is hosting it.
 *
 * Every background process this app runs is a `bin/*.php` script launched as a child.
 * `PHP_BINARY` is the obvious way to name the interpreter and it is wrong under FrankenPHP,
 * where it holds the hosting binary `frankenphp`, whose argument parser belongs to Caddy. On
 * Windows on 2026-08-07 a launched task worker died at once with
 * `Error: unknown command "26011" for "frankenphp"` and the job sat at `starting`. The
 * launcher had spawned a process, so it reported success, and the failure lived in the
 * child's bootstrap log.
 *
 * An emptiness check cannot answer a question about identity. FrankenPHP on Linux leaves
 * `PHP_BINARY` empty, so a fallback to a bare `php` fires there and works only because a
 * system CLI exists. It never fires on Windows, where `PHP_BINARY` is a non-empty path to
 * `frankenphp.exe`. The empty case is the other half of the same defect: the Debian package
 * ships no PHP, by `deploy/debian/control`, so on the Debian VM on 2026-08-17
 * `runtime/worker-bootstrap.log` held `sh: 1: php: not found` with the job at `starting`.
 * When `PHP_BINARY` is empty the kernel is asked instead, through `/proc/self/exe`, and the
 * answer goes through the same classifier. macOS has no `/proc`, and `frankenphp run` leaves
 * `PHP_BINARY` empty there too, so `lsof` names the process's executable instead.
 *
 * The classifier has three answers:
 *
 *  - a real PHP CLI is used directly, for the same interpreter and the same build;
 *  - `frankenphp` becomes `frankenphp php-cli <script>`, its own subcommand, verified to
 *    report `PHP_SAPI === 'cli'`, which gives the child the server's build, extension set
 *    and php.ini;
 *  - an empty or unrecognized host falls back to a bare `php` off `PATH`, rather than
 *    guessing a subcommand an unknown host may not have.
 *
 * On Windows a real CLI sitting in the host binary's own directory is used instead of
 * `php-cli`. `frankenphp php-cli` is CLI mode with no Caddyfile and no listener, and the
 * binary is a Go program with Caddy embedded that initializes the Go runtime whatever it was
 * asked to do. Measured on 2026-08-22 with an idle `sleep()` script and no app bootstrap:
 *
 * | host                                       | working set or RSS | private |
 * |--------------------------------------------|--------------------|---------|
 * | `frankenphp php-cli`, Windows bundle        | 43 MB              | 68 MB   |
 * | `php.exe` beside it in the same runtime dir | 14.5 MB            | 9.8 MB  |
 * | `frankenphp php-cli`, the Linux .deb build  | 88 to 90 MB RSS    | 28 MB   |
 * | distro `php` CLI                            | 18 MB RSS          | 14 MB   |
 *
 * About 58 MB of private memory per process buys a tick loop nothing, and every resident
 * background process pays it for as long as the app runs. `php-cli` is the better answer
 * against a separately installed PHP of unknown version, and not against the CLI from the
 * same bundle: on the Windows runtime, `php.exe` and `frankenphp.exe php-cli` both report
 * PHP 8.5.9 ZTS, load the same `php8ts.dll` and the same `ext/`, and read the same rendered
 * PHPRC ini.
 *
 * The rule is Windows-only as a safety property. It rests on the host binary's directory
 * being a private bundle directory, which the installer guarantees on Windows at
 * `<install>\runtime\frankenphp\`. On POSIX a `frankenphp` may live in a shared bindir such
 * as `/usr/local/bin`, where a neighboring `php` is an unrelated installation of an
 * unrelated version, and running this app's code and its SQLite database under a mismatched
 * interpreter is the class of defect this class prevents. POSIX therefore keeps `php-cli`,
 * and the Linux packages ship no PHP to find.
 */
final class PhpCliCommand
{
    /**
     * The basenames, with the extension stripped and lower-cased, that are already a PHP CLI.
     *
     * `PHP_CLI_PATTERN` also accepts a version-suffixed CLI such as `php8`, `php8.2` or
     * `php83`, which is how Debian and Ubuntu name the binary when a specific version is
     * installed, as `/usr/bin/php8.2`. Without it a host running under such a binary is
     * swapped for whatever bare `php` resolves to on `PATH`, which is a different version or
     * nothing. The match is anchored so the non-CLI SAPI binaries `php-fpm`, `php-cgi`,
     * `phpdbg` and `php-config` fall through to the PATH fallback, because none of them can
     * run a CLI script.
     */
    private const array PHP_CLI_NAMES = ['php', 'php-win'];

    /** @see self::PHP_CLI_NAMES */
    private const string PHP_CLI_PATTERN = '/^php[0-9]+(?:\.[0-9]+)?$/';

    /** The subcommand FrankenPHP uses to run a script as CLI. */
    private const string FRANKENPHP_CLI_SUBCOMMAND = 'php-cli';

    /**
     * The real CLI a FrankenPHP bundle ships beside its host binary.
     *
     * It is one name rather than a list, because that is what the Windows runtime directory
     * contains and every extra candidate would be a launch path nothing has run.
     * `php-win.exe` is absent, because it is the GUI-subsystem build, whose standard streams
     * behave differently from the console build the detached spawn redirects into a log file.
     */
    private const string SIBLING_CLI_NAME = 'php.exe';

    /** @var array{int, string}|null The pid and the executable {@see macExecutable()} found for it. */
    private static ?array $macExecutable = null;

    /**
     * The program plus any leading arguments, ready to be followed by the script path.
     *
     * @return non-empty-list<string>
     */
    public static function prefix(): array
    {
        return self::forHost(self::hostBinary(), self::runningExecutable());
    }

    /** `PHP_BINARY` as a path this process can open, see {@see readableBinary()}. */
    public static function hostBinary(): string
    {
        return self::readableBinary(PHP_BINARY, AppDataRoot::programRoot());
    }

    /**
     * `$phpBinary` spelled in UTF-8, as every other path PHP gives is, or on Windows the file of
     * the same name in the program folder's bundled runtime when no UTF-8 spelling names a file.
     *
     * PHP on Windows reports `PHP_BINARY` in the PC's ANSI code page, with a `?` for each
     * letter that page cannot write. In a program folder such as "Tabularr Médias" on an
     * English Windows, the reported path has a `?` and names no file. In "Tabularr Фильмы" on a
     * Windows set to Russian, it holds that code page's bytes, which PHP's own file functions
     * accept, but a worker's command line joins it to the worker script's UTF-8 path, and the
     * joined line names no file in either spelling. Either way a worker started from it never
     * ran. So a path that is not UTF-8 is read in the ANSI code page first, and when that still
     * names no file, the namesake in `<program folder>\runtime\frankenphp` is the running binary
     * spelled in UTF-8, because the binary's own name is ASCII. A UTF-8 path that is a file, a
     * binary outside the bundle with no file in either spelling, and a POSIX host, which reports
     * its paths as they are, keep what PHP said.
     *
     * @param string $phpBinary Normally `PHP_BINARY`.
     * @param string $programRoot Normally {@see AppDataRoot::programRoot()}.
     * @param ?HostPlatform $platform The running host when null.
     */
    public static function readableBinary(string $phpBinary, string $programRoot, ?HostPlatform $platform = null): string
    {
        if ($phpBinary === '' || ($platform ?? HostPlatform::current()) !== HostPlatform::Windows) {
            return $phpBinary;
        }
        $isUtf8 = preg_match('//u', $phpBinary) === 1;
        if ($isUtf8 && @is_file($phpBinary)) {
            return $phpBinary;
        }

        if (!$isUtf8 && function_exists('sapi_windows_cp_conv') && function_exists('sapi_windows_cp_get')) {
            $converted = @sapi_windows_cp_conv(sapi_windows_cp_get('ansi'), 65001, $phpBinary);
            if (is_string($converted) && $converted !== '' && @is_file($converted)) {
                return $converted;
            }
        }

        $name = preg_replace('#^.*[\\\\/]#', '', $phpBinary) ?? $phpBinary;
        $namesake = $programRoot . '/runtime/frankenphp/' . $name;

        return @is_file($namesake) ? str_replace('/', '\\', $namesake) : $phpBinary;
    }

    /**
     * The prefix for a host that reports `$phpBinary` while running `$runningExecutable`.
     *
     * The two arguments are the two ways to ask one question, in order of trust.
     * `PHP_BINARY` is the SAPI's own claim and the running executable is the kernel's, and
     * only the second answers for a host that leaves the first empty.
     *
     * @param string $phpBinary Normally `PHP_BINARY`.
     * @param string $runningExecutable Normally {@see runningExecutable()}, and `''` where
     *        the platform cannot be asked.
     * @param ?HostPlatform $platform The running host when null; see {@see forBinary()}.
     * @return non-empty-list<string>
     */
    public static function forHost(string $phpBinary, string $runningExecutable, ?HostPlatform $platform = null): array
    {
        return self::forBinary(trim($phpBinary) !== '' ? $phpBinary : $runningExecutable, $platform);
    }

    /**
     * The executable backing this process according to the kernel, or `''` where the
     * question cannot be asked, on Windows or under a `/proc` the unit hides.
     *
     * The `is_file()` on the target matters. A binary replaced under a running process, as
     * an in-app update does, makes `readlink()` answer `"/path/to/frankenphp (deleted)"`, and
     * naming that file to a shell fails as obscurely as the defect this resolves.
     */
    public static function runningExecutable(?HostPlatform $platform = null): string
    {
        $exe = ($platform ?? HostPlatform::current()) === HostPlatform::MacOs
            ? self::macExecutable((int) getmypid())
            : @readlink('/proc/self/exe');

        return is_string($exe) && $exe !== '' && @is_file($exe) ? $exe : '';
    }

    /**
     * The first text segment `lsof -Fn` reports for a process, which on macOS is its
     * executable, followed by `dyld` and the libraries it maps. `''` when there is none.
     */
    public static function firstTextSegment(string $lsofOutput): string
    {
        foreach (preg_split('/\R/', $lsofOutput) ?: [] as $line) {
            if (str_starts_with($line, 'n/')) {
                return substr($line, 1);
            }
        }

        return '';
    }

    /**
     * The executable the kernel names for `$pid` through {@see MacProcessPath}, or the one
     * `lsof` names where PHP has no FFI, asked once per process.
     *
     * `lsof` reads every open file of the account, so a file on a share whose server has gone
     * silent holds it in the kernel until macOS unmounts the share, and the worker launch that
     * asked with it, which is why the kernel is asked first. Every worker launch asks for the
     * prefix once or twice. A process keeps its executable, so the answer is kept against the
     * pid, and a fork with a new pid asks again. {@see runningExecutable()} still checks the file
     * exists.
     */
    private static function macExecutable(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }
        if (self::$macExecutable !== null && self::$macExecutable[0] === $pid) {
            return self::$macExecutable[1];
        }
        $kernel = MacProcessPath::of($pid);
        if ($kernel !== '') {
            self::$macExecutable = [$pid, $kernel];

            return $kernel;
        }
        $output = (new CommandOutputReader())->read(
            CommandLine::create('lsof')->with('-a', '-p', (string) $pid, '-d', 'txt', '-Fn'),
        );
        if ($output->isFailure()) {
            return '';
        }
        self::$macExecutable = [$pid, self::firstTextSegment($output->getValue())];

        return self::$macExecutable[1];
    }

    /**
     * The same prefix as one platform-quoted string, for a caller that builds a command line
     * rather than an argument list.
     *
     * {@see CommandLine} quotes it rather than `escapeshellarg()`. Every caller is a
     * launcher, and on Windows a launcher's string goes to `CreateProcess` through
     * `proc_open`'s `bypass_shell`, where `escapeshellarg()` is the wrong quoter twice: it
     * does not double a trailing backslash, so an install path ending in one swallows the
     * argument that follows, and it deletes `%` and `!` to defend against a `cmd.exe` that is
     * not in the picture. An install under `C:\Users\Bob!\` would launch nothing.
     */
    public static function shellPrefix(): string
    {
        return implode(' ', array_map(CommandLine::quote(...), self::prefix()));
    }

    /**
     * @param string $phpBinary Normally `PHP_BINARY`, and a parameter so both hosts can be
     *        exercised from either one.
     * @param ?HostPlatform $platform The running host when null, and a parameter for the reason
     *        {@see DetachedProcess::needsNonInheritingSpawn()} takes the SAPI. The
     *        sibling-CLI rule is Windows-only, so a test that let the running box decide
     *        would cover one of the two answers and skip the other.
     * @return non-empty-list<string>
     */
    public static function forBinary(string $phpBinary, ?HostPlatform $platform = null): array
    {
        $phpBinary = trim($phpBinary);
        if ($phpBinary === '') {
            return ['php'];
        }

        $base = preg_replace('#^.*[\\\\/]#', '', $phpBinary) ?? $phpBinary;
        $base = strtolower(preg_replace('/\.(exe|com|bat|cmd)$/i', '', $base) ?? $base);

        if (in_array($base, self::PHP_CLI_NAMES, true) || preg_match(self::PHP_CLI_PATTERN, $base) === 1) {
            return [$phpBinary];
        }

        if (str_contains($base, 'frankenphp')) {
            $sibling = self::siblingCli($phpBinary, $platform ?? HostPlatform::current());

            return $sibling !== null ? [$sibling] : [$phpBinary, self::FRANKENPHP_CLI_SUBCOMMAND];
        }

        // Something else is hosting the process. A bare `php` off PATH stays the answer,
        // because inventing a subcommand for an unknown binary would turn a working fallback
        // into a guess.
        return ['php'];
    }

    /**
     * The real CLI shipped beside a FrankenPHP host binary, or null when there is none to
     * use, which is every POSIX host and any Windows runtime directory without one.
     *
     * The class docblock says why the rule is Windows-only: it rests on the host's directory
     * being a private bundle directory, which is true of the runtime folder the installer
     * lays down and not of a shared POSIX bindir.
     *
     * The directory is split off by hand rather than with `dirname()`, so the separator style
     * of the caller's path survives into the command line. A launcher's path is matched by
     * string elsewhere, in `Stop-DetachedChildren` in `deploy/run-app.ps1`, and re-spelling
     * one half of it is how such a matcher finds nothing.
     *
     * It tests existence alone. `is_executable()` would make the answer depend on a
     * fixture's mode bits, and a stat cannot usefully tell a present but unrunnable binary
     * from a healthy one. Whether a bundled runtime works is an install-time question, and
     * `deploy/windows/verify-install.ps1` runs this CLI against the extension gate with PHPRC
     * set. A bundled runtime invoked without its ini has no extensions and dies on
     * `curl_init()` being undefined, which names nothing about ini files.
     */
    private static function siblingCli(string $hostBinary, HostPlatform $platform): ?string
    {
        if ($platform->isPosix()) {
            return null;
        }

        // Not max() of the two strrpos results, because one is `false` whenever that
        // separator is absent and `max(0, false)` cannot be told from a real hit at offset
        // 0.
        $directory = '';
        foreach (['/', '\\'] as $separator) {
            $at = strrpos($hostBinary, $separator);
            if ($at !== false && $at + 1 > strlen($directory)) {
                $directory = substr($hostBinary, 0, $at + 1);
            }
        }

        // A bare name resolved off PATH has no directory to look beside.
        if ($directory === '') {
            return null;
        }

        $candidate = $directory . self::SIBLING_CLI_NAME;

        return @is_file($candidate) ? $candidate : null;
    }
}
