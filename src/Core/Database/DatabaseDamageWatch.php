<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\BootError;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * Turns a query that fails with SQLite's damage codes on one of the app's databases into a
 * {@see DatabaseDamageMarker} and one error line per process.
 *
 * {@see SqliteConnectionState::failed()} reports every failure here. Only the paths
 * {@see \App\Kernel\Bootstrap} registers count, so a damaged backup being judged or a
 * corrupt test fixture never raises the marker. It is process state, because the hook sits
 * in the connection wrapper below every container. A worker reports a path again once the
 * marker is gone, because a restore or a passing check cleared the earlier report.
 */
final class DatabaseDamageWatch
{
    /** SQLite's primary result codes that mean the bytes on disk are wrong. */
    private const array DAMAGE_CODES = [11, 26];

    /** @var array<string, true> The watched database paths, keyed by {@see PathNormalizer::onDiskKey()}. */
    private static array $watched = [];

    private static ?DatabaseDamageMarker $marker = null;

    private static string $scriptName = '';

    /** @var array<string, true> The paths this process already reported. */
    private static array $reported = [];

    private function __construct() {}

    /**
     * Watches `$databasePaths` and reports damage into `$marker`.
     *
     * @param list<string> $databasePaths
     */
    public static function watch(array $databasePaths, DatabaseDamageMarker $marker, string $scriptName): void
    {
        self::$watched = [];
        foreach ($databasePaths as $path) {
            self::$watched[PathNormalizer::onDiskKey($path)] = true;
        }
        self::$marker = $marker;
        self::$scriptName = $scriptName;
    }

    /** Stops watching, so a test leaves no hook behind. */
    public static function reset(): void
    {
        self::$watched = [];
        self::$marker = null;
        self::$scriptName = '';
        self::$reported = [];
    }

    /**
     * Records a failed call on a connection whose files are `$filenames`, the main file first and
     * then the attached ones, when it is damage and one of them is watched.
     *
     * Every watched file of the connection is named, because SQLite's message does not say which
     * file it read. Optimize Databases checks each and names the damaged one.
     *
     * @param list<string> $filenames
     */
    public static function failed(array $filenames, int $code, string $message): void
    {
        if (self::$marker === null || !in_array($code & 0xFF, self::DAMAGE_CODES, true)) {
            return;
        }

        $files = array_values(array_filter($filenames, static fn(string $file): bool => isset(self::$watched[PathNormalizer::onDiskKey($file)])));
        if ($files === []) {
            return;
        }
        $key = implode('|', array_map(PathNormalizer::onDiskKey(...), $files));
        if (isset(self::$reported[$key]) && self::$marker->exists()) {
            return;
        }
        self::$reported[$key] = true;

        self::$marker->record($files, $message);
        BootError::log(
            sprintf(
                NameMark::fromStars('SQLite reported damage in %s: %s. Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page, which checks each file and names the damaged one.',
                count($files) === 1 ? $files[0] : implode(' or ', $files) . ', which share one connection',
                $message,
            ),
            self::$scriptName,
        );
    }
}
