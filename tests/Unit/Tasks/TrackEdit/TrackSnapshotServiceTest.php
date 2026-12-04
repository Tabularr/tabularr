<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TrackSnapshotServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testSnapshotSortsKindsAndPreservesNormalizedSourceFields(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 8, streamKindOrder: 4, uniqueId: ' v ', language: ' FR ', languageNormalized: ' EN ', title: 'Video', format: 'HEVC')],
            audioTracks: [new MediaInfoAudio(streamOrder: 3, streamKindOrder: 2, uniqueId: ' a ', language: 'DE', languageNormalized: ' JA ', title: 'Audio', format: 'AAC', channelLayout: 'L R', serviceKind: 'O')],
            textTracks: [new MediaInfoText(streamOrder: 5, streamKindOrder: 6, uniqueId: ' s ', language: 'ES', languageNormalized: ' TL ', title: 'Subtitle', format: 'UTF-8', serviceKind: 'HI')],
        );
        $result = $this->service()->fromMediaInfo($record, 1, $this->createTemporaryDirectory('snapshot-fields') . '/missing.mkv', ' MKV ');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $snapshot = $result->getValue();
        self::assertSame('mkv', $snapshot->container);
        self::assertSame([3, 5, 8], array_column($snapshot->tracks, 'streamOrder'));
        self::assertSame([2, 6, 4], array_column($snapshot->tracks, 'streamKindOrder'));
        self::assertSame(['a', 's', 'v'], array_column($snapshot->tracks, 'uid'));
        self::assertSame(['ja', 'tl', 'en'], array_column($snapshot->tracks, 'language'));
        self::assertSame(['DE', 'ES', ' FR '], array_column($snapshot->tracks, 'rawLanguage'));
        self::assertSame(['Audio', 'Subtitle', 'Video'], array_column($snapshot->tracks, 'title'));
        self::assertSame(['AAC', 'UTF-8', 'HEVC'], array_column($snapshot->tracks, 'format'));
        self::assertSame('L R', $snapshot->tracks[0]->channelLayout);
        self::assertSame('O', $snapshot->tracks[0]->serviceKind);
        self::assertSame('HI', $snapshot->tracks[1]->serviceKind);
    }

    public function testNegativeStreamOrderUsesTrackIdAndBlankUidBecomesNull(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(streamOrder: -1, trackId: 7, uniqueId: '  ', language: 'bad!')]);
        $result = $this->service()->fromMediaInfo($record, 1, $this->createTemporaryDirectory('snapshot-fallback') . '/missing.mkv', 'mkv');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(7, $result->getValue()->tracks[0]->streamOrder);
        self::assertNull($result->getValue()->tracks[0]->uid);
        self::assertSame('und', $result->getValue()->tracks[0]->language);
    }

    public function testBuildsCanonicalFlagsAndUidFromStoredMediaInfo(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(
            streamOrder: 0,
            streamKindOrder: 0,
            uniqueId: '9001',
            format: 'AAC',
            language: 'en',
            serviceKind: 'HI VI C O',
            default: true,
            forced: false,
        )]);

        $result = $this->service()->fromMediaInfo($record, 1, '/unmounted/movie.mkv', 'mkv');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $snapshot = $result->getValue();
        self::assertSame([], $snapshot->warnings);
        $track = $snapshot->tracks[0];
        self::assertSame('9001', $track->uid);
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('default'));
        self::assertSame(TrackFlagState::KnownFalse, $track->flag('forced'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('enabled'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('hearing_impaired'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('visual_impaired'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('commentary'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('original'));
    }

    /** @return iterable<string, array{?string, string, TrackFlagState}> */
    public static function absentServiceKinds(): iterable
    {
        yield 'Matroska read by MediaInfo 26.05' => ['26.05', 'mkv', TrackFlagState::KnownFalse];
        yield 'Matroska read by MediaInfo 26.01' => ['26.01', 'mkv', TrackFlagState::Unknown];
        yield 'MP4 read by MediaInfo 23.11' => ['23.11', 'mp4', TrackFlagState::KnownFalse];
        yield 'Matroska read by ffprobe' => ['ffprobe N-123391-g5074d9f06e-20260311', 'mkv', TrackFlagState::Unknown];
        yield 'a record with no version' => [null, 'mkv', TrackFlagState::Unknown];
    }

    #[DataProvider('absentServiceKinds')]
    public function testAbsentServiceKindIsOffOnlyWhenTheRecordReportsTrackFlags(?string $version, string $container, TrackFlagState $expected): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: $version),
            textTracks: [new MediaInfoText(
                streamOrder: 0,
                streamKindOrder: 0,
                format: 'ASS',
                language: 'en',
                serviceKind: null,
                default: false,
                forced: true,
            )],
        );

        $result = $this->service()->fromMediaInfo($record, 1, '/unmounted/movie.' . $container, $container);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $track = $result->getValue()->tracks[0];
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('enabled'));
        self::assertSame(TrackFlagState::KnownTrue, $track->flag('forced'));
        self::assertSame(TrackFlagState::KnownFalse, $track->flag('default'));
        foreach (['hearing_impaired', 'visual_impaired', 'commentary', 'original'] as $flag) {
            self::assertSame($expected, $track->flag($flag), $flag);
        }
    }

    public function testAListedServiceKindIsOnWhateverTheVersion(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.01'),
            audioTracks: [new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, format: 'AC-3', language: 'en', serviceKind: 'C')],
        );

        $track = $this->service()->fromMediaInfo($record, 1, '/unmounted/movie.mkv', 'mkv')->getValue()->tracks[0];

        self::assertSame(TrackFlagState::KnownTrue, $track->flag('commentary'));
        self::assertSame(TrackFlagState::Unknown, $track->flag('hearing_impaired'));
    }

    /**
     * The service kinds MediaInfo 26.05 reported for a Netflix WEB-DL whose `mkvmerge -J`
     * shows the original flag on the Spanish video and audio and the hearing impaired flag
     * on one subtitle track.
     */
    public function testReadsTheMatroskaFlagsMediaInfo2605Reports(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.05'),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, streamKindOrder: 0, format: 'HEVC', language: 'es', misc: ['ServiceKind' => 'O'])],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, format: 'E-AC-3', language: 'es', serviceKind: 'CM / O'),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, format: 'E-AC-3', language: 'en', serviceKind: 'CM'),
            ],
            textTracks: [
                new MediaInfoText(streamOrder: 3, streamKindOrder: 0, format: 'UTF-8', language: 'en', title: 'Dubtitle'),
                new MediaInfoText(streamOrder: 4, streamKindOrder: 1, format: 'UTF-8', language: 'en', title: 'Dubtitle | SDH', serviceKind: 'HI'),
            ],
        );

        $tracks = $this->service()->fromMediaInfo($record, 1, '/unmounted/berlin.mkv', 'mkv')->getValue()->tracks;

        $states = array_map(static fn($track): array => [
            $track->flag('original'),
            $track->flag('hearing_impaired'),
            $track->flag('commentary'),
        ], $tracks);
        self::assertSame([
            [TrackFlagState::KnownTrue, TrackFlagState::KnownFalse, TrackFlagState::KnownFalse],
            [TrackFlagState::KnownTrue, TrackFlagState::KnownFalse, TrackFlagState::KnownFalse],
            [TrackFlagState::KnownFalse, TrackFlagState::KnownFalse, TrackFlagState::KnownFalse],
            [TrackFlagState::KnownFalse, TrackFlagState::KnownFalse, TrackFlagState::KnownFalse],
            [TrackFlagState::KnownFalse, TrackFlagState::KnownTrue, TrackFlagState::KnownFalse],
        ], $states);
        self::assertSame('O', $tracks[0]->serviceKind);
    }

    public function testSnapshotNeverRequiresTheStoredPathToExist(): void
    {
        $missingPath = $this->createTemporaryDirectory('missing-track-snapshot') . '/missing-track-snapshot.mkv';

        $result = $this->service()->fromMediaInfo($this->record(), 1, $missingPath, 'mkv');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($missingPath, $result->getValue()->path);
        self::assertSame([], $result->getValue()->warnings);
    }

    public function testOriginalLanguageUsesMergedValueBeforeMediaInfoExtra(): void
    {
        $record = $this->record(new MediaInfoGeneral(extra: ['original_language' => 'fr']));

        $result = $this->service()->fromMediaInfo($record, 1, 'movie.avi', 'avi', 'ja');

        self::assertTrue($result->isSuccess());
        self::assertSame('ja', $result->getValue()->originalLanguage);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function originalLanguages(): iterable
    {
        yield 'a stored name' => ['Tagalog', 'tl'];
        yield 'a three-letter code' => ['jpn', 'ja'];
        yield 'a regional tag' => ['en-US', 'en'];
        yield 'nothing on record' => [null, 'und'];
        yield 'an unknown name' => ['Klingon', 'und'];
    }

    #[DataProvider('originalLanguages')]
    public function testOriginalLanguageBecomesAnIsoCode(?string $stored, string $expected): void
    {
        $result = $this->service()->fromMediaInfo($this->record(), 1, 'movie.mkv', 'mkv', $stored);

        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $result->getValue()->originalLanguage);
    }

    public function testEachSnapshotKeepsItsSourceIdentityWithoutFilesystemMemoization(): void
    {
        $service = $this->service();
        $record = $this->record();
        $ids = [];
        foreach ([1, 2] as $id) {
            $result = $service->fromMediaInfo($record, $id, '/same/movie.mkv', 'mkv');
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $ids[] = $result->getValue()->mediaFileId;
        }
        self::assertSame([1, 2], $ids);
    }

    private function record(?MediaInfoGeneral $general = null): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: $general,
            videoTracks: [new MediaInfoVideo(streamOrder: 0, streamKindOrder: 0, uniqueId: 'video', format: 'AVC', language: 'und')],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: 'audio', format: 'AAC', language: 'en')],
            textTracks: [new MediaInfoText(streamOrder: 2, streamKindOrder: 0, uniqueId: 'text', format: 'ASS', language: 'en')],
        );
    }

    private function service(): TrackSnapshotService
    {
        return new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils()));
    }
}
