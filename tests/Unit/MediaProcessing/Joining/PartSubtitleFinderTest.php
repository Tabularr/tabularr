<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\MediaProcessing\Joining\PartSubtitleFinder;
use App\MediaProcessing\Joining\PartSubtitleProblem;
use App\MediaProcessing\Joining\PartSubtitleSet;
use PHPUnit\Framework\TestCase;

/** Text subtitles every part has are joined, and any other set leaves the parts whole. */
final class PartSubtitleFinderTest extends TestCase
{
    public function testOnePerPartIsGroupedBySuffix(): void
    {
        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd1.en.srt', 'M - cd2.en.srt', 'M - cd1.fr.forced.ass', 'M - cd2.FR.forced.ass', 'M - cd1.nfo', 'N.en.srt']);

        self::assertNull($set->problem);
        self::assertSame([
            '.en.srt'        => ['/m/M - cd1.en.srt', '/m/M - cd2.en.srt'],
            '.fr.forced.ass' => ['/m/M - cd1.fr.forced.ass', '/m/M - cd2.FR.forced.ass'],
        ], $set->pathsBySuffix);
        self::assertSame(['/m/M - cd1.en.srt', '/m/M - cd2.en.srt', '/m/M - cd1.fr.forced.ass', '/m/M - cd2.FR.forced.ass'], $set->paths());
    }

    public function testNoSubtitlesIsAnEmptySet(): void
    {
        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd1.nfo']);

        self::assertNull($set->problem);
        self::assertSame([], $set->paths());
    }

    public function testImagesLeaveThePartsWhole(): void
    {
        foreach (['M - cd1.idx', 'M - cd1.sub', 'M - cd2.en.sup', 'M - cd2.pgs'] as $name) {
            $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', $name]);
            self::assertSame([PartSubtitleProblem::Images, $name], [$set->problem, $set->fileName]);
        }
    }

    /** The joined file would take over part 1's audio, which says nothing of part 2. */
    public function testAnAudioFileOfOnePartLeavesThePartsWhole(): void
    {
        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd2.en.ac3']);

        self::assertSame([PartSubtitleProblem::ExternalAudio, 'M - cd2.en.ac3'], [$set->problem, $set->fileName]);
    }

    public function testAFormatTheAppCannotMoveLeavesThePartsWhole(): void
    {
        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd1.smi', 'M - cd2.smi']);

        self::assertSame([PartSubtitleProblem::UnknownFormat, 'M - cd1.smi'], [$set->problem, $set->fileName]);
    }

    /** It reads the same whichever part has the file. */
    public function testASubtitleOnlySomePartsHaveLeavesThePartsWhole(): void
    {
        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd1.en.srt']);
        self::assertSame([PartSubtitleProblem::MissingFromPart, 'M - cd1.en.srt', 2], [$set->problem, $set->fileName, $set->part]);

        $set = self::find(['M - cd1.mkv', 'M - cd2.mkv', 'M - cd2.en.srt']);
        self::assertSame([PartSubtitleProblem::MissingFromPart, 'M - cd2.en.srt', 1], [$set->problem, $set->fileName, $set->part]);
    }

    /** @param list<string> $names */
    private static function find(array $names): PartSubtitleSet
    {
        return PartSubtitleFinder::find(['/m/M - cd1.mkv', '/m/M - cd2.mkv'], $names);
    }
}
