<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Splitting\ExactCutSentence;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedProbeTrack;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Presenters\StagedChangesPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Changes panel lists only what differs from the original: removed tracks as chips, a
 * changed default or container as old and new, and the size. What is equal is left out and
 * named in the closing line.
 */
final class StagedChangesPresenterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAnInPlaceSubtitleShowsOriginalAndFixedText(): void
    {
        $dir = $this->createTemporaryDirectory('staged-subtitle-changes');
        $source = $dir . '/Episode.srt';
        $output = $dir . '/Episode.fixed.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:03,000\nOriginal\n");
        file_put_contents($output, "1\n00:00:01,000 --> 00:00:03,000\nFixed\n");
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(FixSubtitleFiles::class),
            mediaFileId: 40,
            sourcePath: $source,
            sourceSize: (int) filesize($source),
            sourceMtime: 1,
            files: [new StagedFile($output, $source, StagedFileRole::InPlace)],
            bytes: (int) filesize($output),
            stagedAt: '2026-09-26 10:00:00',
        );

        $changes = $this->presenter()->present($row, null);

        self::assertStringContainsString('Original', $changes['subtitle']['original'] ?? '');
        self::assertStringContainsString('Fixed', $changes['subtitle']['output'] ?? '');
    }

    public function testOnlyWhatDiffersIsListed(): void
    {
        $original = new MediaInfoRecord(
            new MediaInfoGeneral(format: 'Matroska', duration: 2700.0),
            [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080)],
            [
                new MediaInfoAudio(format: 'AC-3', channels: 6, language: 'de', default: true),
                new MediaInfoAudio(format: 'AC-3', channels: 6, language: 'en'),
            ],
            [
                new MediaInfoText(format: 'PGS', language: 'de'),
                new MediaInfoText(format: 'UTF-8', language: 'en'),
            ],
        );
        $output = new StagedOutputProbe(
            'Matroska',
            2700.2,
            [new StagedProbeTrack(format: 'HEVC', width: 1920, height: 1080)],
            [new StagedProbeTrack(format: 'AC-3', language: 'en', channels: 6, default: true)],
            [new StagedProbeTrack(format: 'UTF-8', language: 'en')],
        );

        $changes = $this->presenter()->present($this->row($output), $original);

        $byLabel = array_column($changes['rows'], null, 'label');
        self::assertSame(['Default audio', 'Audio removed', 'Subtitles removed', 'Size'], array_keys($byLabel));
        self::assertSame(['German AC-3 5.1'], $byLabel['Audio removed']['removed']);
        self::assertSame(['German PGS'], $byLabel['Subtitles removed']['removed']);
        self::assertSame(['German', 'English'], [$byLabel['Default audio']['from'], $byLabel['Default audio']['to']]);
        self::assertSame('Video, the English audio, and the English subtitles are unchanged, so they are not listed.', $changes['footnote']);
    }

    public function testASplitsPartsAreNotShorterThanTheOriginalByMistake(): void
    {
        $original = new MediaInfoRecord(new MediaInfoGeneral(format: 'Matroska', duration: 2700.0));
        $part = new StagedOutputProbe('Matroska', 1350.0);
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/a.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [
                new StagedFile('/tv/.tmp/p1.mkv', '/tv/p1.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1350.0, $part),
                new StagedFile('/tv/.tmp/p2.mkv', '/tv/p2.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1350.0, 1350.0, $part),
            ],
            bytes: 99,
            stagedAt: '2026-09-24 10:00:00',
        );

        $changes = $this->presenter()->present($row, $original);

        self::assertSame(['Size'], array_column($changes['rows'], 'label'), 'a part is meant to be shorter');
    }

    /**
     * A split lists the subtitle files the parts gain and, as removed lines after them, the ones
     * that go to the trash whole because no part gets them. A subtitle the parts were cut from is
     * not one of them, because its text goes on in the parts' subtitles.
     */
    public function testASplitListsTheSubtitlesThatGoToTheTrashWholeAsRemoved(): void
    {
        $report = FileReport::summary('Split into 2 parts, waiting in Staged Files')
            ->withDetail(FileReportDetail::tags('Parts', [['text' => 'a - S01E01'], ['text' => 'a - S01E02']], FileReportTagTone::Added))
            ->withDetail(FileReportDetail::tags('Subtitles', [['text' => 'a - S01E01.en.srt'], ['text' => 'a - S01E02.en.srt']], FileReportTagTone::Added));
        $row = new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/a - S01E01-E02.mkv',
            sourceSize: 100,
            sourceMtime: 1,
            files: [
                new StagedFile('/tv/.tmp/p1.mkv', '/tv/a - S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1350.0),
                new StagedFile('/tv/.tmp/p2.mkv', '/tv/a - S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1350.0, 1350.0),
                new StagedFile('/tv/.tmp/s1.srt', '/tv/a - S01E01.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: '/tv/a - S01E01-E02.en.srt'),
                new StagedFile('/tv/.tmp/s2.srt', '/tv/a - S01E02.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: '/tv/a - S01E01-E02.en.srt'),
                new StagedFile('/tv/a - S01E01-E02.mkv', '/trash/a - S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
                new StagedFile('/tv/a - S01E01-E02.en.srt', '/trash/a - S01E01-E02.en.srt', StagedFileRole::Archive, OutputKind::TrashConsumed),
                new StagedFile('/tv/a - S01E01-E02.en.idx', '/trash/a - S01E01-E02.en.idx', StagedFileRole::Archive, OutputKind::TrashConsumed),
                new StagedFile('/tv/a - S01E01-E02.en.sub', '/trash/a - S01E01-E02.en.sub', StagedFileRole::Archive, OutputKind::TrashConsumed),
            ],
            bytes: 99,
            stagedAt: '2026-09-24 10:00:00',
            report: $report,
        );

        $rows = $this->presenter()->present($row, null)['rows'];

        self::assertSame(['Parts', 'Subtitles', 'Subtitles moved to the trash', 'Size'], array_column($rows, 'label'));
        self::assertSame(['a - S01E01-E02.en.idx', 'a - S01E01-E02.en.sub'], $rows[2]['removed']);
        self::assertSame('No part gets them.', $rows[2]['note']);
    }

    /** One subtitle that goes to the trash whole is named as one. */
    public function testOneSubtitleThatGoesToTheTrashWholeIsNamedAsOne(): void
    {
        $row = new StagedOutput(1, 12, TaskKeys::of(SplitMultiEpisodeFile::class), 40, '/tv/a.mkv', 100, 1, [
            new StagedFile('/tv/.tmp/p1.mkv', '/tv/b.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 10.0),
            new StagedFile('/tv/a.en.sup', '/trash/a.en.sup', StagedFileRole::Archive, OutputKind::TrashConsumed),
        ], 99, '2026-09-24 10:00:00');

        $removed = array_column($this->presenter()->present($row, null)['rows'], null, 'label')['Subtitles moved to the trash'] ?? null;

        self::assertNotNull($removed);
        self::assertSame([['a.en.sup'], 'No part gets it.'], [$removed['removed'], $removed['note']]);
    }

    /** An embed names the subtitle files Accept sends to the trash, because its new version holds them. */
    public function testAnEmbedNamesTheSubtitleFilesThatLeave(): void
    {
        $row = new StagedOutput(1, 12, TaskKeys::of(EmbedSubtitles::class), 40, '/tv/a.mkv', 100, 1, [
            new StagedFile('/tv/.tmp/a.mkv', '/tv/a.mkv', StagedFileRole::Replacement),
            new StagedFile('/tv/a.en.srt', '/trash/a.en.srt', StagedFileRole::Archive, OutputKind::TrashConsumed),
        ], 99, '2026-09-24 10:00:00');

        $removed = array_column($this->presenter()->present($row, null)['rows'], null, 'label')['Subtitles moved to the trash'] ?? null;

        self::assertNotNull($removed);
        self::assertSame([['a.en.srt'], 'The new version holds it as a track.'], [$removed['removed'], $removed['note']]);
    }

    public function testAnOutputWithoutAProbeListsTheSizeAndSaysWhy(): void
    {
        $changes = $this->presenter()->present($this->row(null), null);

        self::assertSame(['Size'], array_column($changes['rows'], 'label'));
        self::assertSame('The output was not probed, so only the report and the size are listed.', $changes['footnote']);
    }

    public function testFormatLabelsApplyOnlyToDisplayedChanges(): void
    {
        $original = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'MPEG Audio', formatProfile: 'Layer 3', language: 'en')],
            textTracks: [new MediaInfoText(format: 'UTF-8', language: 'en')],
        );
        $output = new StagedOutputProbe(
            audio: [new StagedProbeTrack(format: 'AC-3', language: 'en')],
            subtitles: [new StagedProbeTrack(format: 'SubRip', language: 'en')],
        );

        $friendly = array_column($this->presenter(true)->present($this->row($output), $original)['rows'], null, 'label');
        self::assertSame(['English MP3', 'English AC-3'], [$friendly['Audio']['from'], $friendly['Audio']['to']]);
        self::assertArrayNotHasKey('Subtitles', $friendly, 'UTF-8 and SubRip are both SRT, so nothing reads as changed.');

        $raw = array_column($this->presenter(false)->present($this->row($output), $original)['rows'], null, 'label');
        self::assertSame(['English MPEG Audio', 'English AC-3'], [$raw['Audio']['from'], $raw['Audio']['to']]);
        self::assertSame(['English UTF-8', 'English SubRip'], [$raw['Subtitles']['from'], $raw['Subtitles']['to']]);
    }

    public function testAReEncodedTrackIsOneChangedRowAndAnotherLanguageIsRemovedAndAdded(): void
    {
        $original = new MediaInfoRecord(
            audioTracks: [
                new MediaInfoAudio(format: 'DTS', language: 'en', channels: 6),
                new MediaInfoAudio(format: 'AC-3', language: 'de', channels: 6),
            ],
        );
        $output = new StagedOutputProbe(
            audio: [
                new StagedProbeTrack(format: 'E-AC-3', language: 'en', channels: 6),
                new StagedProbeTrack(format: 'AC-3', language: 'fr', channels: 6),
            ],
        );

        $changes = $this->presenter(false)->present($this->row($output), $original);
        $rows = array_column($changes['rows'], null, 'label');

        self::assertSame(['Audio', 'Audio removed', 'Audio added', 'Size'], array_column($changes['rows'], 'label'));
        self::assertSame(['English DTS 5.1', 'English E-AC-3 5.1'], [$rows['Audio']['from'], $rows['Audio']['to']]);
        self::assertSame(['German AC-3 5.1'], $rows['Audio removed']['removed']);
        self::assertSame(['French AC-3 5.1'], $rows['Audio added']['added']);
        self::assertStringNotContainsString('English', $changes['footnote'], 'A re-encoded track is not unchanged.');
    }

    public function testAnAddedUtf8SubtitleReadsAsSrtWhenEnabled(): void
    {
        $original = new MediaInfoRecord();
        $output = new StagedOutputProbe(subtitles: [new StagedProbeTrack(format: 'UTF-8', language: 'en')]);

        $friendly = array_column($this->presenter(true)->present($this->row($output), $original)['rows'], null, 'label');
        $raw = array_column($this->presenter(false)->present($this->row($output), $original)['rows'], null, 'label');

        self::assertSame(['English SRT'], $friendly['Subtitles added']['added']);
        self::assertSame(['English UTF-8'], $raw['Subtitles added']['added']);
    }

    public function testAddedMp3AndVideoFormatsUseTheSameDisplaySetting(): void
    {
        $original = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'V_MJPEG')]);
        $output = new StagedOutputProbe(
            video: [new StagedProbeTrack(format: 'HEVC')],
            audio: [new StagedProbeTrack(format: 'MPEG Audio', formatProfile: 'Layer 3', language: 'en')],
        );

        $friendly = array_column($this->presenter(true)->present($this->row($output), $original)['rows'], null, 'label');
        self::assertSame('MJPEG', $friendly['Video']['from']);
        self::assertSame(['English MP3'], $friendly['Audio added']['added']);

        $raw = array_column($this->presenter(false)->present($this->row($output), $original)['rows'], null, 'label');
        self::assertSame('V_MJPEG', $raw['Video']['from']);
        self::assertSame(['English MPEG Audio'], $raw['Audio added']['added']);
    }

    public function testTheSummaryLeavesOutTheSizeItIsNotGivenAndCountsChangedTags(): void
    {
        $original = new MediaInfoRecord(new MediaInfoGeneral(format: 'FLAC'));
        $output = new StagedOutputProbe('FLAC');

        $summary = $this->presenter()->summary(null, $original, [$output], false, null, null, ['changed' => 3, 'total' => 8]);

        self::assertSame(['Tags changed'], array_column($summary['rows'], 'label'));
        self::assertSame('3 of 8', $summary['rows'][0]['note']);
        $unchanged = $this->presenter()->summary(null, $original, [$output], false, null, null, ['changed' => 0, 'total' => 8]);
        self::assertSame([], $unchanged['rows']);
        self::assertSame('Anything the output shares with the original is not listed.', $unchanged['footnote']);
    }

    private function row(?StagedOutputProbe $probe): StagedOutput
    {
        return new StagedOutput(
            id: 1,
            jobId: 12,
            taskKey: TaskKeys::of(EditTracks::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show/a.mkv',
            sourceSize: 1000,
            sourceMtime: 1,
            files: [new StagedFile('/tv/Show/.tmp/a.1.mkv', '/tv/Show/a.mkv', StagedFileRole::Replacement, null, null, null, $probe)],
            bytes: 800,
            stagedAt: '2026-09-24 10:00:00',
        );
    }

    private function presenter(bool $friendlyLabels = true): StagedChangesPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn($friendlyLabels);
        return new StagedChangesPresenter(new LanguageUtils(), new ByteFormatter(), $config, \Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }

    public function testContainerLengthAndVideoChangesKeepCompleteRowsAndNoUnchangedVideoClaim(): void
    {
        $original = new MediaInfoRecord(new MediaInfoGeneral(format: 'Matroska', duration: 100.0), [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080)]);
        $output = new StagedOutputProbe('MPEG-4', 102.0, [new StagedProbeTrack(format: 'AVC', width: 1280, height: 720)]);
        $changes = $this->presenter(false)->present($this->row($output), $original);
        self::assertTrue(array_is_list($changes['rows']));
        $rows = array_column($changes['rows'], null, 'label');
        self::assertSame('Matroska', $rows['Container']['from']);
        self::assertSame('MPEG-4', $rows['Container']['to']);
        self::assertSame(['1:40', '1:42'], [$rows['Length']['from'], $rows['Length']['to']]);
        self::assertSame(['HEVC 1920×1080', 'AVC 1280×720'], [$rows['Video']['from'], $rows['Video']['to']]);
        self::assertSame('80%, −200 B', $rows['Size']['note']);
        self::assertSame('Anything the output shares with the original is not listed.', $changes['footnote']);
        $boundary = $this->presenter()->present($this->row(new StagedOutputProbe(durationSeconds: 101.0)), $original);
        self::assertNotContains('Length', array_column($boundary['rows'], 'label'));
        $onePart = new StagedOutput(1, 12, 'split', 40, '/missing/a', 1000, 1, [new StagedFile('/missing/b', '/missing/c', StagedFileRole::Part, probe: $output)], 800, '');
        self::assertContains('Length', array_column($this->presenter()->present($onePart, $original)['rows'], 'label'));
    }

    public function testTrackLabelsRetainStereoForcedTitlesAndDefaultFallback(): void
    {
        $original = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC', channels: 2, language: 'en'), new MediaInfoAudio(format: 'AAC', language: 'de', default: true)]);
        $output = new StagedOutputProbe(audio: [new StagedProbeTrack(format: 'AC-3', channels: 2, language: 'fr', title: 'Commentary', forced: true)]);
        $changes = $this->presenter(false)->present($this->row($output), $original);
        $rows = array_column($changes['rows'], null, 'label');
        self::assertSame(['English AAC 2.0', 'German AAC'], $rows['Audio removed']['removed']);
        self::assertSame(['French Commentary AC-3 2.0 forced'], $rows['Audio added']['added']);
        self::assertSame(['German', 'French'], [$rows['Default audio']['from'], $rows['Default audio']['to']]);
        $withoutDefaults = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC', language: 'en'), new MediaInfoAudio(format: 'AAC', language: 'de')]);
        $fallback = array_column($this->presenter()->present($this->row($output), $withoutDefaults)['rows'], null, 'label');
        self::assertSame('English', $fallback['Default audio']['from']);
        $removed = array_column($this->presenter()->present($this->row(new StagedOutputProbe()), $original)['rows'], null, 'label');
        self::assertArrayNotHasKey('Default audio', $removed);
    }

    public function testFootnotesNameOnlyTracksKeptAndCapitalizeTheirSentence(): void
    {
        $video = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);
        self::assertSame('Video is unchanged, so it is not listed.', $this->presenter()->present($this->row(new StagedOutputProbe(video: [new StagedProbeTrack(format: 'HEVC')])), $video)['footnote']);
        $audio = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')], audioTracks: [new MediaInfoAudio(format: 'AAC', language: 'en')]);
        self::assertSame('Video and the English audio are unchanged, so they are not listed.', $this->presenter()->present($this->row(new StagedOutputProbe(video: [new StagedProbeTrack(format: 'HEVC')], audio: [new StagedProbeTrack(format: 'AAC', language: 'en')])), $audio)['footnote']);
        $removed = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'MPEG Audio', formatProfile: 'Layer 3', language: 'en')]);
        self::assertSame('Anything the output shares with the original is not listed.', $this->presenter()->present($this->row(new StagedOutputProbe()), $removed)['footnote']);
        $noProbe = $this->presenter()->present($this->row(null), $video);
        self::assertSame('The output was not probed, so only the report and the size are listed.', $noProbe['footnote']);
    }

    /** Exact Cuts re-encodes seconds of the video and keeps its format, so the panel never calls the video unchanged. */
    public function testAFileCutExactlyIsNotSaidToKeepItsVideo(): void
    {
        $original = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')], audioTracks: [new MediaInfoAudio(format: 'AAC', language: 'en')]);
        $output = [new StagedOutputProbe(video: [new StagedProbeTrack(format: 'HEVC')], audio: [new StagedProbeTrack(format: 'AAC', language: 'en')])];
        $report = FileReport::summary('Split into 2 parts');
        $footnote = fn(FileReport $report): string => $this->presenter()->summary($report, $original, $output, true, null, null)['footnote'];

        self::assertSame('Video and the English audio are unchanged, so they are not listed.', $footnote($report));
        self::assertSame('The English audio is unchanged, so it is not listed.', $footnote($report->withDetail(FileReportDetail::text(ExactCutSentence::of(['2.2 seconds at 22:05.4'])))));
        $silent = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);
        self::assertSame(
            'Anything the output shares with the original is not listed.',
            $this->presenter()->summary($report->withDetail(FileReportDetail::text('Cut inside a black screen. ' . ExactCutSentence::of(['1 second at 0:40.0']))), $silent, $output, true, null, null)['footnote'],
        );
    }

    public function testUnchangedAudioUsesASingularVerbAndPronoun(): void
    {
        foreach ([['en'], ['en', 'de']] as $languages) {
            $original = new MediaInfoRecord(audioTracks: array_map(
                static fn(string $language): MediaInfoAudio => new MediaInfoAudio(format: 'AAC', language: $language),
                $languages,
            ));
            $output = new StagedOutputProbe(audio: array_map(
                static fn(string $language): StagedProbeTrack => new StagedProbeTrack(format: 'AAC', language: $language),
                $languages,
            ));
            $subject = count($languages) === 1 ? 'The English audio' : 'The English and German audio';

            self::assertSame($subject . ' is unchanged, so it is not listed.', $this->presenter()->present($this->row($output), $original)['footnote']);
        }
    }

    public function testUnchangedSubtitlesUseAPluralVerbAndPronoun(): void
    {
        $original = new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'UTF-8', language: 'en')]);
        $output = new StagedOutputProbe(subtitles: [new StagedProbeTrack(format: 'UTF-8', language: 'en')]);

        self::assertSame('The English subtitles are unchanged, so they are not listed.', $this->presenter()->present($this->row($output), $original)['footnote']);
    }

    public function testReportDetailsSurviveTheProbeComparison(): void
    {
        $report = new FileReport('Changed', [FileReportDetail::tags('Tracks', [['text' => 'French']], FileReportTagTone::Fact)]);
        $row = $this->row(new StagedOutputProbe());
        $withReport = new StagedOutput($row->id, $row->jobId, $row->taskKey, $row->mediaFileId, $row->sourcePath, $row->sourceSize, $row->sourceMtime, $row->files, $row->bytes, $row->stagedAt, $report);
        $changes = $this->presenter()->present($withReport, new MediaInfoRecord());
        self::assertSame('Tracks', $changes['rows'][0]['label']);
        self::assertSame(['French'], $changes['rows'][0]['plain']);
    }

    public function testAReportRowLandsInTheColumnItsToneNames(): void
    {
        $report = new FileReport('Changed', [
            FileReportDetail::tags('Removed', [['text' => 'French']], FileReportTagTone::Removed),
            FileReportDetail::tags('Extracted', [['text' => 'Track 3']], FileReportTagTone::Added),
            FileReportDetail::tags('Styled', [['text' => 'Track 4']], FileReportTagTone::Kept),
        ]);
        $row = $this->row(new StagedOutputProbe());
        $withReport = new StagedOutput($row->id, $row->jobId, $row->taskKey, $row->mediaFileId, $row->sourcePath, $row->sourceSize, $row->sourceMtime, $row->files, $row->bytes, $row->stagedAt, $report);
        $rows = array_column($this->presenter()->present($withReport, new MediaInfoRecord())['rows'], null, 'label');

        self::assertSame([['French'], [], []], [$rows['Removed']['removed'], $rows['Removed']['added'], $rows['Removed']['plain']]);
        self::assertSame([[], ['Track 3'], []], [$rows['Extracted']['removed'], $rows['Extracted']['added'], $rows['Extracted']['plain']]);
        self::assertSame([[], [], ['Track 4']], [$rows['Styled']['removed'], $rows['Styled']['added'], $rows['Styled']['plain']]);
    }

    public function testEveryOutputContributesTrackChangesAndUnknownFactsAreOmitted(): void
    {
        $before = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC', language: 'en'), new MediaInfoAudio(format: 'AAC', language: 'de')]);
        $first = new StagedOutputProbe(audio: [new StagedProbeTrack(format: 'AC-3', language: 'fr')]);
        $second = new StagedOutputProbe(audio: [new StagedProbeTrack(format: 'AAC', language: 'en'), new StagedProbeTrack(format: 'AAC', language: 'de')]);
        $row = new StagedOutput(1, 12, 'split', 40, '/missing/a', 1000, 1, [new StagedFile('/missing/b', '/missing/c', StagedFileRole::Part, probe: $first), new StagedFile('/missing/d', '/missing/e', StagedFileRole::Part, probe: $second)], 800, '');
        $rows = array_column($this->presenter(false)->present($row, $before)['rows'], null, 'label');
        self::assertSame(['English AAC', 'German AAC'], $rows['Audio removed']['removed']);
        self::assertSame(['French AC-3'], $rows['Audio added']['added']);
        $partial = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 1920)]);
        $changes = $this->presenter()->present($this->row(new StagedOutputProbe(video: [new StagedProbeTrack(format: 'AVC', height: 720)])), $partial);
        $video = array_column($changes['rows'], null, 'label')['Video'];
        self::assertSame(['HEVC', 'AVC'], [$video['from'], $video['to']]);
        $nothing = $this->presenter()->present($this->row(new StagedOutputProbe(container: 'Matroska', durationSeconds: 100.0)), new MediaInfoRecord());
        self::assertNotContains('Container', array_column($nothing['rows'], 'label'));
        self::assertNotContains('Length', array_column($nothing['rows'], 'label'));
    }
    public function testAChangedHdrFormatOfTheVideoIsListedForAConversionAndARemoval(): void
    {
        $profile7 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision / SMPTE ST 2086',
            hdrFormatCompatibility: 'Blu-ray / HDR10',
            hdrFormatProfile: 'dvhe.07 / ',
            hdrFormatSettings: 'BL+EL+RPU / ',
        )]);
        $profile81 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision / SMPTE ST 2086',
            hdrFormatCompatibility: 'HDR10 / HDR10',
            hdrFormatProfile: 'dvhe.08 / ',
            hdrFormatSettings: 'BL+RPU / ',
        )]);
        $hdr10 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'SMPTE ST 2086',
            hdrFormatCompatibility: 'HDR10',
        )]);

        $converted = $this->presenter()->present($this->row(StagedOutputProbe::fromRecord($profile81)), $profile7);
        $video = array_column($converted['rows'], null, 'label')['Video'] ?? null;
        self::assertSame(['Dolby Vision profile 7', 'Dolby Vision profile 8.1'], [$video['from'] ?? null, $video['to'] ?? null]);
        self::assertStringNotContainsString('Video', $converted['footnote']);

        $removed = $this->presenter()->present($this->row(StagedOutputProbe::fromRecord($hdr10)), $profile81);
        $video = array_column($removed['rows'], null, 'label')['Video'] ?? null;
        self::assertSame(['Dolby Vision profile 8.1', 'HDR10'], [$video['from'] ?? null, $video['to'] ?? null]);
    }

    public function testAnHlgPictureLeftUnderRemovedDolbyVisionIsNamedHlgAndNotSdr(): void
    {
        $profile84 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 1920,
            height: 1080,
            hdrFormat: 'Dolby Vision',
            hdrFormatCompatibility: 'HLG',
            hdrFormatProfile: 'dvhe.08',
            hdrFormatSettings: 'BL+RPU',
            transferCharacteristics: 'HLG',
        )]);
        $hlg = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080, transferCharacteristics: 'HLG')]);

        $video = array_column($this->presenter()->present($this->row(StagedOutputProbe::fromRecord($hlg)), $profile84)['rows'], null, 'label')['Video'] ?? null;

        self::assertSame(['Dolby Vision profile 8.4', 'HLG'], [$video['from'] ?? null, $video['to'] ?? null]);
    }

    public function testAnUnchangedHdrFormatIsNoChangeEvenWhereAFastReadLeftTheHdr10FallbackOut(): void
    {
        $fast = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision',
            hdrFormatCompatibility: 'HDR10',
            hdrFormatProfile: 'dvhe.08',
            hdrFormatSettings: 'BL+RPU',
        )]);
        $detailed = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision / SMPTE ST 2086',
            hdrFormatCompatibility: 'HDR10 / HDR10',
            hdrFormatProfile: 'dvhe.08 / ',
            hdrFormatSettings: 'BL+RPU / ',
        )]);
        $hdr10 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', hdrFormat: 'SMPTE ST 2086', hdrFormatCompatibility: 'HDR10')]);

        $same = $this->presenter()->present($this->row(StagedOutputProbe::fromRecord($detailed)), $fast);
        self::assertNotContains('Video', array_column($same['rows'], 'label'));
        self::assertStringStartsWith('Video is unchanged', $same['footnote']);
        $plain = $this->presenter()->present($this->row(StagedOutputProbe::fromRecord($hdr10)), $hdr10);
        self::assertNotContains('Video', array_column($plain['rows'], 'label'));
    }

    public function testAProbeStoredBeforeItKeptTheHdrFormatClaimsNoHdrChange(): void
    {
        $profile7 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision',
            hdrFormatCompatibility: 'Blu-ray',
            hdrFormatProfile: 'dvhe.07',
            hdrFormatSettings: 'BL+EL+RPU',
        )]);
        $stored = StagedOutputProbe::fromArray(['video' => [['format' => 'HEVC', 'width' => 3840, 'height' => 2160]]]);

        $changes = $this->presenter()->present($this->row($stored), $profile7);

        self::assertNotContains('Video', array_column($changes['rows'], 'label'));
    }

    public function testAChangedPictureNamesEachTracksHdrFormatWhereTheHdrFormatChangedToo(): void
    {
        $twoTracks = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(format: 'HEVC', width: 3840, height: 2160, hdrFormat: 'SMPTE ST 2086', hdrFormatCompatibility: 'HDR10'),
            new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080, hdrFormat: 'Dolby Vision', hdrFormatCompatibility: 'Blu-ray', hdrFormatProfile: 'dvhe.07', hdrFormatSettings: 'BL+EL+RPU'),
        ]);
        $profile81 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            format: 'HEVC',
            width: 3840,
            height: 2160,
            hdrFormat: 'Dolby Vision / SMPTE ST 2086',
            hdrFormatCompatibility: 'HDR10 / HDR10',
            hdrFormatProfile: 'dvhe.08 / ',
            hdrFormatSettings: 'BL+RPU / ',
        )]);

        $video = array_column($this->presenter(false)->present($this->row(StagedOutputProbe::fromRecord($profile81)), $twoTracks)['rows'], null, 'label')['Video'] ?? null;

        self::assertSame(
            ['HEVC 3840×2160 HDR10, HEVC 1920×1080 Dolby Vision profile 7', 'HEVC 3840×2160 Dolby Vision profile 8.1'],
            [$video['from'] ?? null, $video['to'] ?? null],
        );
    }
}
