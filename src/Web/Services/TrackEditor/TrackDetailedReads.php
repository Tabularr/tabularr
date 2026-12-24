<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\Web\Services\Files\CurrentFile;

/**
 * Reads the Detailed MediaInfo of files Edit Tracks lists, when a person presses the button beside a
 * file's notice, and gives the tracks of each as the dialog then shows them.
 *
 * The dialog sends its files a few at a time, so a request ends within seconds and the rows change as
 * their files are read. A file whose read fails, or that no read was started for before
 * {@see LONGEST_SECONDS} had passed, still says `fastRead` in the answer.
 */
class TrackDetailedReads
{
    /** The most files one request reads, which app/track-editor-fast-read sends at a time. */
    public const int FILES_AT_A_TIME = 8;

    /** How long a request reads before it starts no further read. */
    private const float LONGEST_SECONDS = 30.0;

    public function __construct(
        private readonly MediaFileRepository $files,
        private readonly MediaInfoService $mediaInfo,
        private readonly TrackEditorPresenter $presenter,
        private readonly CurrentFile $currentFile,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param list<int> $fileIds The files by the ids the dialog knows them by.
     * @return Result<list<array{mediaFileId: int, fastRead: bool, tracks: list<array<string, mixed>>}>>
     */
    public function read(array $fileIds): Result
    {
        $opened = [];
        $paths = [];
        foreach (array_slice(array_values(array_unique($fileIds)), 0, self::FILES_AT_A_TIME) as $fileId) {
            $now = $this->currentFile->idOf($fileId);
            $opened[$now] = $fileId;
            $file = $this->files->findFileById($now)->log($this->resultHandler, __METHOD__);
            $row = $file->isSuccess() ? $file->getValue() : null;
            if ($row !== null && $row->deletedAt === null && $row->filePath !== '') {
                $paths[$now] = $row->filePath;
            }
        }
        $left = $paths;
        $endsAt = $this->clock->now() + self::LONGEST_SECONDS;
        $ran = $this->mediaInfo->readDetailedFiles(
            static function () use (&$left): array {
                $next = $left;
                $left = [];

                return $next;
            },
            count($paths),
            new SilentShareBudget(),
            function (int $fileId, string $path, Result $read): void {
                if ($read->isFailure()) {
                    $this->logger->info(NameMark::fromStars('*Edit Tracks* could not read the *Detailed MediaInfo* of ') . LogText::path($path) . ': ' . ReaderMessage::of($read), LogCategory::forClass(self::class));
                }
            },
            fn(): bool => $this->clock->now() >= $endsAt,
        )->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return $ran;
        }
        $views = $this->presenter->fileViews(array_keys($paths))->log($this->resultHandler, __METHOD__);
        if ($views->isFailure()) {
            return $views;
        }

        return Result::successWithArray(array_map(static fn(array $view): array => [
            'mediaFileId' => $opened[Cast::toInt($view['mediaFileId'])] ?? Cast::toInt($view['mediaFileId']),
            'fastRead'    => $view['fastRead'],
            'tracks'      => $view['tracks'],
        ], $views->getValue()));
    }
}
