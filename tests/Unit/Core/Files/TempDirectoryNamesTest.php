<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileExtension;
use App\Core\Files\FittedFileName;
use App\Core\Files\NameLengthUnit;
use App\Core\Files\TempDirectoryNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one name, and the segment-wise matching that keeps it from over-reaching.
 *
 * This is the predicate the disk walk, the scan exclusions and the watcher all consult,
 * so a `str_contains()` here would make a user's own `tmp` folder. Or any file whose
 * name merely starts with `.tmp`. Invisible to the library. Both near-misses are
 * pinned below.
 */
final class TempDirectoryNamesTest extends TestCase
{
    /** @return list<array{string, bool}> */
    public static function paths(): array
    {
        return [
            ['/media/Movies/Movie (2020)/.tmp/Movie.a1b2c3d4.mkv', true],
            ['C:\\media\\Movies\\Movie\\.tmp\\Movie.a1b2c3d4.mkv', true],
            ['/media/.tmp', true],
            ['/media/Movies/tmp/Movie.mkv', false],
            ['/media/Movies/.tmpx/Movie.mkv', false],
            ['/media/Movies/x.tmp/Movie.mkv', false],
            ['/media/Movies/Movie.tmp.mkv', false],
            ['/media/Movies/Movie.mkv', false],
        ];
    }

    #[DataProvider('paths')]
    public function testOnlyAWholeSegmentCountsAsTheOutputTempDirectory(string $path, bool $expected): void
    {
        self::assertSame($expected, TempDirectoryNames::isInsideOutputTemp($path));
    }

    public function testTheDirectoryItselfIsRecognizedOnEitherSeparatorAndWithATrailingOne(): void
    {
        self::assertTrue(TempDirectoryNames::isOutputTempDirectory('/media/Movies/.tmp'));
        self::assertTrue(TempDirectoryNames::isOutputTempDirectory('/media/Movies/.tmp/'));
        self::assertTrue(TempDirectoryNames::isOutputTempDirectory('C:\\media\\Movies\\.tmp\\'));
        self::assertFalse(TempDirectoryNames::isOutputTempDirectory('/media/Movies/tmp'));
    }

    /** @return list<array{string, bool}> */
    public static function probePaths(): array
    {
        return [
            ['/media/Series/ANIME/.write-probe-1093034-360c10d5', true],
            ['C:\\media\\Series\\.write-probe-1-deadbeef', true],
            ['/media/Series/.write-probe-folder/Show.mkv', false],
            ['/media/Series/write-probe-1-deadbeef', false],
            ['/media/Series/Show/.write-prob', false],
        ];
    }

    #[DataProvider('probePaths')]
    public function testOnlyTheFinalSegmentIsReadAsAWriteProbe(string $path, bool $expected): void
    {
        self::assertSame($expected, TempDirectoryNames::isWriteProbe($path));
    }

    public function testTheDirectoryIsBuiltBesideTheFolderItBelongsTo(): void
    {
        self::assertSame(
            '/media/Movies/Movie (2020)' . DIRECTORY_SEPARATOR . '.tmp',
            TempDirectoryNames::outputTempDirectoryFor('/media/Movies/Movie (2020)'),
        );
        self::assertSame(
            '/media/Movies' . DIRECTORY_SEPARATOR . '.tmp',
            TempDirectoryNames::outputTempDirectoryFor('/media/Movies/'),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function outputNames(): iterable
    {
        yield 'an output' => ['Heat.a1b2c3d4.mkv', true];
        yield 'one of several' => ['Show.S01E01-E02.a1b2c3d4.part1.mkv', true];
        yield 'a file being copied' => ['Heat (1995).mkv.0000000f', true];
        yield 'an output that waits' => ['.Heat.a1b2c3d4.mkv.tabularr-part', true];
        yield 'a file being copied that waits' => ['.Heat (1995).mkv.0000000f.tabularr-part', true];
        yield 'a date' => ['Home.20230115.mkv', false];
        yield 'a plain name' => ['Heat.mkv', false];
        yield 'capitals' => ['Show.A1B2C3D4.mkv', false];
        yield 'nine characters' => ['Show.a1b2c3d4e.mkv', false];
    }

    #[DataProvider('outputNames')]
    public function testAnOutputIsKnownByItsUniqueSegment(string $name, bool $expected): void
    {
        self::assertSame($expected, TempDirectoryNames::isAppOutputName($name));
    }

    /** @return iterable<string, array{string, bool, bool}> The name, whether it is a staging copy's, and whether it is a set-aside source's. */
    public static function namesAMoveMakes(): iterable
    {
        yield 'a staging copy' => ['Heat (1995).mkv.0000000f', true, false];
        yield 'a staging copy that waits' => ['.Heat (1995).mkv.0000000f.tabularr-part', true, false];
        yield 'an output that waits' => ['.Heat (1995).1a2b3c4d.mkv.tabularr-part', false, false];
        yield 'a set-aside source' => ['Heat (1995).mkv.1a2b3c4d.move-finishing', false, true];
        yield 'an output' => ['Heat (1995).1a2b3c4d.mkv', false, false];
        yield 'a plain name' => ['Heat (1995).mkv', false, false];
        yield 'a date at the end' => ['Home.20230115', false, false];
        yield 'a date before the suffix' => ['Home.20230115.move-finishing', false, false];
        yield 'the suffix alone' => ['Heat.mkv.move-finishing', false, false];
        yield 'the suffix in the middle' => ['Heat.1a2b3c4d.move-finishing.mkv', false, false];
    }

    #[DataProvider('namesAMoveMakes')]
    public function testAStagingCopyAndASetAsideSourceAreKnownByTheirNames(string $name, bool $staging, bool $setAside): void
    {
        self::assertSame($staging, TempDirectoryNames::isStagingCopyName($name));
        self::assertSame($setAside, TempDirectoryNames::isMoveFinishingName($name));
    }

    public function testASetAsideNameGivesBackTheNameItCameFrom(): void
    {
        $aside = TempDirectoryNames::moveFinishingName('Heat (1995).mkv');

        self::assertTrue(TempDirectoryNames::isMoveFinishingName($aside));
        self::assertTrue(TempDirectoryNames::isMoveFinishingNameOf($aside, 'Heat (1995).mkv'));
        self::assertFalse(TempDirectoryNames::isMoveFinishingNameOf($aside, 'Heat (1995).mk'));
        self::assertFalse(TempDirectoryNames::isMoveFinishingNameOf($aside, 'Heat (1996).mkv'));
        self::assertSame('Heat (1995).mkv', TempDirectoryNames::nameBeforeMoveFinishing($aside));
        self::assertNull(TempDirectoryNames::nameBeforeMoveFinishing('Heat (1995).mkv'));
    }

    /** A name past the limit is cut and hashed, so it still pairs with its file and no longer spells it. */
    public function testASetAsideNameThatWasCutStillPairsWithItsFileAndGivesNoNameBack(): void
    {
        // Past the limit on every host: 600 bytes, and 300 UTF-16 units on Windows.
        $long = str_repeat('é', 296) . '.mkv';
        $aside = TempDirectoryNames::moveFinishingName($long);

        self::assertLessThanOrEqual(255, FittedFileName::length($aside, NameLengthUnit::Bytes));
        self::assertTrue(TempDirectoryNames::isMoveFinishingNameOf($aside, $long));
        self::assertFalse(TempDirectoryNames::isMoveFinishingNameOf($aside, str_repeat('é', 296) . '.mp4'));
        self::assertNull(TempDirectoryNames::nameBeforeMoveFinishing($aside));
    }

    /** The longest name that is not cut is 231 bytes, and it gives its whole name back. */
    public function testTheLongestNameThatFitsGivesItsNameBack(): void
    {
        $name = str_repeat('n', 227) . '.mkv';
        $aside = TempDirectoryNames::moveFinishingName($name);

        self::assertSame(255, strlen($aside));
        self::assertSame($name, TempDirectoryNames::nameBeforeMoveFinishing($aside));
    }

    public function testEveryUniqueSegmentIsOneTheNameRuleKnows(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $segment = TempDirectoryNames::uniqueSegment();
            self::assertTrue(TempDirectoryNames::isAppOutputName('Heat.' . $segment . '.mkv'), $segment);
        }
    }

    public function testAScratchFolderIsKnownByItsNameAndNamesItsProcess(): void
    {
        self::assertTrue(TempDirectoryNames::isScratchDirectoryName(TempDirectoryNames::scratchDirectoryName('4711')));
        self::assertSame(4711, TempDirectoryNames::scratchDirectoryProcess('scratch-4711'));
        self::assertSame(4711, TempDirectoryNames::scratchDirectoryProcess('scan-enrich-lanes-4711.6a1b2c3d4e5f6.12345678'));
        self::assertTrue(TempDirectoryNames::isScratchDirectoryName('scratch-0123456789ab'));
        self::assertNull(TempDirectoryNames::scratchDirectoryProcess('scratch-a123456789ab'));
        foreach (['1917', 'scratch-', 'scratch-pad', 'scratch-12 Angry Men', 'scan-enrich-lanes-', 'scan-enrich-lanes-x', 'my scratch-12'] as $name) {
            self::assertFalse(TempDirectoryNames::isScratchDirectoryName($name), $name);
        }
    }

    /**
     * An output name names the files it can be made from only among the names given, so a
     * person's file named the same way names none when no such file is there, and a name that
     * holds the whole file name and more than a segment is no staged copy.
     *
     * @param list<string> $names
     * @param list<string> $expected
     */
    #[DataProvider('outputsAndTheirSources')]
    public function testAnOutputNamesTheFilesItIsMadeFrom(string $candidate, array $names, array $expected): void
    {
        self::assertSame($expected, TempDirectoryNames::sourcesOfAppOutput($candidate, $names));
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function outputsAndTheirSources(): iterable
    {
        yield 'a remux' => ['Movie.a1b2c3d4.mkv', ['Movie.mkv', 'Other.mkv'], ['Movie.mkv']];
        yield 'a conversion' => ['Movie.a1b2c3d4.mp4', ['Movie.mkv'], ['Movie.mkv']];
        yield 'a waiting remux' => ['.Movie.a1b2c3d4.mkv', ['Movie.mkv', 'Other.mkv'], ['Movie.mkv']];
        yield 'a waiting output of a name with an underscore' => ['.-_Movie.a1b2c3d4.mkv', ['_Movie.mkv', 'Movie.mkv'], ['_Movie.mkv']];
        yield 'a waiting output of a name with a dot' => ['..Movie.a1b2c3d4.mkv', ['.Movie.mkv'], ['.Movie.mkv']];
        yield 'a waiting output with no file to be made from' => ['.Show - S01E02.7be41a0c.mp4', ['Show - S01E03.mkv'], []];
        yield 'no file to be made from' => ['Show - S01E02.7be41a0c.mp4', ['Show - S01E03.mkv'], []];
        yield 'no segment' => ['Movie.mkv', ['Movie.mkv'], []];
        yield 'a staged copy' => ['Movie.mkv.a1b2c3d4', ['Movie.mkv'], ['Movie.mkv']];
        yield 'the whole name and more' => ['Movie.mkv.a1b2c3d4.part', ['Movie.mkv'], []];
        yield 'a segment in the file name' => ['Clip.deadbeef.a1b2c3d4.mkv', ['Clip.deadbeef.mkv', 'Clip.mkv'], ['Clip.deadbeef.mkv']];
        yield 'two segments, both ways' => ['Clip.deadbeef.a1b2c3d4', ['Clip.deadbeef', 'Clip.mkv'], ['Clip.deadbeef', 'Clip.mkv']];
        yield 'two segments, an output' => ['Clip.deadbeef.a1b2c3d4', ['Clip.mkv'], ['Clip.mkv']];
        $long = str_repeat('x', 250);
        yield 'cut to fit' => [FittedFileName::fit('', $long, '.a1b2c3d4.mkv'), [$long . '.mkv', str_repeat('x', 249) . '.mkv'], [$long . '.mkv']];
        yield 'a waiting name cut to fit' => [TempDirectoryNames::waitingName($long, '.a1b2c3d4.mkv'), [$long . '.mkv', str_repeat('x', 249) . '.mkv'], [$long . '.mkv']];
        yield 'a staged copy cut to fit' => [FittedFileName::fit('', $long . '.mkv', '.a1b2c3d4'), [$long . '.mkv'], [$long . '.mkv']];
        yield 'an output that waits with its ending' => ['.Movie.a1b2c3d4.mkv.tabularr-part', ['Movie.mkv', 'Other.mkv'], ['Movie.mkv']];
        yield 'a conversion that waits with its ending' => ['.Movie.a1b2c3d4.mp4.tabularr-part', ['Movie.mkv'], ['Movie.mkv']];
        yield 'a staged copy that waits with its ending' => ['.Movie.mkv.a1b2c3d4.tabularr-part', ['Movie.mkv'], ['Movie.mkv']];
        yield 'a staged copy that waits, cut to fit' => [TempDirectoryNames::waitingName($long . '.mkv', '.a1b2c3d4'), [$long . '.mkv', $long . '.mp4'], [$long . '.mkv']];
        yield 'the ending alone' => ['.Movie.mkv.tabularr-part', ['Movie.mkv'], []];
    }

    /** @return iterable<string, array{string, string, string}> The stem, the rest of the name, and the waiting name. */
    public static function waitingNames(): iterable
    {
        yield 'an output' => ['Movie.2020', '.a1b2c3d4.mkv', '.Movie.2020.a1b2c3d4.mkv.tabularr-part'];
        yield 'a name that starts with a dot' => ['.Movie', '.a1b2c3d4.mkv', '..Movie.a1b2c3d4.mkv.tabularr-part'];
        // Samba refuses every name that starts with "._" where its Mac support is on.
        yield 'a name that starts with an underscore' => ['_Movie', '.a1b2c3d4.mkv', '.-_Movie.a1b2c3d4.mkv.tabularr-part'];
        yield 'a staged copy' => ['Movie.mkv', '.a1b2c3d4', '.Movie.mkv.a1b2c3d4.tabularr-part'];
    }

    /**
     * Plex reads each file of a folder that a library scan names, a hidden folder included, and on
     * 2026-12-22 it listed a waiting subtitle file whose name started with a dot. No server reads a file
     * whose name ends in an extension it does not know, so a waiting name ends in one, after the file's
     * own extension.
     */
    #[DataProvider('waitingNames')]
    public function testAWaitingNameStartsWithADotAndEndsInTheWaitingEnding(string $stem, string $rest, string $expected): void
    {
        $name = TempDirectoryNames::waitingName($stem, $rest);

        self::assertSame($expected, $name);
        self::assertTrue(TempDirectoryNames::isWaitingName($name));
        self::assertSame(ltrim(strrchr($rest, '.') ?: '', '.'), FileExtension::of('/media/Movies/.tmp/' . $name));
    }

    /** A file that waits under the name an earlier version gave it is read by its last extension. */
    public function testANameAnEarlierVersionGaveIsReadAsItIs(): void
    {
        self::assertFalse(TempDirectoryNames::isWaitingName('.Movie.a1b2c3d4.mkv'));
        self::assertSame('mkv', FileExtension::of('/media/Movies/.tmp/.Movie.a1b2c3d4.mkv'));
        self::assertSame('/media/Movies/.tmp/.Movie.a1b2c3d4.mkv', TempDirectoryNames::withoutWaitingEnding('/media/Movies/.tmp/.Movie.a1b2c3d4.mkv'));
        self::assertSame('/media/Movies/.tmp/.Movie.a1b2c3d4.mkv.chapters.xml.tabularr-part', TempDirectoryNames::besideWaiting('/media/Movies/.tmp/.Movie.a1b2c3d4.mkv', '.chapters.xml'));
    }

    public function testAWaitingNameNearTheLimitStillFitsAndKeepsItsExtension(): void
    {
        foreach (['n', '_', 'é'] as $letter) {
            $name = TempDirectoryNames::waitingName(str_repeat($letter, 251), '.a1b2c3d4.mkv');

            // The longest endings tools add: FFmpeg's segment list, the joiner's chapters, and a picture.
            foreach (['_segments.csv', '.chapters.xml', '.cover12.jpeg', '.track12.mkv'] as $added) {
                self::assertLessThanOrEqual(255, strlen($name . $added));
            }
            self::assertMatchesRegularExpression('/^\.[^_].*~[0-9a-f]{8}\.a1b2c3d4\.mkv\.tabularr-part$/', $name);
        }
    }

    /** Files wait in this folder while files trade names, and no scan may take one for an episode. */
    public function testTheFolderFilesWaitInIsKnownByItsWholeName(): void
    {
        $folder = TempDirectoryNames::tradingNamesFolder('/media/Show/Season 01', 'a1b2c3d4');
        self::assertSame('/media/Show/Season 01/.a1b2c3d4.trading-names', $folder);

        self::assertTrue(TempDirectoryNames::isInTradingNamesFolder($folder));
        self::assertTrue(TempDirectoryNames::isInTradingNamesFolder($folder . '/Show - S01E01.en.srt'));
        self::assertTrue(TempDirectoryNames::isInTradingNamesFolder('D:\\Show\\.a1b2c3d4.trading-names\\Show - S01E01.mkv'));
        self::assertFalse(TempDirectoryNames::isInTradingNamesFolder('/media/Show/trading-names/Show - S01E01.mkv'), 'A folder of a person.');
        self::assertFalse(TempDirectoryNames::isInTradingNamesFolder('/media/Show/The.a1b2c3d4.trading-names/Show - S01E01.mkv'), 'It starts with a dot.');
    }
}
