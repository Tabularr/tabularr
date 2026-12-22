<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackSelection;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The note each subtitle of a file gets in its report, which Staged Files, the task monitor, and
 * the run's log show: it says in plain words which subtitle Tabularr picked and why.
 */
final class SubtitleTrackSelectionFactoryTest extends TestCase
{
    /** @param array<string, mixed> $options */
    private function factory(array $options = []): SubtitleTrackSelectionFactory
    {
        $run = new TaskRunOptions();
        $run->initialize($options);

        return new SubtitleTrackSelectionFactory($run, new TrackSelector(new TrackRoleDetector(), new LanguageMatcher(new LanguageUtils()), new LanguageUtils()));
    }

    private static function track(int $id, string $language, string $extension, bool $forced = false, bool $sdh = false): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setLanguage($language);
        $track->setExtension($extension);
        $track->setForced($forced);
        $track->setHearingImpaired($sdh);

        return $track;
    }

    /**
     * @param list<string> $languages
     * @param list<string> $formats
     * @return list<string>
     */
    private static function notes(SubtitleTrackCollection $tracks, SubtitleTrackSelectionFactory $factory, ?PlannedTracks $planned = null, array $languages = [], array $formats = []): array
    {
        return array_map(static fn(FileReportDetail $detail): string => $detail->text, $factory->select($tracks, $planned, $languages, $formats)->details);
    }

    /** Convert ASS Subtitles to SRT Tracks with cleaning on, as a staged file of that task runs it with its defaults. */
    public function testThePickedSubtitleIsNamedWithItsLanguageAndFormatAndTheRunsScope(): void
    {
        $tracks = new SubtitleTrackCollection([self::track(2, 'en', 'ass'), self::track(3, 'fr', 'ass'), self::track(4, 'en', 'sup')]);

        self::assertSame([
            'Tabularr picked subtitle 1 (English, ASS), because the run works on English tracks in ASS or SRT.',
            'Tabularr did not pick subtitle 2 (French, ASS), because the run works only on English tracks.',
            'Tabularr did not pick subtitle 3 (English, SUP), because the run works only on ASS or SRT tracks.',
        ], self::notes($tracks, $this->factory(), null, ['en'], ['ass', 'srt']));
    }

    /** @return iterable<string, array{array<string, mixed>, SubtitleTrack, string}> */
    public static function tracksOptions(): iterable
    {
        yield 'no option' => [[], self::track(2, 'en', 'srt'), 'Tabularr picked subtitle 1 (English, SRT), because no option of the run leaves it out.'];
        yield 'no language' => [[], self::track(2, '', 'srt'), 'Tabularr picked subtitle 1 (no language, SRT), because no option of the run leaves it out.'];
        yield 'position picked' => [['track_positions' => ['1']], self::track(2, 'en', 'srt'), 'Tabularr picked subtitle 1 (English, SRT), because it is at position 1, which Required Track Positions names.'];
        yield 'last position picked' => [['track_positions' => ['2', 'last']], self::track(2, 'en', 'srt'), 'Tabularr picked subtitle 1 (English, SRT), because it is at the last position, which Required Track Positions names.'];
        yield 'position missed' => [['track_positions' => ['2']], self::track(2, 'en', 'srt'), 'Tabularr did not pick subtitle 1 (English, SRT), because it is not at position 2, which Required Track Positions names.'];
        yield 'role picked' => [['track_roles' => ['sdh', 'forced']], self::track(2, 'en', 'srt', sdh: true), NameMark::fromStars('Tabularr picked subtitle 1 (English, SRT), because it is an SDH track, which *Required Track Roles* asks for.')];
        yield 'role missed' => [['track_roles' => ['sdh', 'forced']], self::track(2, 'en', 'srt'), NameMark::fromStars('Tabularr did not pick subtitle 1 (English, SRT), because it is not an SDH track or a forced track, which *Required Track Roles* asks for.')];
        yield 'excluded role kept out' => [['excluded_track_roles' => ['forced']], self::track(2, 'en', 'srt', forced: true), NameMark::fromStars('Tabularr did not pick subtitle 1 (English, SRT), because it is a forced track, which *Excluded Track Roles* leaves out.')];
        yield 'excluded role passed' => [['excluded_track_roles' => ['forced', 'commentary']], self::track(2, 'en', 'srt'), NameMark::fromStars('Tabularr picked subtitle 1 (English, SRT), because it is not a forced track or a commentary track, which *Excluded Track Roles* leaves out.')];
        yield 'unknown role' => [['track_roles' => ['sdhh']], self::track(2, 'en', 'srt'), 'Tabularr did not pick subtitle 1 (English, SRT), because Tabularr does not know the track role sdhh.'];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('tracksOptions')]
    public function testTheTracksOptionsAreNamedWithWhatTheyAskFor(array $options, SubtitleTrack $track, string $note): void
    {
        self::assertSame([$note], self::notes(new SubtitleTrackCollection([$track]), $this->factory($options)));
    }

    public function testEveryCheckThatPickedTheSubtitleIsNamed(): void
    {
        $note = self::notes(new SubtitleTrackCollection([self::track(2, 'en', 'ass')]), $this->factory(['track_positions' => ['1']]), null, ['en', 'ja'], ['ass']);

        self::assertSame(['Tabularr picked subtitle 1 (English, ASS), because the run works on English or Japanese tracks in ASS and it is at position 1, which Required Track Positions names.'], $note);
    }

    /**
     * Convert VTT Subtitles to SRT Tracks with Clean Subtitles After Conversion on picks the VTT track to
     * convert and the SRT and ASS tracks only to clean beside that conversion, and says which is
     * which.
     */
    public function testATrackPickedOnlyToCleanSaysItIsCleanedBesideTheConversion(): void
    {
        $tracks = new SubtitleTrackCollection([self::track(1, 'en', 'vtt'), self::track(2, 'en', 'srt'), self::track(3, 'fr', 'ass')]);
        $selection = $this->factory()->select($tracks, null, ['en'], ['vtt'], cleanFormats: ['srt', 'ass'], cleanOption: 'Clean Subtitles After Conversion');

        self::assertSame([
            'Tabularr picked subtitle 1 (English, VTT), because the run works on English tracks in VTT.',
            'Tabularr picked subtitle 2 (English, SRT) to clean beside the conversion, because Clean Subtitles After Conversion is on and the run works on English tracks.',
            'Tabularr did not pick subtitle 3 (French, ASS), because the run works only on English tracks.',
        ], array_map(static fn(FileReportDetail $detail): string => $detail->text, $selection->details));
    }

    /** With nothing to convert, a track picked only to clean says Tabularr did not pick it, and why. */
    public function testATrackPickedOnlyToCleanIsNotPickedWhenNothingIsConverted(): void
    {
        $tracks = new SubtitleTrackCollection([self::track(2, 'en', 'srt'), self::track(3, 'en', 'pgs')]);
        $factory = $this->factory();
        $selection = $factory->withoutConversion(
            $factory->select($tracks, null, ['en'], ['vtt'], cleanFormats: ['srt', 'ass'], cleanOption: 'Clean Subtitles After Conversion'),
            'the video has no English VTT subtitle to convert',
        );

        self::assertSame([
            'Tabularr did not pick subtitle 1 (English, SRT), because the video has no English VTT subtitle to convert, and Tabularr cleans the other subtitles only beside a conversion.',
            'Tabularr did not pick subtitle 2 (English, PGS), because the run works only on VTT, SRT, or ASS tracks.',
        ], array_map(static fn(FileReportDetail $detail): string => $detail->text, $selection->details));
    }

    public function testAPlanForTheVideoIsNamedAsTheReason(): void
    {
        $tracks = new SubtitleTrackCollection([self::track(2, 'en', 'srt'), self::track(5, 'en', 'ass')]);

        self::assertSame([
            NameMark::fromStars('Tabularr picked subtitle 1 (English, SRT), because the plan *Edit Subtitles* made for this video includes it.'),
            NameMark::fromStars('Tabularr did not pick subtitle 2 (English, ASS), because the plan *Edit Subtitles* made for this video leaves it out.'),
        ], self::notes($tracks, $this->factory(), new PlannedTracks([2 => []])));
    }
}
