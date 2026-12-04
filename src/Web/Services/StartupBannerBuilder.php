<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\StartupBanner;
use App\Core\Logging\LogClock;
use App\Core\Platform\HostSystem;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Gathers the facts the startup banner reports and hands them to
 * {@see StartupBanner} to lay out.
 *
 * The split matters. The formatter is a dependency-free string builder, and everything
 * that reaches into Config, the database and `/proc` lives here, in the web tier, which
 * may depend on `App\Library` freely. That keeps `App\Core\Diagnostics` from acquiring a
 * database dependency for one line.
 *
 * The selection answers the questions an operator asks in the first minute after a
 * restart and nothing else: which build this is, how it is executing, what it runs on,
 * which files it uses, and whether the background tier started. The last two earn their
 * place repeatedly, because a deployment reading a different database or config.json than
 * its operator assumes looks healthy from every other angle, and the resolved paths on the
 * boot line settle it without a debugging session. The Status settings page holds the
 * deeper runtime inventory, and this is the boot-time subset.
 *
 * Every fact is best-effort. A field that cannot be read prints "unavailable" rather
 * than a guess, and no failure here may prevent the banner from being logged.
 */
final class StartupBannerBuilder
{
    /** Printed in place of any fact that could not be read. */
    private const string UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly Config          $config,
        private readonly MainDatabase $mainDatabase,
        private readonly StartupBanner   $banner,
        private readonly ByteFormatter   $byteFormatter,
        private readonly HostResources   $hostResources,
        private readonly LogClock        $logClock,
    ) {}

    /**
     * Build the banner's lines.
     *
     * @param string $backgroundServices The summary returned by
     *        {@see \App\Web\WebKernel::ensureBackgroundServices()}
     * @return list<string>
     */
    public function build(string $backgroundServices): array
    {
        return $this->banner->render(
            AppVersion::NAME . ' ' . AppVersion::display(),
            [
                'Version'             => $this->version(),
                'Runtime'             => $this->runtime(),
                'PHP'                 => $this->php(),
                'Platform'            => $this->platform(),
                'Processor'           => $this->processor(),
                'Total Memory'        => $this->formatBytes($this->hostResources->totalMemoryBytes()),
                'Available Memory'    => $this->formatBytes($this->hostResources->availableMemoryBytes()),
                'Process'             => $this->process(),
                'Log Timezone'        => $this->logClock->now()->format('e (P)'),
                'Data Root'           => $this->dataRoot(),
                'Config File'         => $this->resolved($this->config->getConfigJsonPath()),
                'Log Directory'       => $this->resolved($this->config->getLogDir()),
                'Database'            => $this->resolved($this->mainDatabase->getDatabasePath()),
                'Schema'              => $this->schema(),
                'Background Services' => $backgroundServices,
            ],
        );
    }

    /** The banner's one line where the whole of it does not go, which names the build. */
    public function summary(): string
    {
        return AppVersion::NAME . ' ' . $this->version();
    }

    /**
     * Which build this is, precisely enough to answer a bug report.
     *
     * The version alone cannot do that. Two installs both reporting `v0.1.0-beta` may be
     * weeks of commits apart, and the log is where somebody looks when the two behave
     * differently. So the line names the commit as well, the pairing Plex prints as
     * `1.41.3.9314-a0bfb8370`. In a packaged build the build number rides along inside
     * {@see AppVersion::display()}.
     *
     * It goes through {@see AppVersion::commit()} and never the raw constant. The constant
     * is empty in every source tree, so reading it directly prints `commit: dev` on every
     * checkout on every machine at every commit, which is identical for all of them and an
     * answer to nothing. `commit()` asks the checkout, and `dev` survives only where even
     * that cannot answer, where it is the truth.
     */
    private function version(): string
    {
        return sprintf(
            '%s (commit: %s, channel: %s)',
            AppVersion::display(),
            AppVersion::commit(),
            AppVersion::CHANNEL,
        );
    }

    /**
     * Where this process keeps its user data ({@see AppDataRoot}), and whether
     * that came from the TABULARR_DATA_DIR override or the built-in `<app>/data` default.
     */
    private function dataRoot(): string
    {
        $pinned = trim((string) getenv(AppDataRoot::ENV_VAR)) !== '';

        return $this->resolved(AppDataRoot::resolve())
            . ($pinned ? ' (' . AppDataRoot::ENV_VAR . ')' : ' (default)');
    }

    /**
     * How this process serves requests.
     *
     * The banner is written at boot, so this field has three states rather than two.
     *
     * Logging it from inside the worker loop, on the first request, lets this line report
     * observed fact, and it is the wrong trade. A server started on Monday and first
     * visited on Thursday then logs nothing about its own boot until Thursday, which is the
     * opposite of what a boot banner is for. So the banner is written at boot, and this
     * line has to be honest about the window it is written inside. Under FrankenPHP,
     * "worker" and "classic" are indistinguishable until `frankenphp_handle_request()` is
     * attempted, and the attempt blocks until a request arrives.
     *
     * The unobserved state therefore says so, rather than picking one. It resolves
     * within the same second on a busy deployment, and web/index.php logs a one-line
     * confirmation the moment it does, in both directions.
     */
    private function runtime(): string
    {
        if (FrankenPhpRuntime::isWorkerMode()) {
            return 'FrankenPHP worker mode — long-lived process, state persists across requests';
        }

        if (FrankenPhpRuntime::extensionAvailable()) {
            return FrankenPhpRuntime::modeObserved()
                ? 'FrankenPHP classic mode — one request per execution'
                : 'FrankenPHP — worker or classic mode; the first request confirms which';
        }

        if (PHP_SAPI === 'cli-server') {
            return 'PHP built-in development server — one request per execution';
        }

        return PHP_SAPI . ' — one request per execution';
    }

    private function php(): string
    {
        $memoryLimit = ini_get('memory_limit');

        return sprintf(
            '%s (SAPI: %s, memory_limit: %s), SQLite %s',
            PHP_VERSION,
            PHP_SAPI,
            $memoryLimit === false || $memoryLimit === '' ? self::UNAVAILABLE : $memoryLimit,
            Cast::toString(\SQLite3::version()['versionString']),
        );
    }

    private function platform(): string
    {
        return HostSystem::label();
    }

    private function processor(): string
    {
        $cpus = $this->hostResources->cpuCount();

        return $cpus === null ? self::UNAVAILABLE : $cpus . ' logical CPUs';
    }

    private function process(): string
    {
        $pid = getmypid();

        return sprintf(
            'PID %s (user: %s)',
            $pid === false ? self::UNAVAILABLE : (string) $pid,
            $this->processUser(),
        );
    }

    /**
     * The account this process runs as, as both a name and a number wherever both exist.
     *
     * ext-posix is the accurate answer and is absent on Windows, where get_current_user()
     * is right instead. The deployment that matters most, a Linux service running as its
     * own user, takes the first branch.
     *
     * The uid is not decoration. A name alone is ambiguous on a container that adopted
     * PUID and PGID, because the remap uses `usermod -o`, which permits a uid already
     * spoken for. `PUID=33` makes the app's account share a number with `www-data`, and
     * `PUID=65534` shares one with `nobody`, and `posix_getpwuid()` returns whichever
     * passwd entry it finds first. A banner reading "user: nobody" on an install the
     * operator configured as 65534 looks like a misconfiguration and is not one. The number
     * is what they set, so the number is always shown.
     */
    private function processUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $uid = posix_geteuid();
            $entry = posix_getpwuid($uid);
            $name = is_array($entry) && $entry['name'] !== ''
                ? $entry['name']
                // No passwd entry at all is the normal state under `--user 568:568`, which
                // is a supported way to run the image. The number still answers the question.
                : self::UNAVAILABLE;

            return sprintf('%s (uid %d)', $name, $uid);
        }

        $user = get_current_user();

        return $user !== '' ? $user : self::UNAVAILABLE;
    }

    /**
     * Both schema versions the app carries, which move independently: the database's
     * `PRAGMA user_version` (owned by SchemaMigrator) and config.json's own document
     * version (owned by ConfigJsonStore).
     */
    private function schema(): string
    {
        return sprintf(
            'database v%s, config v%d',
            $this->databaseSchemaVersion() ?? self::UNAVAILABLE,
            ConfigJsonStore::SCHEMA_VERSION,
        );
    }

    /**
     * The live `PRAGMA user_version`, or null when the database cannot be opened.
     *
     * It is guarded because the banner has to survive a boot in which the database is the
     * broken thing. That is the boot whose banner is worth the most, and it still reports
     * the path it failed on.
     */
    private function databaseSchemaVersion(): ?string
    {
        try {
            return (string) (int) $this->mainDatabase->getDb()->querySingle('PRAGMA user_version');
            // Intentional: an unopenable database must degrade this one field, never
            // cost the operator the whole banner.
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A path as the filesystem actually resolves it, falling back to the raw value.
     *
     * The banner's job is to end the "which file is it really using?" question, and
     * the raw values do not. Config derives its own config.json path with a `..`
     * segment still in it, and a Linux deployment's `/opt/tabularr/logs` becomes
     * `C:\opt\tabularr\logs` when the same app runs on the Windows development
     * box. Both are true, and neither is the string an operator would go and look at.
     *
     * There is no mount mapping and no comparison, because nothing downstream consumes
     * this. It resolves one local path for display and keeps the raw value when the target
     * does not exist, which is the case that matters, because a database not yet created
     * still gets named. That fallback is also the one that can print a path spelled two
     * ways at once, such as `C:\path\data/databases/tabularr.db`, since the app joins
     * with '/' and realpath() returns native separators when it succeeds. So the result
     * goes through {@see PathNormalizer::forDisplay()}, which is a no-op on the resolved
     * branch and settles the raw one.
     */
    private function resolved(string $path): string
    {
        if ($path === '') {
            return self::UNAVAILABLE;
        }

        $real = realpath($path);

        return PathNormalizer::forDisplay($real === false ? $path : $real);
    }

    private function formatBytes(?int $bytes): string
    {
        return $bytes === null ? self::UNAVAILABLE : $this->byteFormatter->format($bytes);
    }
}
