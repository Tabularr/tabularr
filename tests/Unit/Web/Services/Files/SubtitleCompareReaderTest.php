<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Services\Files\SubtitleCompareReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Subtitles\SubtitleCompareReaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Reading a replaced subtitle from the trash and its successor from the library. */
final class SubtitleCompareReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BEFORE = "1\n00:00:01,000 --> 00:00:03,000\nl don't think so.\n\n2\n00:00:05,000 --> 00:00:06,000\nSynced by Example\n";
    private const string AFTER = "1\n00:00:01,000 --> 00:00:03,000\nI don't think so.\n";

    public function testAReplacedVersionInTheTrashComparesWithTheLiveFile(): void
    {
        [$reader] = $this->reader(trashed: true);

        $diff = $reader->compareVersions(1, 2);

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        $value = $diff->getValue();
        self::assertInstanceOf(CueDiff::class, $value);
        self::assertSame(['text' => 1, 'removed' => 1], $value->counts);
        self::assertSame([2, 1], [$value->beforeCount, $value->afterCount]);
    }

    public function testATrashCopyThatIsGoneSaysSo(): void
    {
        [$reader, $trashed] = $this->reader(trashed: true);
        unlink($trashed);

        $diff = $reader->compareVersions(1, 2);

        self::assertTrue($diff->isFailure());
        self::assertSame('The Before version is no longer in the trash, so it cannot be compared.', $diff->getMessage());
    }

    public function testOnlySubtitleFormatsAreRead(): void
    {
        self::assertTrue(SubtitleCompareReader::reads('ASS'));
        self::assertTrue(SubtitleCompareReader::reads('.srt'));
        self::assertFalse(SubtitleCompareReader::reads('sup'));
        self::assertFalse(SubtitleCompareReader::reads('mkv'));
    }

    public function testTwoTextsCompareAsTheyWouldOnDisk(): void
    {
        [$reader] = $this->reader(trashed: false);

        $diff = $reader->compareTexts(self::BEFORE, self::AFTER, 'srt');

        self::assertTrue($diff->isSuccess());
        self::assertSame(['text' => 1, 'removed' => 1], $diff->getValue()->counts);
        self::assertTrue($reader->compareTexts('a', 'b', 'sup')->isFailure(), 'An image subtitle cannot be read into cues.');
    }

    /** @return array{SubtitleCompareReader, string} the reader and the trashed copy's path */
    private function reader(bool $trashed): array
    {
        $dir = $this->createTemporaryDirectory('subtitle-compare');
        mkdir($dir . '/library');
        mkdir($dir . '/trash');
        $live = $dir . '/library/Episode.en.srt';
        $copy = $dir . '/trash/Episode.en.ORIGINAL.srt.trashed';
        file_put_contents($live, self::AFTER);
        file_put_contents($copy, self::BEFORE);

        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnMap(FileLookup::map([
            [1, self::file(1, $copy, $trashed ? '2026-11-03 14:02:00' : null, 'srt', $live)],
            [2, self::file(2, null, null, 'srt', $live)],
        ]));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$dir . '/library']));

        return [SubtitleCompareReaderFactory::real($this, $files, $libraries), $copy];
    }

    private static function file(int $id, ?string $trashedPath, ?string $deletedAt, string $extension, string $path = '/library/Episode.en.srt'): MediaFile
    {
        return new MediaFile($id, 42, 1, $path, basename($path), $extension, 10, null, 0, $deletedAt, $deletedAt === null ? null : 'processed', '2026-11-01 10:00:00', trashedPath: $trashedPath);
    }
}
