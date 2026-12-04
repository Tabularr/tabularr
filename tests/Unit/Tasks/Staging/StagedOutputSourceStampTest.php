<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use PHPUnit\Framework\TestCase;

/**
 * Where the original's mount numbers no files that last, Accept Staged Output tells the original
 * from another file of the same size and modified time by its edge hash, which the entries that
 * replace it keep in the stored row.
 */
final class StagedOutputSourceStampTest extends TestCase
{
    private const string EDGES = "\x01\x02\x03\x04\x05\x06\x07\x08";

    public function testAnotherFileOfTheSameSizeAndTimeDoesNotPassForTheOriginal(): void
    {
        $output = self::staged([self::replacement()->withOriginalEdges(bin2hex(self::EDGES))]);

        self::assertTrue($output->sourceStamp()->matches(new FileStamp(1000, 1700000000, null, self::EDGES)));
        self::assertFalse($output->sourceStamp()->matches(new FileStamp(1000, 1700000000, null, "\x09\x09\x09\x09\x09\x09\x09\x09")));
    }

    public function testTheEdgesSurviveTheStoredRow(): void
    {
        $stored = StagedOutput::filesToJson([self::replacement()->withOriginalEdges(bin2hex(self::EDGES))]);
        self::assertNotNull($stored);

        $output = self::staged(StagedOutput::filesFromJson($stored, $problem));

        self::assertNull($problem);
        self::assertSame(self::EDGES, $output->sourceStamp()->edges);
    }

    /** A part's own stamp and an entry that does not replace the original are not the original's edges. */
    public function testOnlyAnEntryThatReplacesTheOriginalCarriesItsEdges(): void
    {
        $part = new StagedFile('/m/a.part2.mkv', '/trash/a.part2.mkv', StagedFileRole::ReplacedPart, sourceSize: 5, sourceMtime: 6, sourceEdges: bin2hex(self::EDGES));
        $beside = (new StagedFile('/m/.tmp/a.en.srt', '/m/a.en.srt', StagedFileRole::Archive))->withOriginalEdges(bin2hex(self::EDGES));

        self::assertNull(self::staged([$part, $beside])->sourceStamp()->edges);
        self::assertSame(bin2hex(self::EDGES), $part->withOriginalEdges('ff')->sourceEdges);
    }

    /** With no edges recorded, as on a mount whose numbers last, the size and time decide alone. */
    public function testAnOutputWithNoEdgesComparesTheSizeAndTime(): void
    {
        $output = self::staged([self::replacement()]);

        self::assertTrue($output->sourceStamp()->matches(new FileStamp(1000, 1700000000, null, self::EDGES)));
        self::assertFalse($output->sourceStamp()->matches(new FileStamp(1001, 1700000000)));
    }

    private static function replacement(): StagedFile
    {
        return new StagedFile('/m/.tmp/a.mkv', '/m/a.mkv', StagedFileRole::Replacement);
    }

    /** @param list<StagedFile> $files */
    private static function staged(array $files): StagedOutput
    {
        return new StagedOutput(1, 2, 'task', 3, '/m/a.mkv', 1000, 1700000000, $files, 0, '2026-12-03 00:00:00');
    }
}
