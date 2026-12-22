<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;

/**
 * Reads the fingerprint and cue count of one external subtitle file.
 *
 * The inventory reads no file, so an external source leaves it without either. This is the
 * one read per file, for the source a user focuses or a plan names. On an SMB share a stat
 * alone costs about 6 ms, so a caller never runs this over a whole scope in one request.
 */
final readonly class ExternalSubtitleReader
{
    public function __construct(
        private UnreachableRootGuard $guard,
        private CueListLoader $cueListLoader,
        private SubtitleInventoryFactory $factory,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The source with its fingerprint and cue count. An embedded source comes back as it
     * went in. An image-based file, or a text file that does not parse, has no cue count.
     *
     * @return Result<SubtitleSource>
     */
    public function describe(SubtitleSource $source): Result
    {
        if (!$source->isExternal()) {
            return Result::successWithObject($source, 'An embedded source is dated by its video.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_INVENTORY);
        }

        $fingerprint = $this->fingerprint($source->path);
        if ($fingerprint->isFailure()) {
            return $fingerprint;
        }

        $cueCount = null;
        if (CueListLoader::canRead(TempDirectoryNames::extensionOf($source->path))) {
            $cues = $this->cueListLoader->fromPath($source->path)->log($this->resultHandler, __METHOD__);
            $cueCount = $cues->isSuccess() ? $cues->getValue()->count() : null;
        }

        return Result::successWithObject(
            $this->factory->withDetails($source, $fingerprint->getValue(), $cueCount),
            'Read ' . LogText::name($source->fileName) . '.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_INVENTORY);
    }

    /**
     * The file's size and modification time, or a failure when it is gone or its storage
     * is marked unreachable.
     *
     * @return Result<SourceFingerprint>
     */
    public function fingerprint(string $path): Result
    {
        // One stat, asked from a child on a share, so a silent share fails at once.
        return self::fingerprintOf($path, $this->guard->stat($path));
    }

    /**
     * {@see fingerprint()} from a stat the caller asked with its own questions, as
     * {@see UnreachableRootGuard::statAnswer()} reads it.
     *
     * @param array{type: string, size: int, mtime: int}|false|null $stat
     * @return Result<SourceFingerprint>
     */
    public static function fingerprintOf(string $path, array|false|null $stat): Result
    {
        if ($stat === null) {
            return Result::fileSystemFailure('The storage holding ' . LogText::path($path) . ' is not reachable.', LogLevel::Warning)->withCategory(LogChannel::SUBTITLE_INVENTORY);
        }
        if ($stat === false || $stat['type'] !== 'file') {
            return Result::fileNotFoundFailure('No file at ' . LogText::path($path) . '.', LogLevel::Warning)->withCategory(LogChannel::SUBTITLE_INVENTORY);
        }

        return Result::successWithObject(new SourceFingerprint($stat['size'], $stat['mtime']), 'Fingerprint read.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_INVENTORY);
    }
}
