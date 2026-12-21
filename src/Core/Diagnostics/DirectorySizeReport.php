<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * The last measured size of each data directory, stored as one small JSON file.
 *
 * It is a file rather than a settings row because the data is derived: recomputable from the
 * filesystem at any time, and meaningful only with the timestamp it was taken at.
 * `app_settings` is for values a user chose, and putting a measurement there would make it
 * look like one, so `SettingsRegistry` would owe it a type, a default and bounds that mean
 * nothing for a byte count.
 *
 * It does not live in the library database, for the reason {@see \App\Core\Database\DatabaseEpoch}
 * and the restore report do not. A restore replaces that database, and a measurement of this
 * installation's directories has nothing to do with whichever backup was restored. The
 * runtime directory is the one place that survives the swap.
 *
 * It is stored rather than measured on demand, because the trash directory lives on the
 * media filesystem and can hold an entire library. A {@see \App\Core\Health\HealthCheck}
 * runs on the request path behind the topbar badge and does no work like that, and Settings,
 * Status would hang the same way. The walk happens once, inside the scheduled
 * Clean Up Tabularr Data task, and everything that reads a size reads it from here, labeled
 * with when it was taken.
 *
 * It is best-effort in both directions. An unreadable, empty, or malformed file reads as no
 * measurement rather than an error, and `$problem` says why, so a reader can tell it from a
 * report that was never written, which is normal on a fresh install that has not run the task yet.
 */
final class DirectorySizeReport
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DIRECTORY_SIZES;

    /**
     * One measured directory.
     *
     * `complete` carries {@see \App\Core\Utils\DirectoryTools}' entry-budget verdict, so a
     * reader can report a lower bound rather than a total the walk did not finish computing.
     *
     * @param list<array{key: string, label: string, path: string, bytes: int, files: int, complete: bool}> $directories
     * @return Result<null>
     */
    public function write(array $directories, int $measuredAt): Result
    {
        $payload = Json::encodeValue(
            ['measured_at' => $measuredAt, 'directories' => $directories],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
        );
        if ($payload === null) {
            return Result::invalidJsonFailure('Could not encode the folder size report for storage.');
        }

        $path = self::path();
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure('Could not write ' . LogText::path($path));
        }

        if (@file_put_contents($path, $payload, LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write ' . LogText::path($path));
        }
        return Result::success();
    }

    /**
     * The stored report, or null when there is none to read.
     *
     * @return array{measured_at: int, directories: list<array{key: string, label: string, path: string, bytes: int, files: int, complete: bool}>}|null
     */
    public function read(?string &$problem): ?array
    {
        $problem = null;
        $path = self::path();
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            $problem = 'Folder size report at ' . $path . ' could not be read; read as no measurement.';

            return null;
        }
        if ($raw === '') {
            // The writer truncates the file before it writes, so an empty one is a write that did not finish.
            $problem = 'Folder size report at ' . $path . ' is empty; read as no measurement.';

            return null;
        }

        $decoded = Json::decodeValue($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::file('Folder size report', $path, $jsonError ?? 'Expected an array or object.', 'no measurement');
        }
        if (!is_array($decoded) || !isset($decoded['directories']) || !is_array($decoded['directories'])) {
            return null;
        }

        $directories = [];
        foreach ($decoded['directories'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $directories[] = [
                'key'      => Cast::toString($entry['key'] ?? ''),
                'label'    => Cast::toString($entry['label'] ?? ''),
                'path'     => Cast::toString($entry['path'] ?? ''),
                'bytes'    => Cast::toInt($entry['bytes'] ?? 0),
                'files'    => Cast::toInt($entry['files'] ?? 0),
                'complete' => (bool) ($entry['complete'] ?? true),
            ];
        }

        return [
            'measured_at' => Cast::toInt($decoded['measured_at'] ?? 0),
            'directories' => $directories,
        ];
    }

    /**
     * The measured size of one directory by key, or null when it was not measured.
     *
     * Null and zero are different answers and the callers depend on that. A trash directory
     * that has never been measured must not read as zero bytes under the threshold.
     *
     * @return array{bytes: int, files: int, complete: bool, measured_at: int}|null
     */
    public function forKey(string $key, ?string &$problem): ?array
    {
        $report = $this->read($problem);
        if ($report === null) {
            return null;
        }

        foreach ($report['directories'] as $entry) {
            if ($entry['key'] === $key) {
                return [
                    'bytes'       => $entry['bytes'],
                    'files'       => $entry['files'],
                    'complete'    => $entry['complete'],
                    'measured_at' => $report['measured_at'],
                ];
            }
        }

        return null;
    }

    /** The absolute path of the report file. */
    public static function path(): string
    {
        return AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . self::FILE_NAME;
    }
}
