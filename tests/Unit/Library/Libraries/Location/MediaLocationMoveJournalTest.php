<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries\Location;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MediaLocationMoveJournalTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $path;

    /** @var list<array{move_id: string, config: array<string, mixed>}> */
    private array $settled = [];

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('media-location-journal') . '/runtime/' . MediaLocationMoveJournal::FILE_NAME;
    }

    public function testNoRecordMeansNoMoveIsRunning(): void
    {
        self::assertFalse(self::assertSucceeded((new MediaLocationMoveJournal($this->path))->settleInterrupted($this->settle(...))));
        self::assertSame([], $this->settled);
    }

    public function testARecordAnotherHolderKeepsMeansAMoveIsRunning(): void
    {
        $running = new MediaLocationMoveJournal($this->path);
        self::assertSucceeded($running->begin(['libraries' => []], 'move-1'));

        try {
            self::assertTrue(self::assertSucceeded((new MediaLocationMoveJournal($this->path))->settleInterrupted($this->settle(...))));
            $second = (new MediaLocationMoveJournal($this->path))->begin([], 'move-2');
            self::assertTrue($second->isInvalidArgumentFailure());
            self::assertSame('Another media location move is running.', $second->getMessage());
        } finally {
            $running->end();
        }

        self::assertSame([], $this->settled);
        self::assertFileDoesNotExist($this->path);
    }

    public function testARecordAMoveLeftBehindIsSettledOnceAndRemoved(): void
    {
        $this->writeRecord('{"move_id":"move-9","config":{"libraries":[{"id":"music"}],"ratio":1.0}}');
        $journal = new MediaLocationMoveJournal($this->path);

        self::assertFalse(self::assertSucceeded($journal->settleInterrupted($this->settle(...))));
        self::assertFalse(self::assertSucceeded($journal->settleInterrupted($this->settle(...))));

        self::assertSame([['move_id' => 'move-9', 'config' => ['libraries' => [['id' => 'music']], 'ratio' => 1.0]]], $this->settled);
        self::assertFileDoesNotExist($this->path);
    }

    public function testAFailedSettleKeepsTheRecordForTheNextSync(): void
    {
        $this->writeRecord('{"move_id":"move-9","config":{"libraries":[]}}');
        $journal = new MediaLocationMoveJournal($this->path);

        $failed = $journal->settleInterrupted(static fn(array $original, string $moveId): Result => Result::fileSystemFailure('config.json is read-only', LogLevel::Debug));

        self::assertTrue($failed->isFailure());
        self::assertSame('{"move_id":"move-9","config":{"libraries":[]}}', file_get_contents($this->path));
        self::assertFalse(self::assertSucceeded($journal->settleInterrupted($this->settle(...))));
        self::assertSame([['move_id' => 'move-9', 'config' => ['libraries' => []]]], $this->settled);
    }

    public function testARecordCutShortIsDiscardedWithoutSettling(): void
    {
        $this->writeRecord('{"librar');

        self::assertFalse(self::assertSucceeded((new MediaLocationMoveJournal($this->path))->settleInterrupted($this->settle(...))));

        self::assertSame([], $this->settled);
        self::assertFileDoesNotExist($this->path);
    }

    public function testAKeptRecordIsSettledByTheNextSync(): void
    {
        $journal = new MediaLocationMoveJournal($this->path);
        self::assertSucceeded($journal->begin(['libraries' => [['id' => 'music']]], 'move-1'));
        $journal->end(keep: true);

        self::assertFalse(self::assertSucceeded((new MediaLocationMoveJournal($this->path))->settleInterrupted($this->settle(...))));

        self::assertSame([['move_id' => 'move-1', 'config' => ['libraries' => [['id' => 'music']]]]], $this->settled);
    }

    /**
     * @param array<string, mixed> $original
     * @return Result<mixed>
     */
    private function settle(array $original, string $moveId): Result
    {
        $this->settled[] = ['move_id' => $moveId, 'config' => $original];

        return Result::success('settled', LogLevel::Debug);
    }

    private function writeRecord(string $contents): void
    {
        mkdir(dirname($this->path), 0777, true);
        file_put_contents($this->path, $contents);
    }
}
