<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\FileRead;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The record of a media location move in flight: the config.json the move is about to
 * replace and the ID its database transaction commits, held under an exclusive lock from
 * before the rewrite until after the commit.
 *
 * The move writes config.json, whose folders and mounts name paths, before its database
 * transaction commits, so a process that dies between the two leaves a config.json naming the
 * new location over a database naming the old one. {@see settleInterrupted()} runs at the next
 * start, and a database that does not hold that ID gets config.json put back. The operating
 * system releases the lock of a process that died, so a record whose lock is free and that
 * still holds a document belongs to a move that never finished.
 */
final class MediaLocationMoveJournal
{
    public const string FILE_NAME = AppDataRoot::MEDIA_LOCATION_MOVE;

    /** @var resource|null Held from {@see begin()} to {@see end()}. */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * Records the config.json a move is about to replace and the ID its transaction commits,
     * and holds the record's lock until {@see end()}. A record another process holds means
     * another move is running.
     *
     * @param array<string, mixed> $originalConfig
     * @return Result<null>
     */
    public function begin(array $originalConfig, string $moveId): Result
    {
        $encoded = Json::encodeStored(['move_id' => $moveId, 'config' => $originalConfig], MediaLocationMoveRepository::JSON_FLAGS);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode config.json for the media location move record.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $handle = $this->open();
        if ($handle === null) {
            return Result::fileSystemFailure(sprintf('Could not open the media location move record %s.', LogText::path($this->path)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return Result::invalidArgumentFailure('Another media location move is running.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!@ftruncate($handle, 0) || @fwrite($handle, $encoded) !== strlen($encoded) || !@fflush($handle)) {
            ftruncate($handle, 0);
            flock($handle, LOCK_UN);
            fclose($handle);

            return Result::fileSystemFailure(sprintf('Could not write the media location move record %s.', LogText::path($this->path)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->handle = $handle;

        return Result::success('Media location move recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Releases the record. A move that finished, or whose failure left config.json as it
     * was, empties it first. A move whose config.json could not be put back keeps it, so the
     * next start puts it back.
     */
    public function end(bool $keep = false): void
    {
        if ($this->handle === null) {
            return;
        }
        if (!$keep) {
            ftruncate($this->handle, 0);
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        if (!$keep) {
            @unlink($this->path);
        }
    }

    /**
     * Settles a move that stopped before it finished, and answers whether a move is running
     * now. `$settle` receives the config.json that move replaced and the ID its transaction
     * commits, and makes config.json and the database agree. The record is emptied only once
     * `$settle` succeeds, so a failure is retried by the next start.
     *
     * @param callable(array<string, mixed>, string): Result<mixed> $settle
     * @return Result<bool> true while another process holds the record
     */
    public function settleInterrupted(callable $settle): Result
    {
        if (!is_file($this->path)) {
            return Result::successWithBool(false, 'No media location move is recorded.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $handle = $this->open();
        if ($handle === null) {
            return Result::fileSystemFailure(sprintf('Could not open the media location move record %s.', LogText::path($this->path)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return Result::successWithBool(true, 'A media location move is running.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            $contents = FileRead::bytes($handle, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);
            if ($contents === null) {
                return Result::fileSystemFailure(sprintf("Could not read the media location move record\n%s: %s", LogText::path($this->path), PhpErrorMessage::last('the system gave no reason')))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $error = null;
            $document = trim($contents) !== '' ? Json::decodeStored($contents, $error) : null;
            // A record cut short was being written when its process died, which is before the
            // move touched config.json, so there is nothing to put back.
            if (is_array($document) && $error === null && is_array($document['config'] ?? null) && is_string($document['move_id'] ?? null)) {
                /** @var array<string, mixed> $original */
                $original = $document['config'];
                $settled = $settle($original, $document['move_id']);
                if ($settled->isFailure()) {
                    return $settled;
                }
            }
            ftruncate($handle, 0);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        @unlink($this->path);

        return Result::successWithBool(false, 'The media location move record is settled.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return resource|null */
    private function open()
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return null;
        }
        $handle = @fopen($this->path, 'c+');

        return $handle === false ? null : $handle;
    }
}
