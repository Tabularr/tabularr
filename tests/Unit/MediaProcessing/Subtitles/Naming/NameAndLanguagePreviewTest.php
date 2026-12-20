<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Naming\NameAndLanguagePreview;
use App\MediaProcessing\Subtitles\Naming\SubtitleDroppedProperty;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNameChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleSourceBuilder;

final class NameAndLanguagePreviewTest extends TestCase
{
    private const string FOLDER = '/tv/Harbor Lights/Season 01';
    private const string STEM = self::FOLDER . '/Harbor Lights - S01E07 - Undertow';

    public function testARenameShowsTheNameBeforeAndAfter(): void
    {
        $english = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');

        $outcome = $this->preview([[$english, new SubtitleNameChange(sdh: SubtitleFlagChoice::On)]], [$english])[$english->key()];

        self::assertTrue($outcome->isExternal());
        self::assertSame('Harbor Lights - S01E07 - Undertow.en.srt', $outcome->nameNow);
        self::assertSame('Harbor Lights - S01E07 - Undertow.en.sdh.srt', $outcome->nameAfter);
        self::assertTrue($outcome->modified);
        self::assertFalse($outcome->taken);
        self::assertTrue($outcome->writes());
    }

    public function testANameAnotherSubtitleHoldsIsTakenAndKeepBothFindsAFreeCounter(): void
    {
        $english = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');
        $release = SubtitleSourceBuilder::external(7, self::FOLDER . '/Harbor.Lights.S01E07.eng.srt', 'en', MatchEvidenceKind::SeasonEpisode);
        $counted = SubtitleSourceBuilder::external(7, self::STEM . '.1.en.srt');

        $outcomes = $this->preview([[$release, new SubtitleNameChange()]], [$english, $release, $counted]);

        $outcome = $outcomes[$release->key()];
        self::assertSame('Harbor Lights - S01E07 - Undertow.en.srt', $outcome->nameAfter);
        self::assertTrue($outcome->taken);
        self::assertSame('Harbor Lights - S01E07 - Undertow.2.en.srt', $outcome->keepBothName, 'The .1 name is listed too.');
        self::assertFalse($outcome->writes(), 'Skip is the choice until the user makes another.');
    }

    public function testTwoSubtitlesNeverRenameOntoOneName(): void
    {
        $first = SubtitleSourceBuilder::external(7, self::FOLDER . '/a.eng.srt', 'en', MatchEvidenceKind::SeasonEpisode);
        $second = SubtitleSourceBuilder::external(7, self::FOLDER . '/b.eng.srt', 'en', MatchEvidenceKind::SeasonEpisode);

        $outcomes = $this->preview([
            [$first, new SubtitleNameChange()],
            [$second, new SubtitleNameChange(onConflict: SubtitleNameConflict::KeepBoth)],
        ], [$first, $second]);

        self::assertFalse($outcomes[$first->key()]->taken);
        self::assertTrue($outcomes[$second->key()]->taken, 'The first subtitle claims the name.');
        self::assertSame('Harbor Lights - S01E07 - Undertow.1.en.srt', $outcomes[$second->key()]->keepBothName);
        self::assertTrue($outcomes[$second->key()]->writes());
    }

    public function testANameThatChangesOnlyInCaseIsAChangeTheSubtitleItselfDoesNotTake(): void
    {
        $upper = SubtitleSourceBuilder::external(7, self::STEM . '.EN.srt');

        $outcome = $this->preview([[$upper, new SubtitleNameChange()]], [$upper])[$upper->key()];

        self::assertSame('Harbor Lights - S01E07 - Undertow.en.srt', $outcome->nameAfter);
        self::assertTrue($outcome->modified, 'The rename task renames a case-only change.');
        self::assertFalse($outcome->taken, "The subtitle's own name does not hold its new name.");
        self::assertTrue($outcome->writes());
    }

    public function testACaseVariantSiblingTakesTheName(): void
    {
        $upper = SubtitleSourceBuilder::external(7, self::STEM . '.EN.srt');
        $lower = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');

        $outcome = $this->preview([[$upper, new SubtitleNameChange(onConflict: SubtitleNameConflict::KeepBoth)]], [$upper, $lower])[$upper->key()];

        self::assertTrue($outcome->taken, 'A case-sensitive disk holds both names.');
        self::assertSame('Harbor Lights - S01E07 - Undertow.1.en.srt', $outcome->keepBothName);
    }

    public function testKeepBothSkipsACounterOnlyACaseVariantSiblingHolds(): void
    {
        $upper = SubtitleSourceBuilder::external(7, self::STEM . '.EN.srt');
        $lower = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');
        $counted = SubtitleSourceBuilder::external(7, self::STEM . '.1.EN.srt');

        $outcome = $this->preview([[$upper, new SubtitleNameChange(onConflict: SubtitleNameConflict::KeepBoth)]], [$upper, $lower, $counted])[$upper->key()];

        self::assertSame('Harbor Lights - S01E07 - Undertow.2.en.srt', $outcome->keepBothName);
    }

    public function testAnUnchangedNameIsNoChange(): void
    {
        $english = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');

        $outcome = $this->preview([[$english, new SubtitleNameChange()]], [$english])[$english->key()];

        self::assertFalse($outcome->modified);
        self::assertFalse($outcome->taken);
    }

    public function testATrackTakesALanguageAndMarksAndCountsAsAChange(): void
    {
        $track = SubtitleSourceBuilder::embedded(7, self::STEM . '.mkv');

        $outcome = $this->preview([[$track, new SubtitleNameChange(language: 'fr', role: SubtitleRoleChoice::Default)]], [$track])[$track->key()];

        self::assertFalse($outcome->isExternal());
        self::assertSame('en', $outcome->now->languageCode);
        self::assertSame('fr', $outcome->after->languageCode);
        self::assertTrue($outcome->after->default);
        self::assertFalse($outcome->after->forced);
        self::assertTrue($outcome->modified);
        self::assertSame([], $outcome->dropped);
    }

    public function testSdhOnATrackWhoseTitleAloneSaysSdhSetsTheFlag(): void
    {
        $titled = SubtitleSourceBuilder::embedded(7, self::STEM . '.mkv', title: 'English SDH', hearingImpaired: true);
        $flagged = SubtitleSourceBuilder::embedded(7, self::STEM . '.mkv', uniqueId: '222', streamOrder: 3, hearingImpairedFlag: true);

        $outcomes = $this->preview([
            [$titled, new SubtitleNameChange(sdh: SubtitleFlagChoice::On)],
            [$flagged, new SubtitleNameChange(sdh: SubtitleFlagChoice::On)],
        ], [$titled, $flagged]);

        self::assertTrue($outcomes[$titled->key()]->modified);
        self::assertTrue($outcomes[$titled->key()]->after->hearingImpairedFlag);
        self::assertFalse($outcomes[$flagged->key()]->modified, 'A flag the file already has is no change.');
    }

    public function testATrackTakesEveryFlagAndATitle(): void
    {
        $track = SubtitleSourceBuilder::embedded(7, self::STEM . '.mkv', forced: true);

        $outcome = $this->preview([[$track, new SubtitleNameChange(
            role: SubtitleRoleChoice::None,
            ad: SubtitleFlagChoice::On,
            commentary: SubtitleFlagChoice::On,
            original: SubtitleFlagChoice::On,
            title: 'Director commentary',
        )]], [$track])[$track->key()];

        $after = $outcome->after;
        self::assertSame([false, false, true, true, true, 'Director commentary'], [$after->forced, $after->default, $after->visualImpaired, $after->commentary, $after->original, $after->title]);
        self::assertSame('English', $outcome->now->title);
        self::assertTrue($outcome->modified);
        self::assertSame([], $outcome->dropped, 'A Matroska track holds every flag.');
    }

    public function testAnMp4TrackDropsTheOriginalFlag(): void
    {
        $track = SubtitleSourceBuilder::embedded(7, self::STEM . '.mp4');

        $outcome = $this->preview([[$track, new SubtitleNameChange(sdh: SubtitleFlagChoice::On, original: SubtitleFlagChoice::On)]], [$track])[$track->key()];

        self::assertSame([SubtitleDroppedProperty::Original], $outcome->dropped);
    }

    public function testAFileDropsWhatItsNameCannotHold(): void
    {
        $english = SubtitleSourceBuilder::external(7, self::STEM . '.en.srt');

        $outcome = $this->preview([[$english, new SubtitleNameChange(
            ad: SubtitleFlagChoice::On,
            commentary: SubtitleFlagChoice::On,
            original: SubtitleFlagChoice::On,
            title: 'English',
            fileName: SubtitleFileNameChoice::Keep,
        )]], [$english])[$english->key()];

        self::assertSame(
            [SubtitleDroppedProperty::Commentary, SubtitleDroppedProperty::VisualImpaired, SubtitleDroppedProperty::Original, SubtitleDroppedProperty::Title],
            $outcome->dropped,
        );
        self::assertSame('Harbor Lights - S01E07 - Undertow.en.srt', $outcome->nameAfter, 'A name never gains a commentary tag.');
        self::assertFalse($outcome->modified);
        self::assertTrue($outcome->after->commentary, 'The row shows what the user asked for.');
    }

    public function testKeepingEverythingOnATrackIsNoChange(): void
    {
        $track = SubtitleSourceBuilder::embedded(7, self::STEM . '.mkv');

        self::assertFalse($this->preview([[$track, new SubtitleNameChange()]], [$track])[$track->key()]->modified);
    }

    /**
     * @param list<array{SubtitleSource, SubtitleNameChange}> $items
     * @param list<SubtitleSource> $listed every subtitle of the video
     * @return array<string, \App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome>
     */
    private function preview(array $items, array $listed): array
    {
        $video = new VideoSubtitles(7, self::STEM . '.mkv', 'Harbor Lights', [[1, 7]], 'Undertow', 3000.0, new SourceFingerprint(1, 1), $listed);

        return (new NameAndLanguagePreview(new SubtitleFileNamer(new SubtitleNameParser(new LanguageUtils()))))
            ->preview($items, new SubtitleInventory([$video], [], [], false));
    }
}
