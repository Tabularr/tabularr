<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Extraction;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Extraction\TrackExtractionSelection;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\TestCase;

/** Checks language and codec catalog choices, track roles, cover art and non-Matroska identities. */
final class TrackExtractionSelectionTest extends TestCase
{
    private function selection(): TrackExtractionSelection
    {
        $languages = new LanguageUtils();
        return new TrackExtractionSelection(new LanguageMatcher($languages), $languages, new TrackRoleDetector(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils()));
    }

    private function track(int $id, string $language = 'en', string $format = 'AAC', StreamKind $kind = StreamKind::Audio, bool $descriptive = false): TrackSnapshot
    {
        return new TrackSnapshot(null, $kind, $id, $id, $language, $language, '', $format, 2, '', '', ['visual_impaired' => $descriptive ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse]);
    }

    public function testLanguagesUsePrimaryTagsAndCodecSuggestionsUseEncoderNames(): void
    {
        $tracks = [$this->track(0, 'en-US', 'E-AC-3'), $this->track(1, 'ja', 'Opus'), $this->track(2, 'und')];
        $snapshot = new TrackFileSnapshot(1, 'Movie.mkv', 'mkv', '', $tracks);
        self::assertSame([$tracks[0]], $this->selection()->select($snapshot, false, ['eng'], ['eac3'], false));
        self::assertSame([$tracks[1]], $this->selection()->select($snapshot, false, [], ['libopus'], false));
        self::assertSame([$tracks[2]], $this->selection()->select($snapshot, false, ['und'], [], false));
    }

    public function testDescriptiveAudioIsExcludedUnlessRequested(): void
    {
        $track = $this->track(0, descriptive: true);
        $snapshot = new TrackFileSnapshot(1, 'Movie.mkv', 'mkv', '', [$track]);
        self::assertSame([], $this->selection()->select($snapshot, false, [], [], false));
        self::assertSame([$track], $this->selection()->select($snapshot, false, [], [], true));
    }

    public function testNoCommentaryPreservesTheExistingCommentaryOptionSelection(): void
    {
        $regular = $this->track(0);
        $commentary = new TrackSnapshot(null, StreamKind::Audio, 3, 1, 'en', 'en', 'Director commentary', 'AAC', 2, '', '', []);
        $description = $this->track(2, descriptive: true);
        $file = new TrackFileSnapshot(1, 'Movie.mkv', 'mkv', '', [$regular, $commentary, $description]);
        self::assertSame([$regular], $this->selection()->select($file, false, [], [], false));
        self::assertSame([$regular], $this->selection()->select($file, false, [], [], false, new \App\Tasks\TrackSelection\TrackSelectionRule(excludedRoles: ['commentary'])));
        self::assertSame([$regular, $description], $this->selection()->select($file, false, [], [], true, new \App\Tasks\TrackSelection\TrackSelectionRule(excludedRoles: ['commentary'])));
    }

    public function testACommentaryLeftOutNamesTheOptionAsThePanelLabelsIt(): void
    {
        $commentary = new TrackSnapshot(null, StreamKind::Audio, 3, 1, 'en', 'en', 'Director commentary', 'AAC', 2, '', '', []);

        self::assertSame('Extract Commentary Tracks is off', $this->selection()->decision($commentary, 1, [], [], false, new \App\Tasks\TrackSelection\TrackSelectionRule())->reason);
    }

    public function testPositionCountsAudioBeforeLanguageAndCodecFiltering(): void
    {
        $tracks = [$this->track(0, 'fr', 'AAC'), $this->track(1, 'en', 'Opus'), $this->track(2, 'en', 'AAC')];
        $file = new TrackFileSnapshot(1, 'Movie.mkv', 'mkv', '', $tracks);
        self::assertSame([$tracks[1]], $this->selection()->select($file, false, ['en'], [], false, new \App\Tasks\TrackSelection\TrackSelectionRule(positions: ['2'])));
        self::assertSame([], $this->selection()->select($file, false, ['en'], ['AAC'], false, new \App\Tasks\TrackSelection\TrackSelectionRule(positions: ['2'])));
        self::assertSame([$tracks[2]], $this->selection()->select($file, false, [], [], false, new \App\Tasks\TrackSelection\TrackSelectionRule(positions: ['last'])));
    }

    public function testVideoExcludesEverySupportedCoverArtFormat(): void
    {
        $tracks = array_map(fn(string $format): TrackSnapshot => $this->track(0, format: $format, kind: StreamKind::Video), ['JPEG', 'PNG', 'MJPEG', 'AVC']);
        $snapshot = new TrackFileSnapshot(1, 'Movie.mp4', 'mp4', '', $tracks);
        self::assertSame([$tracks[3]], $this->selection()->select($snapshot, true, [], [], false));
    }

    public function testVideoExcludesNativeMatroskaMjpegAndKeepsQuickTimeVideo(): void
    {
        $tracks = array_map(fn(string $format): TrackSnapshot => $this->track(0, format: $format, kind: StreamKind::Video), ['V_MJPEG', 'V_QUICKTIME', 'HEVC']);
        $snapshot = new TrackFileSnapshot(1, 'Movie.mkv', 'mkv', '', $tracks);
        self::assertSame([$tracks[1], $tracks[2]], $this->selection()->select($snapshot, true, [], [], false));
    }

    public function testMp4MapsThePositionWithinAKindAndRefusesChangedTrackCount(): void
    {
        $track = $this->track(7);
        $snapshot = new TrackFileSnapshot(1, 'Movie.mp4', 'mp4', '', [$this->track(0, format: 'AVC', kind: StreamKind::Video), $track]);
        $probe = ['tracks' => [['id' => 22, 'type' => 'audio', 'codec' => 'AAC', 'properties' => ['language' => 'eng']]]];
        $confirmed = $this->selection()->confirm($snapshot, [$track], new MediaInfoRecord(), $probe);
        self::assertTrue($confirmed->isSuccess());
        self::assertSame(22, $confirmed->getValue()[0]->id);
        self::assertSame('AAC', $confirmed->getValue()[0]->codecName);
        $probe['tracks'][] = $probe['tracks'][0];
        self::assertTrue($this->selection()->confirm($snapshot, [$track], new MediaInfoRecord(), $probe)->isFailure());
    }
}
