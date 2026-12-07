<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\WrittenSidecar;
use App\Library\Files\WrittenStamp;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\Tasks\Execution\History\TaskFileHistoryRepository;

/**
 * Reads, for the task monitor, the text of a `.plexmatch` or NFO file that a run wrote, as it is
 * on disk now. It writes nothing.
 *
 * The file is named by the event the run recorded when it wrote the file, or, for a row that
 * stands for no library file, such as Write NFO Files' row of a `tvshow.nfo`, by the row the run
 * marked changed. The event or the row must belong to the run the request names, so a request can
 * open no file whose path the run did not record, and none of another run. The recorded name must still be a `.plexmatch` or an `.nfo`, the
 * only files these runs write, and a link, a folder, or a file larger than {@see MAX_BYTES} is not
 * read, because none of them is a file the run wrote.
 */
class WrittenFileReader
{
    /** The largest file shown, far above any `.plexmatch` or NFO file a run writes. */
    public const int MAX_BYTES = 1_048_576;

    public function __construct(
        private readonly MediaFileEventRepository $events,
        private readonly TaskFileHistoryRepository $rows,
    ) {}

    /**
     * The file the run's event recorded as written beside the row's library file.
     *
     * @return Result<array{name: string, text: string, writtenAt: string, changedSince: bool}>
     */
    public function read(int $jobId, int $eventId): Result
    {
        return $this->show($this->events->findWrittenSidecar($eventId, $jobId));
    }

    /**
     * The file a row of the run stands for, which the run changed.
     *
     * @return Result<array{name: string, text: string, writtenAt: string, changedSince: bool}>
     */
    public function readRow(int $jobId, int $jobFileId): Result
    {
        return $this->show($this->rows->findWrittenRowFile($jobId, $jobFileId));
    }

    /**
     * @param Result<WrittenSidecar|null> $found
     * @return Result<array{name: string, text: string, writtenAt: string, changedSince: bool}>
     */
    private function show(Result $found): Result
    {
        if ($found->isFailure()) {
            return Result::databaseFailure('The run\'s record of the file could not be read')->withCause($found)->withCategory(LogCategory::forClass(self::class));
        }
        $written = $found->getValue();
        if ($written === null) {
            return self::refused('This run recorded no such file');
        }
        $name = PathNormalizer::baseName($written->path);
        if ($name !== $written->name || !self::isWrittenKind($name)) {
            return self::refused('Only a .plexmatch or NFO file a run wrote can be shown here');
        }
        $path = WindowsLongPath::forPhp($written->path);
        clearstatcache(true, $path);
        if (is_link($path)) {
            return self::refused('A link is where the file was written, so it is not shown');
        }
        if (!is_file($path)) {
            return self::refused('The file is no longer where the run wrote it');
        }
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            return self::refused('The file is larger than any file this run writes, so it is not shown');
        }
        $text = @file_get_contents($path, false, null, 0, self::MAX_BYTES);
        if ($text === false) {
            return Result::fileSystemFailure('The file could not be read', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        return Result::successWithArray([
            'name'         => $name,
            'text'         => mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8'),
            'writtenAt'    => $written->createdAt,
            'changedSince' => self::changedSince($written, $written->path),
        ], 'Written file read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the file changed after the run wrote it. A run that read the file's time and size
     * right after the write is compared with those, which needs no two clocks to agree. A record
     * from before runs kept them falls back on the run's own time of the write, which a file
     * server whose clock runs ahead can make look like a change.
     */
    private static function changedSince(WrittenSidecar $written, string $path): bool
    {
        $now = WrittenStamp::ofFile($path);
        if ($now === null) {
            return false;
        }
        if ($written->stamp !== null) {
            return $written->stamp->differsFrom($now);
        }
        $writtenAt = DbClock::parse($written->createdAt);

        return $writtenAt !== null && $now->mtime > $writtenAt + WrittenStamp::TOLERANCE_SECONDS;
    }

    /** Whether the name is one of the files a run of Write Plexmatch Files or Write NFO Files writes. */
    public static function isWrittenKind(string $name): bool
    {
        return $name === PlexmatchText::FILE_NAME || (strlen($name) > 4 && strtolower(substr($name, -4)) === '.nfo');
    }

    /** @return Result<never> */
    private static function refused(string $why): Result
    {
        return Result::invalidArgumentFailure($why, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
