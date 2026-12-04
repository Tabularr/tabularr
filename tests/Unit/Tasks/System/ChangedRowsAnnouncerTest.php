<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\ChangedRows;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Tasks\System\ChangedRowsAnnouncer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** A sync task's changed rows reach open pages as a scan's do, each file once, with the run's job and no status. */
final class ChangedRowsAnnouncerTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private bool $readFails = false;

    /** @var list<string> */
    private array $logged = [];

    /** How many files each title of a large run holds, or 0 for the small fixture. */
    private int $filesPerTitle = 0;

    /** @var list<string> The reads and the announcements in the order they happened. */
    private array $order = [];

    public function testEachLiveFileOfTheChangedRowsIsAnnouncedOnce(): void
    {
        $changes = new ChangedRows();
        $changes->title(31);
        $changes->volume(41);
        $changes->entry(51);
        $changes->file(4);

        $this->announcer()->announce(7, $changes);

        self::assertSame(
            [['replace', 4, '7'], ['replace', 1, '7'], ['replace', 2, '7'], ['replace', 5, '7'], ['replace', 3, '7']],
            array_map(static fn(array $event): array => [$event['action'], $event['media_file_id'], $event['scan_job_id']], $this->sent),
        );
        self::assertArrayNotHasKey('status', $this->sent[0]);
    }

    /**
     * A failed read of the changed title's files is logged, and the files the run named itself
     * are still announced, because they need no read.
     */
    public function testAFailedReadIsLoggedAndTheNamedFilesAreStillAnnounced(): void
    {
        $this->readFails = true;
        $changes = new ChangedRows();
        $changes->title(31);
        $changes->file(4);

        $this->announcer()->announce(7, $changes);

        self::assertSame([4], array_column($this->sent, 'media_file_id'));
        self::assertNotEmpty(array_filter($this->logged, static fn(string $line): bool => str_contains($line, ChangedRows::UNREAD)), implode("
", $this->logged));
    }

    /**
     * A run that changed a whole library is read and announced a page of titles at a time, so it
     * never holds every file id of the library at once, which ran a command line scan out of
     * memory on a large library.
     */
    public function testAWholeLibraryIsReadAndAnnouncedAPageAtATime(): void
    {
        $changes = new ChangedRows();
        $changes->titles(range(1, 1000));
        $this->filesPerTitle = 2;

        $this->announcer()->announce(7, $changes);

        $reads = array_values(array_filter($this->order, static fn(string $step): bool => str_starts_with($step, 'read ')));
        self::assertSame(['read 400', 'read 400', 'read 200'], $reads);
        self::assertLessThan(array_search('read 200', $this->order, true), array_search('announce', $this->order, true), 'the first page is announced before the last one is read');
        self::assertCount(2000, $this->sent);
        self::assertCount(2000, array_unique(Cast::toPositiveIntList(array_column($this->sent, 'media_file_id'))));
    }

    public function testARunThatChangedNothingAnnouncesNothing(): void
    {
        $this->announcer()->announce(7, new ChangedRows());

        self::assertSame([], $this->sent);
    }

    private function announcer(): ChangedRowsAnnouncer
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileIdsByTitleIds')->willReturnCallback(function (array $ids): Result {
            $this->order[] = 'read ' . count($ids);
            if ($this->readFails) {
                return Result::databaseFailure('execute failed (1): integer overflow');
            }
            if ($this->filesPerTitle > 0) {
                $fileIds = [];
                foreach (Cast::toPositiveIntList($ids) as $titleId) {
                    for ($n = 0; $n < $this->filesPerTitle; $n++) {
                        $fileIds[] = $titleId * 10 + $n;
                    }
                }

                return Result::successWithArray($fileIds);
            }

            return Result::successWithArray($ids === [31] ? [1, 2] : []);
        });
        $files->method('findLiveFileIdsByVolumeIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray($ids === [41] ? [2, 5] : []));
        $files->method('findLiveFileIdsByEntryIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray($ids === [51] ? [3, 4] : []));
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishRowMutation')->willReturnCallback(function (RowMutationEvent $event): Result {
            $this->sent[] = $event->toArray();
            if (end($this->order) !== 'announce') {
                $this->order[] = 'announce';
            }

            return Result::success();
        });
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(function (mixed $level, string|array $message): void {
            $this->logged[] = is_string($message) ? $message : (string) json_encode($message);
        });

        return new ChangedRowsAnnouncer($files, new RowUpdatePublisherFactory(new SettableMonotonicClock(), $mercure, $logger, new ResultHandler($logger)), new ResultHandler($logger));
    }
}
