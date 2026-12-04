<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\WrittenSidecar;
use App\Library\Files\WrittenStamp;
use App\Web\Services\Files\WrittenFileReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The task monitor shows the text of a `.plexmatch` or NFO file only at the path its run recorded,
 * and refuses any other recorded path, a link, a folder, a missing file, and a file too large to
 * be one the run wrote.
 */
final class WrittenFileReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('written-file');
    }

    public function testTheRecordedFileIsShownAsItIsNow(): void
    {
        file_put_contents($this->dir . '/tvshow.nfo', "<tvshow>\n  <title>A</title>\n</tvshow>\n");
        touch($this->dir . '/tvshow.nfo', time() - 3600);

        $read = $this->reader(new WrittenSidecar('tvshow.nfo', $this->dir . '/tvshow.nfo', DbClock::fromTimestamp(time() - 3600)))->read(6, 71);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['tvshow.nfo', "<tvshow>\n  <title>A</title>\n</tvshow>\n", false], [$read->getValue()['name'], $read->getValue()['text'], $read->getValue()['changedSince']]);
    }

    public function testAFileChangedAfterTheRunSaysSo(): void
    {
        file_put_contents($this->dir . '/.plexmatch', "tvdbid: 1\n");

        $read = $this->reader(new WrittenSidecar('.plexmatch', $this->dir . '/.plexmatch', DbClock::fromTimestamp(time() - 3600)))->read(6, 71);

        self::assertTrue($read->isSuccess());
        self::assertTrue($read->getValue()['changedSince']);
    }

    /**
     * On a share whose server clock runs ahead of Tabularr's, a file nothing touched has a time
     * after the run's record of the write. The time and size the run read from the file right
     * after it wrote it still match, so the file did not change.
     */
    public function testAFileWhoseTimeAndSizeMatchWhatTheRunReadDidNotChange(): void
    {
        file_put_contents($this->dir . '/tvshow.nfo', "<tvshow/>\n");
        $stamp = WrittenStamp::ofFile($this->dir . '/tvshow.nfo');
        self::assertNotNull($stamp);

        $read = $this->reader(new WrittenSidecar('tvshow.nfo', $this->dir . '/tvshow.nfo', DbClock::fromTimestamp(time() - 65), $stamp))->read(6, 71);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertFalse($read->getValue()['changedSince']);
    }

    /** A file written again within the same second has another size, which says it changed. */
    public function testAFileOfAnotherSizeThanTheRunReadChanged(): void
    {
        file_put_contents($this->dir . '/tvshow.nfo', "<tvshow/>\n");
        $stamp = WrittenStamp::ofFile($this->dir . '/tvshow.nfo');
        self::assertNotNull($stamp);
        file_put_contents($this->dir . '/tvshow.nfo', "<tvshow><title>B</title></tvshow>\n");
        touch($this->dir . '/tvshow.nfo', $stamp->mtime);

        $read = $this->reader(new WrittenSidecar('tvshow.nfo', $this->dir . '/tvshow.nfo', DbClock::now(), $stamp))->read(6, 71);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($read->getValue()['changedSince']);
    }

    /** A file someone saved later has a later time than the run read, whatever the size. */
    public function testAFileSavedLaterThanTheRunReadChanged(): void
    {
        file_put_contents($this->dir . '/.plexmatch', "tvdbid: 1\n");
        $stamp = new WrittenStamp(time() - 3600, (int) filesize($this->dir . '/.plexmatch'));

        $read = $this->reader(new WrittenSidecar('.plexmatch', $this->dir . '/.plexmatch', DbClock::now(), $stamp))->read(6, 71);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($read->getValue()['changedSince']);
    }

    /** Text that is no UTF-8, as an NFO file someone else wrote may be, is shown with its unreadable bytes replaced. */
    public function testTextThatIsNoUtf8IsShownReplaced(): void
    {
        file_put_contents($this->dir . '/movie.nfo', "<title>Caf\xE9</title>");

        $read = $this->reader(new WrittenSidecar('movie.nfo', $this->dir . '/movie.nfo', DbClock::now()))->read(6, 71);

        self::assertTrue($read->isSuccess());
        self::assertTrue(mb_check_encoding($read->getValue()['text'], 'UTF-8'));
        self::assertStringStartsWith('<title>Caf', $read->getValue()['text']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'no event of this run' => ['', 'This run recorded no such file'];
        yield 'a file of another kind' => ['config.json', 'Only a .plexmatch or NFO file a run wrote can be shown here'];
        yield 'a name the event does not give' => ['other.nfo', 'Only a .plexmatch or NFO file a run wrote can be shown here'];
        yield 'a folder' => ['folder.nfo', 'The file is no longer where the run wrote it'];
        yield 'a missing file' => ['gone.nfo', 'The file is no longer where the run wrote it'];
        yield 'a file too large' => ['large.nfo', 'The file is larger than any file this run writes, so it is not shown'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedFiles')]
    public function testOnlyTheRecordedFileOfTheRightKindIsRead(string $name, string $refusal): void
    {
        mkdir($this->dir . '/folder.nfo');
        file_put_contents($this->dir . '/config.json', '{"secret": 1}');
        file_put_contents($this->dir . '/large.nfo', str_repeat('a', WrittenFileReader::MAX_BYTES + 1));
        $recorded = match ($name) {
            '' => null,
            'other.nfo' => new WrittenSidecar('tvshow.nfo', $this->dir . '/other.nfo', DbClock::now()),
            default => new WrittenSidecar($name, $this->dir . '/' . $name, DbClock::now()),
        };

        $read = $this->reader($recorded)->read(6, 71);

        self::assertTrue($read->isFailure());
        self::assertSame($refusal, $read->getMessage());
    }

    /** A row that stands for the file it wrote is read by the row, with the same checks. */
    public function testARowsOwnFileIsReadByTheRow(): void
    {
        file_put_contents($this->dir . '/tvshow.nfo', "<tvshow/>\n");
        file_put_contents($this->dir . '/notes.txt', 'private');
        $rows = self::createStub(\App\Tasks\Execution\History\TaskFileHistoryRepository::class);
        $rows->method('findWrittenRowFile')->willReturnCallback(fn(int $job, int $row): Result => Result::successWithNullableObject(
            match ($row) {
                41 => new WrittenSidecar('tvshow.nfo', $this->dir . '/tvshow.nfo', DbClock::now()),
                42 => new WrittenSidecar('notes.txt', $this->dir . '/notes.txt', DbClock::now()),
                default => null,
            },
            WrittenSidecar::class,
            '',
            LogLevel::Debug,
        ));
        $reader = new WrittenFileReader(self::createStub(MediaFileEventRepository::class), $rows);

        self::assertSame("<tvshow/>\n", $reader->readRow(6, 41)->getValue()['text']);
        self::assertSame('Only a .plexmatch or NFO file a run wrote can be shown here', $reader->readRow(6, 42)->getMessage());
        self::assertSame('This run recorded no such file', $reader->readRow(6, 43)->getMessage());
    }

    public function testALinkIsNotFollowed(): void
    {
        file_put_contents($this->dir . '/target.txt', 'outside');
        if (!@symlink($this->dir . '/target.txt', $this->dir . '/link.nfo')) {
            self::markTestSkipped('This machine cannot make a symbolic link.');
        }

        $read = $this->reader(new WrittenSidecar('link.nfo', $this->dir . '/link.nfo', DbClock::now()))->read(6, 71);

        self::assertTrue($read->isFailure());
        self::assertSame('A link is where the file was written, so it is not shown', $read->getMessage());
    }

    private function reader(?WrittenSidecar $recorded): WrittenFileReader
    {
        $events = $this->createMock(MediaFileEventRepository::class);
        $events->expects($this->once())->method('findWrittenSidecar')->with(71, 6)
            ->willReturn(Result::successWithNullableObject($recorded, WrittenSidecar::class, '', LogLevel::Debug));

        return new WrittenFileReader($events, self::createStub(\App\Tasks\Execution\History\TaskFileHistoryRepository::class));
    }
}
