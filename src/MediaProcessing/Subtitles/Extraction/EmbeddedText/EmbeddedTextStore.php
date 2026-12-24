<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;

/**
 * The on-disk layout of the embedded text cache, and the only class that reads or writes it.
 *
 * Each video has one entry directory named by {@see EmbeddedTextKey::directoryName()}. It
 * holds the extracted track files, `manifest.json` once an extraction finished,
 * `request.json` from the request that started one, `failure.json` from one that failed, and
 * `.lock`, which a running extraction holds for its whole run. The operating system releases
 * the lock when that process dies, so a held lock always means a live extraction.
 */
final class EmbeddedTextStore
{
    public const string DIRECTORY_NAME = AppDataRoot::EMBEDDED_TEXT_FOLDER;

    private const string MANIFEST_FILE = 'manifest.json';
    private const string REQUEST_FILE = 'request.json';
    private const string FAILURE_FILE = 'failure.json';
    private const string LOCK_FILE = AppDataRoot::LOCK_SUFFIX;

    /** @param string $root The cache directory. Empty means `<runtime>/embedded-text`, and tests pass their own. */
    public function __construct(
        private readonly string $root = '',
    ) {}

    public function root(): string
    {
        return $this->root !== '' ? $this->root : AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . self::DIRECTORY_NAME;
    }

    public function entryDirectory(EmbeddedTextKey $key): string
    {
        return $this->root() . DIRECTORY_SEPARATOR . $key->directoryName();
    }

    public function trackPath(EmbeddedTextKey $key, EmbeddedTextTrack $track): string
    {
        return $this->entryDirectory($key) . DIRECTORY_SEPARATOR . $track->fileName;
    }

    /** The kept PGS stream of a timing track, or null when the cache did not keep one. */
    public function imagePath(EmbeddedTextKey $key, EmbeddedTextTrack $track): ?string
    {
        return $track->imageFileName === '' ? null : $this->entryDirectory($key) . DIRECTORY_SEPARATOR . $track->imageFileName;
    }

    /** Creates the entry directory. Returns false when it does not exist afterwards. */
    public function ensureEntryDirectory(EmbeddedTextKey $key): bool
    {
        $dir = $this->entryDirectory($key);

        return is_dir($dir) || @mkdir($dir, 0o775, true) || is_dir($dir);
    }

    /** The finished extraction for `$key`, or null when there is none or it is unreadable. */
    public function readManifest(EmbeddedTextKey $key, ?string &$problem): ?EmbeddedTextManifest
    {
        $problem = null;
        $json = @file_get_contents($this->path($key, self::MANIFEST_FILE));
        if ($json === false || $json === '') {
            return null;
        }

        $manifest = EmbeddedTextManifest::fromJson($json, $key, $jsonProblem);
        if ($jsonProblem !== null) {
            $problem = StoredJsonProblem::file('Embedded subtitle manifest', $this->path($key, self::MANIFEST_FILE), $jsonProblem, 'no cached subtitles');
        }
        return $manifest;
    }

    /**
     * Writes the manifest beside itself and renames it into place, so a reader never sees
     * half of one. The rename stays inside the entry directory, which makes it atomic.
     * @return Result<null>
     */
    public function writeManifest(EmbeddedTextManifest $manifest): Result
    {
        $encoded = $manifest->toJson();
        if ($encoded->isFailure()) {
            return $encoded;
        }

        return $this->installManifest($manifest->key, $encoded->getValue());
    }

    /** @return Result<null> */
    private function installManifest(EmbeddedTextKey $key, string $json): Result
    {
        if (!$this->ensureEntryDirectory($key)) {
            return Result::fileSystemFailure('Could not create the embedded text manifest folder.');
        }

        $path = $this->path($key, self::MANIFEST_FILE);
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $json) === false) {
            return Result::fileSystemFailure('Could not write the embedded text manifest.');
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);
            return Result::fileSystemFailure('Could not install the embedded text manifest.');
        }

        return Result::success();
    }

    /** The map of the images of the copied track `$key` names, or null when the track is not copied yet. */
    public function readImages(EmbeddedTextKey $key): ?CueImageMap
    {
        $json = @file_get_contents($this->path($key, self::MANIFEST_FILE));

        return $json === false || $json === '' ? null : CueImageMap::fromJson($json);
    }

    /**
     * Writes the map beside the copy of the track, as {@see writeManifest()} writes a manifest, once the
     * copy is whole.
     *
     * @return Result<null>
     */
    public function writeImages(EmbeddedTextKey $key, CueImageMap $map): Result
    {
        $json = $map->toJson();
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the map of the images of a subtitle.');
        }

        return $this->installManifest($key, $json);
    }

    /** Records a read, because pruning deletes the entries read longest ago first. */
    public function markUsed(EmbeddedTextKey $key): void
    {
        @touch($this->path($key, self::MANIFEST_FILE));
    }

    /** Records which file the extraction for `$key` reads. Its mtime is the request time.
     * @return Result<null>
     */
    public function writeRequest(EmbeddedTextKey $key, string $videoPath): Result
    {
        $json = Json::encodeStored(['video_path' => $videoPath]);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the embedded text request path for storage.');
        }
        if (!$this->ensureEntryDirectory($key)
            || @file_put_contents($this->path($key, self::REQUEST_FILE), $json) === false) {
            return Result::fileSystemFailure('Could not write the embedded text request.');
        }
        return Result::success();
    }

    /** @return array{video_path: string, requested_at: int}|null */
    public function readRequest(EmbeddedTextKey $key, ?string &$problem): ?array
    {
        $problem = null;
        $path = $this->path($key, self::REQUEST_FILE);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $data = Json::decodeStored($raw, $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $problem = StoredJsonProblem::file('Embedded subtitle request', $path, $jsonError ?? 'Expected an array or object.', 'no extraction request');
        }
        $mtime = @filemtime($path);
        if (!is_array($data) || $mtime === false) {
            return null;
        }

        $videoPath = Cast::toString($data['video_path'] ?? '');
        if ($videoPath === '') {
            return null;
        }

        return ['video_path' => $videoPath, 'requested_at' => $mtime];
    }

    /**
     * Records why an extraction failed.
     *
     * @param int $attempts how many extractions in a row read this version of the video and got no subtitles from it
     * @return Result<null>
     */
    public function recordFailure(EmbeddedTextKey $key, string $reason, int $attempts = 0): Result
    {
        $json = Json::encodeValue(['reason' => $reason, 'attempts' => $attempts]);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the embedded text failure for storage.');
        }
        if (!$this->ensureEntryDirectory($key)
            || @file_put_contents($this->path($key, self::FAILURE_FILE), $json) === false) {
            return Result::fileSystemFailure('Could not write the embedded text failure.');
        }
        return Result::success();
    }

    /** @return array{reason: string, failed_at: int, attempts: int}|null */
    public function readFailure(EmbeddedTextKey $key, ?string &$problem): ?array
    {
        $problem = null;
        $path = $this->path($key, self::FAILURE_FILE);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $data = Json::decodeStored($raw, $jsonError);
        if ($jsonError !== null || !is_array($data)) {
            $problem = StoredJsonProblem::file('Embedded subtitle failure record', $path, $jsonError ?? 'Expected an array or object.', 'no recorded failure');
        }
        $mtime = @filemtime($path);
        if (!is_array($data) || $mtime === false) {
            return null;
        }

        return ['reason' => Cast::toString($data['reason'] ?? ''), 'failed_at' => $mtime, 'attempts' => Cast::toInt($data['attempts'] ?? 0)];
    }

    public function clearFailure(EmbeddedTextKey $key): void
    {
        @unlink($this->path($key, self::FAILURE_FILE));
    }

    /**
     * Whether another process holds the lock for `$key` now.
     *
     * It is a snapshot taken by trying the lock without waiting. A second handle in the
     * process that holds the lock also reads as held, which keeps a worker from pruning its
     * own entry.
     */
    public function isExtractionRunning(EmbeddedTextKey $key): bool
    {
        $path = $this->path($key, self::LOCK_FILE);
        if (!is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'c');
        if (!is_resource($handle)) {
            return false;
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return true;
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return false;
    }

    /**
     * Takes the lock for `$key` without waiting.
     *
     * @return resource|null The held handle, or null when another process holds the lock or
     *                       the lock file cannot be opened.
     */
    public function tryLock(EmbeddedTextKey $key)
    {
        if (!$this->ensureEntryDirectory($key)) {
            return null;
        }

        $handle = @fopen($this->path($key, self::LOCK_FILE), 'c');
        if (!is_resource($handle)) {
            return null;
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource $handle A handle {@see tryLock()} returned. */
    public function unlock($handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    /**
     * Every entry directory under the cache root. Other names are ignored.
     *
     * @return list<EmbeddedTextKey>
     */
    public function keys(): array
    {
        $names = @FolderListing::scan($this->root());
        if ($names === false) {
            return [];
        }

        $keys = [];
        foreach ($names as $name) {
            $key = EmbeddedTextKey::fromDirectoryName($name);
            if ($key !== null && is_dir($this->root() . DIRECTORY_SEPARATOR . $name)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** When the entry was last read or written, as a Unix time. */
    public function lastUsed(EmbeddedTextKey $key): int
    {
        $mtime = 0;
        foreach ([self::MANIFEST_FILE, self::REQUEST_FILE, self::FAILURE_FILE] as $file) {
            $mtime = max($mtime, (int) @filemtime($this->path($key, $file)));
        }

        return $mtime > 0 ? $mtime : (int) @filemtime($this->entryDirectory($key));
    }

    /** The bytes the entry's files hold. An entry is one directory with no subdirectories. */
    public function bytes(EmbeddedTextKey $key): int
    {
        $bytes = 0;
        foreach ((array) @FolderListing::scan($this->entryDirectory($key)) as $name) {
            $path = $this->entryDirectory($key) . DIRECTORY_SEPARATOR . $name;
            if (is_string($name) && is_file($path)) {
                $bytes += (int) @filesize($path);
            }
        }

        return $bytes;
    }

    /** Deletes the entry. Returns false when anything in it could not be removed. */
    public function delete(EmbeddedTextKey $key): bool
    {
        $dir = $this->entryDirectory($key);
        if (!is_dir($dir)) {
            return true;
        }

        foreach ((array) @FolderListing::scan($dir) as $name) {
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_string($name) && is_file($path)) {
                @unlink($path);
            }
        }

        return @rmdir($dir);
    }

    /** Deletes every file of the entry except its lock and request, before an extraction writes new ones. */
    public function clearExtractedFiles(EmbeddedTextKey $key): void
    {
        $dir = $this->entryDirectory($key);
        foreach ((array) @FolderListing::scan($dir) as $name) {
            if (!is_string($name) || in_array($name, [self::LOCK_FILE, self::REQUEST_FILE], true)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function path(EmbeddedTextKey $key, string $file): string
    {
        return $this->entryDirectory($key) . DIRECTORY_SEPARATOR . $file;
    }
}
