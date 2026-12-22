<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Received;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\ChunkReceipt;
use App\Core\Files\FileExtension;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/** Stores received subtitle bytes until an upload task installs or discards them. */
final readonly class ReceivedSubtitleStaging
{
    public function __construct(
        private UploadStaging $uploadStaging,
        private LoggerInterface $logger,
    ) {}

    /** @return Result<ReceivedSubtitleFile> */
    public function create(string $sessionId, string $name, int $size, ?int $mtime): Result
    {
        if ($name === '' || basename($name) !== $name || $name === '.' || $name === '..'
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return Result::invalidArgumentFailure('The received subtitle has an invalid file name.', LogLevel::Notice);
        }
        if (!in_array(strtolower(FileExtension::of($name)), SubtitleFormat::textFileExtensions(), true)) {
            return Result::invalidArgumentFailure('Choose an SRT, ASS, SSA, or VTT subtitle.', LogLevel::Notice);
        }
        if ($size < 1 || $size > SettingsRegistry::SUBTITLE_RECEIVED_MAX_BYTES) {
            return Result::invalidArgumentFailure('The subtitle exceeds the received file size limit.', LogLevel::Notice);
        }
        $sessionKey = self::keyForSession($sessionId);
        if ($sessionKey === null) {
            return Result::invalidArgumentFailure('The browser session is unavailable.', LogLevel::Notice);
        }

        $this->pruneExpired();
        $directory = $this->sessionDirectory($sessionKey);
        if (count(glob($directory . '/*.json') ?: []) >= SettingsRegistry::SUBTITLE_RECEIVED_MAX_FILES) {
            return Result::invalidArgumentFailure('This session has too many received subtitles.', LogLevel::Notice);
        }

        $file = new ReceivedSubtitleFile(bin2hex(random_bytes(16)), $sessionKey, $name, $size, $mtime, time());
        $encoded = Json::encodeStored([
            'id' => $file->id,
            'session_key' => $sessionKey,
            'name' => $name,
            'size' => $size,
            'mtime' => $mtime,
            'created_at' => $file->createdAt,
        ]);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode the received subtitle manifest for storage.');
        }
        $stagingPath = $this->pathFor($file);
        $created = $this->uploadStaging->create($stagingPath, $size);
        if ($created->isFailure()) {
            return $created;
        }
        if (@file_put_contents($this->manifestPath($file), $encoded, LOCK_EX) === false) {
            $this->uploadStaging->discard($stagingPath);
            return Result::fileSystemFailure('The received subtitle could not be recorded.');
        }

        return Result::successWithObject($file, 'Subtitle staging created.', LogLevel::Debug);
    }

    /**
     * @param resource $input
     * @return Result<ChunkReceipt>
     */
    public function append(string $sessionId, string $id, int $offset, mixed $input, string $checksum, ?int $length): Result
    {
        $found = $this->findForSession($sessionId, $id);
        if ($found->isFailure()) {
            return $found;
        }
        $file = $found->getValue();

        return $this->uploadStaging->append($this->pathFor($file), $file->size, $offset, $input, $checksum, $length);
    }

    /** @return Result<ReceivedSubtitleFile> */
    public function findForSession(string $sessionId, string $id): Result
    {
        $sessionKey = self::keyForSession($sessionId);
        if ($sessionKey === null) {
            return Result::invalidArgumentFailure('The browser session is unavailable.', LogLevel::Notice);
        }

        return $this->find($sessionKey, $id);
    }

    /** @return Result<ReceivedSubtitleFile> */
    public function find(string $sessionKey, string $id): Result
    {
        if (preg_match('/^[0-9a-f]{32}$/', $sessionKey) !== 1 || preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
            return Result::invalidArgumentFailure('The received subtitle ID is invalid.', LogLevel::Notice);
        }
        $manifest = $this->sessionDirectory($sessionKey) . '/' . $id . '.json';
        $raw = @file_get_contents($manifest);
        $data = $raw === false ? null : Json::decodeStored($raw, $jsonError);
        if (!is_array($data) || ($data['id'] ?? null) !== $id || ($data['session_key'] ?? null) !== $sessionKey) {
            return Result::fileNotFoundFailure('The received subtitle has expired.', LogLevel::Warning);
        }
        $name = $data['name'] ?? null;
        $size = $data['size'] ?? null;
        $createdAt = $data['created_at'] ?? null;
        if (!is_string($name) || !is_int($size) || !is_int($createdAt)) {
            return Result::invalidArgumentFailure('The received subtitle record is invalid.', LogLevel::Notice);
        }
        $file = new ReceivedSubtitleFile($id, $sessionKey, $name, $size, is_int($data['mtime'] ?? null) ? $data['mtime'] : null, $createdAt);
        if (max((int) @filemtime($manifest), (int) @filemtime($this->pathFor($file)))
            < time() - SettingsRegistry::SUBTITLE_RECEIVED_MAX_AGE_SECONDS) {
            $this->discard($file);
            return Result::fileNotFoundFailure('The received subtitle has expired.', LogLevel::Warning);
        }

        return Result::successWithObject($file, 'Received subtitle found.', LogLevel::Debug);
    }

    public function isComplete(ReceivedSubtitleFile $file): bool
    {
        return $this->uploadStaging->isComplete($this->pathFor($file))
            && $this->uploadStaging->receivedBytes($this->pathFor($file)) === $file->size;
    }

    public function pathFor(ReceivedSubtitleFile $file): string
    {
        return UploadStaging::pathFor($this->sessionDirectory($file->sessionKey), $file->id, 0);
    }

    public function discard(ReceivedSubtitleFile $file): void
    {
        $this->uploadStaging->discard($this->pathFor($file));
        @unlink($this->manifestPath($file));
        @rmdir($this->sessionDirectory($file->sessionKey));
    }

    /** Remove completed and partial files after the configured age. */
    public function pruneExpired(): void
    {
        $root = AppDataRoot::runtimeDir() . '/' . AppDataRoot::RECEIVED_SUBTITLES_FOLDER;
        $cutoff = time() - SettingsRegistry::SUBTITLE_RECEIVED_MAX_AGE_SECONDS;
        foreach (glob($root . '/*/*.json') ?: [] as $manifest) {
            $key = basename(dirname($manifest));
            $id = basename($manifest, '.json');
            if (preg_match('/^[0-9a-f]{32}$/', $key) !== 1 || preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
                continue;
            }
            $file = new ReceivedSubtitleFile($id, $key, '', 0, null, 0);
            $path = $this->pathFor($file);
            if (max((int) @filemtime($manifest), (int) @filemtime($path)) >= $cutoff) {
                continue;
            }
            $this->discard($file);
            $this->logger->debug('Expired received subtitle ' . $id . '.', LogCategory::forClass(self::class));
        }
        foreach (glob($root . '/*/.tmp/{.,}' . UploadStaging::FILE_PREFIX . '*', GLOB_BRACE) ?: [] as $path) {
            $id = UploadStaging::stagingIdOf(basename($path));
            $modified = @filemtime($path);
            if ($id === null || str_ends_with($path, UploadStaging::COMPLETE_SUFFIX) || $modified === false || $modified >= $cutoff) {
                continue;
            }
            $key = basename(dirname($path, 2));
            if (preg_match('/^[0-9a-f]{32}$/', $key) !== 1 || preg_match('/^[0-9a-f]{32}$/', $id) !== 1
                || is_file($root . '/' . $key . '/' . $id . '.json')) {
                continue;
            }
            $this->uploadStaging->discard($path);
            @rmdir($root . '/' . $key);
        }
    }

    private function manifestPath(ReceivedSubtitleFile $file): string
    {
        return $this->sessionDirectory($file->sessionKey) . '/' . $file->id . '.json';
    }

    private function sessionDirectory(string $sessionKey): string
    {
        return AppDataRoot::runtimeDir() . '/' . AppDataRoot::RECEIVED_SUBTITLES_FOLDER . '/' . $sessionKey;
    }

    private static function keyForSession(string $sessionId): ?string
    {
        return $sessionId === '' ? null : substr(hash('sha256', $sessionId), 0, 32);
    }
}
