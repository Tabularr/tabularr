<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\PlanSource;

final class TrackEditApplierTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    private function applier(): TrackEditApplier
    {
        return new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
    }

    /** @param array<string, mixed> $o */
    private function spec(int $id, StreamKind $kind, array $o = []): TrackSpec
    {
        $title = Cast::toString($o['title'] ?? '');
        $operation = ($o['title_policy'] ?? null) === 'leave' || $title === '' ? 'leave' : 'set';
        return new TrackSpec(
            sourceStreamOrder: $id,
            uid              : Cast::toString($o['uid'] ?? (1000 + $id)),
            streamKind       : $kind,
            languageEdit     : $kind === StreamKind::Video ? null : Cast::toString($o['language'] ?? 'en'),
            titleEdit        : new TrackTitleEdit($operation, $title !== '' ? $title : null),
            flags            : [
                'default'          => TrackFlagEdit::fromLegacy(array_key_exists('default', $o) ? (bool) $o['default'] : null),
                'forced'           => TrackFlagEdit::fromLegacy(array_key_exists('forced', $o) ? (bool) $o['forced'] : null),
                'enabled'          => TrackFlagEdit::fromLegacy(array_key_exists('enabled', $o) ? (bool) $o['enabled'] : null),
                'hearing_impaired' => TrackFlagEdit::fromLegacy(array_key_exists('hearing', $o) ? (bool) $o['hearing'] : null),
                'visual_impaired'  => TrackFlagEdit::fromLegacy(array_key_exists('visual', $o) ? (bool) $o['visual'] : null),
                'commentary'       => TrackFlagEdit::fromLegacy(array_key_exists('commentary', $o) ? (bool) $o['commentary'] : null),
                'original'         => TrackFlagEdit::fromLegacy(array_key_exists('original', $o) ? (bool) $o['original'] : null),
            ],
        );
    }

    /** @param list<TrackSpec> $tracks */
    private function entry(array $tracks, ?MediaInfoRecord $record = null): TrackEditEntry
    {
        return new TrackEditEntry(1, 'x.mkv', 'mkv', $tracks, PlanSource::of($record ?? $this->sourceRecord()));
    }

    private function sourceRecord(): MediaInfoRecord
    {
        // video id0, audio id1 (en, default), subtitle id2 (en)
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: true, forced: false)],
            textTracks : [new MediaInfoText(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'en', default: false, forced: false)],
        );
    }

    // -------------------------------------------------------------------------
    // sourceTracks(). The source inventory every decision below is made against

    // Three near-identical mappers (one per stream kind), each a chain of `??`
    // fallbacks over mediainfo fields that are frequently absent. Nothing varied
    // them, so 51 of this file's mutants sat on those three lines: every
    // fallback could be reordered or dropped and the suite stayed green, while
    // the applier silently decided against the wrong track id, the wrong title
    // or the wrong flag state.

    // decideMode() is the public, pure seam that observes the mapping: a wrong
    // id reorders the inventory (REMUX), a wrong title or flag makes an
    // otherwise-conforming plan look like an edit (PROPS).
    // -------------------------------------------------------------------------

    /**
 * The track id is streamOrder, then trackId, then 0. In that order. Reorder
 * the fallback and a file whose mediainfo reports both (they routinely
 * disagree) is edited against the wrong stream.
 *
 */
    #[DataProvider('trackIdFallbacks')]
    public function testTheTrackIdFallsBackStreamOrderThenTrackIdThenZero(?int $streamOrder, ?int $trackId, int $expectedId): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: $streamOrder, trackId: $trackId, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [],
            textTracks : [],
        );
        $entry = $this->entry([$this->spec($expectedId, StreamKind::Video, ['title_policy' => 'leave'])]);

        self::assertSame(
            TrackEditApplier::MODE_NOCHANGE,
            $this->applier()->decideMode('mkv', $entry, $record),
            'the plan names the id the inventory actually reports',
        );
    }

    /** @return iterable<string, array{?int, ?int, int}> */
    public static function trackIdFallbacks(): iterable
    {
        yield 'streamOrder wins over trackId' => [3, 7, 3];
        yield 'trackId when there is no streamOrder' => [null, 7, 7];
        yield 'zero when there is neither' => [null, null, 0];
    }

    /**
 * The source title is read from the track, not defaulted to empty: a spec
 * that sets the title the file already carries is NOT an edit.
 */
    public function testTheSourceTitleIsReadFromTheTrack(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', title: 'Main', language: 'en', default: true)],
            audioTracks: [],
            textTracks : [],
        );
        $entry = $this->entry([$this->spec(0, StreamKind::Video, ['title' => 'Main'])]);

        self::assertSame(
            TrackEditApplier::MODE_NOCHANGE,
            $this->applier()->decideMode('mkv', $entry, $record),
            'setting the title the file already has changes nothing',
        );

        $changed = $this->entry([$this->spec(0, StreamKind::Video, ['title' => 'Different'])]);
        self::assertSame(TrackEditApplier::MODE_PROPS, $this->applier()->decideMode('mkv', $changed, $record));
    }

    /** ...and a track with no title reads as an empty one, not as null. */
    public function testATrackWithNoTitleReadsAsEmpty(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', title: null, language: 'en', default: true)],
            audioTracks: [],
            textTracks : [],
        );

        $args = $this->applier()->buildMkvMergeArgs(
            $this->entry([$this->spec(0, StreamKind::Video, ['title' => 'New'])]),
            $record,
        );

        self::assertContains('0:New', $args['preInput']);
    }

    /**
 * A default flag mediainfo did not report reads as TRUE for video and FALSE
 * for audio and text. Which is what the containers themselves do. Flip
 * either default and a plan that merely restates the file's own state starts
 * rewriting it on every run.
 *
 * @param bool $planned
 */
    #[DataProvider('absentDefaultFlagDefaults')]
    public function testAnAbsentDefaultFlagDefaultsPerStreamKind(string $kind, bool $planned, string $expected): void
    {
        $record = new MediaInfoRecord(
            videoTracks: $kind === 'video'
                ? [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: null)]
                : [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: $kind === 'audio'
                ? [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: null, forced: false)]
                : [],
            textTracks : $kind === 'text'
                ? [new MediaInfoText(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: null, forced: false)]
                : [],
        );

        $specs = [$this->spec(0, StreamKind::Video, $kind === 'video' ? ['default' => $planned, 'title_policy' => 'leave'] : ['title_policy' => 'leave'])];
        if ($kind !== 'video') {
            $specs[] = $this->spec(1, $kind === 'audio' ? StreamKind::Audio : StreamKind::Text, ['default' => $planned, 'title_policy' => 'leave']);
        }

        self::assertSame($expected, $this->applier()->decideMode('mkv', $this->entry($specs), $record));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function absentDefaultFlagDefaults(): iterable
    {
        yield 'video defaults to set' => ['video', true, TrackEditApplier::MODE_NOCHANGE];
        yield 'video planned unset is a change' => ['video', false, TrackEditApplier::MODE_PROPS];
        yield 'audio defaults to unset' => ['audio', false, TrackEditApplier::MODE_NOCHANGE];
        yield 'audio planned set is a change' => ['audio', true, TrackEditApplier::MODE_PROPS];
        yield 'text defaults to unset' => ['text', false, TrackEditApplier::MODE_NOCHANGE];
        yield 'text planned set is a change' => ['text', true, TrackEditApplier::MODE_PROPS];
    }

    /**
 * The forced flag defaults to unset for every kind. The same shape, and the
 * one whose wrong default would set "forced" on every subtitle in a library.
 */
    public function testAnAbsentForcedFlagDefaultsToUnset(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [],
            textTracks : [new MediaInfoText(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: false, forced: null)],
        );
        $specs = static fn(bool $forced): array => [
            'title_policy' => 'leave',
            'forced' => $forced,
        ];

        self::assertSame(
            TrackEditApplier::MODE_NOCHANGE,
            $this->applier()->decideMode('mkv', $this->entry([
                $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
                $this->spec(1, StreamKind::Text, $specs(false)),
            ]), $record),
        );
        self::assertSame(
            TrackEditApplier::MODE_PROPS,
            $this->applier()->decideMode('mkv', $this->entry([
                $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
                $this->spec(1, StreamKind::Text, $specs(true)),
            ]), $record),
        );
    }

    /** The inventory is sorted by id, whatever order the kinds arrived in. */
    public function testTheInventoryIsOrderedByTrackIdAcrossKinds(): void
    {
        // Text at id 1, audio at id 2: the file's order, not the kind's.
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'en', default: true, forced: false)],
            textTracks : [new MediaInfoText(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: false, forced: false)],
        );

        $inFileOrder = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Text, ['title_policy' => 'leave', 'default' => false, 'forced' => false]),
            $this->spec(2, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true, 'forced' => false]),
        ]);
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mkv', $inFileOrder, $record));

        $inKindOrder = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(2, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true, 'forced' => false]),
            $this->spec(1, StreamKind::Text, ['title_policy' => 'leave', 'default' => false, 'forced' => false]),
        ]);
        self::assertSame(
            TrackEditApplier::MODE_REMUX,
            $this->applier()->decideMode('mkv', $inKindOrder, $record),
            'reordering the kept tracks is a structural change, whatever the kinds are',
        );
    }

    /**
 * Two source tracks that both fall back to id 0 collide in the by-id map,
 * and the loser is silently lost. Rare enough that nothing would notice, so
 * the warning is the only trace it leaves.
 */
    public function testCollidingSourceTrackIdsAreAnnounced(): void
    {
        $logger = new SpyLogger();
        $applier = new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            $logger,
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );

        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: null, trackId: null, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: null, trackId: null, uniqueId: '1001', title: '', language: 'en', default: true, forced: false)],
            textTracks : [],
        );

        $applier->decideMode('mkv', $this->entry([$this->spec(0, StreamKind::Video, ['title_policy' => 'leave'])]), $record);

        $warnings = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'TrackEditApplier' && is_string($entry['message'])) {
                $warnings[] = $entry['message'];
            }
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Duplicate source track ID 0', $warnings[0]);
        self::assertStringContainsString('Track editing may be unreliable', $warnings[0]);
    }

    /** A file whose track ids are distinct says nothing. */
    public function testDistinctSourceTrackIdsAreSilent(): void
    {
        $logger = new SpyLogger();
        $applier = new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            $logger,
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );

        $applier->decideMode(
            'mkv',
            $this->entry([$this->spec(0, StreamKind::Video, ['title_policy' => 'leave'])]),
            $this->sourceRecord(),
        );

        self::assertSame([], array_filter(
            $logger->entries,
            static fn(array $entry): bool => $entry['category'] === 'TrackEditApplier',
        ));
    }

    // decideMode

    public function testUnsupportedContainerSkips(): void
    {
        $entry = $this->entry([$this->spec(0, StreamKind::Video, ['title_policy' => 'leave'])]);
        self::assertSame(TrackEditApplier::MODE_SKIP, $this->applier()->decideMode('avi', $entry, $this->sourceRecord()));
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('avi');
        $result = $this->applier()->apply($item, $entry, $this->sourceRecord(), false);
        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, $result->getValue());
        $this->assertNormalResult($result, NameMark::fromStars('*Edit Tracks* cannot write the tracks of a file in the "avi" container.'));
    }

    public function testAChangedMp4RoutesToFfmpeg(): void
    {
        $entry = $this->entry([$this->spec(0, StreamKind::Video, ['title_policy' => 'leave'])]);
        self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('mp4', $entry, $this->sourceRecord()), 'a removed track');

        [$video, , $text] = $this->conformingSpecs('en');
        $specs = [$video, $this->spec(1, StreamKind::Audio, ['title' => 'Surround']), $text];
        self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('m4v', $this->entry($specs), $this->sourceRecord()), 'a title');
    }

    /** A MOV is of the MP4 family, and Edit Tracks writes one again whole with ffmpeg, as it writes an MP4. */
    public function testAMovIsWrittenWithFfmpegAsAnMp4Is(): void
    {
        [$video, , $text] = $this->conformingSpecs('en');
        $specs = [$video, $this->spec(1, StreamKind::Audio, ['title' => 'Surround']), $text];
        self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('mov', $this->entry($specs), $this->sourceRecord()));
    }

    /** An MP4 is rewritten whole, so a plan that changes nothing is not written at all. */
    public function testAConformingMp4IsNoChange(): void
    {
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mp4', $this->entry($this->conformingSpecs('en')), $this->sourceRecord()));
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('m4v', $this->entry($this->conformingSpecs('eng')), $this->sourceRecord()));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function relatedLanguages(): iterable
    {
        yield 'Cantonese' => ['zh', 'yue', TrackEditApplier::MODE_PROPS];
        yield 'Mandarin' => ['zh', 'cmn', TrackEditApplier::MODE_PROPS];
        yield 'back to Chinese' => ['yue', 'zh', TrackEditApplier::MODE_PROPS];
        yield 'Filipino' => ['tl', 'fil', TrackEditApplier::MODE_PROPS];
        yield 'the three letters of one code' => ['tl', 'tgl', TrackEditApplier::MODE_NOCHANGE];
    }

    /** A related language is a change, though the presets read both as one. */
    #[DataProvider('relatedLanguages')]
    public function testARelatedLanguageIsAChange(string $source, string $edit, string $expected): void
    {
        self::assertSame($expected, $this->applier()->decideMode('mkv', $this->entry($this->conformingSpecs($edit)), $this->recordWithAudioLang($source, strtoupper($source))));
    }

    /** A default flag MediaInfo does not report may be on, so an edit to it is written. */
    public function testAnMp4DefaultThatIsNotReportedIsWritten(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, language: 'en')],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, title: '', language: 'en')],
        );
        $video = $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]);
        self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('mp4', $this->entry([$video, $this->spec(1, StreamKind::Audio, ['default' => false])]), $record));
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mp4', $this->entry([$video, $this->spec(1, StreamKind::Audio)]), $record));
    }

    /** MediaInfo reports no forced state for an MP4 track, so an edit to it is always written. */
    public function testAnMp4ForcedEditIsAlwaysWritten(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, language: 'en', default: true)],
            textTracks : [new MediaInfoText(streamOrder: 1, trackId: 1, title: '', language: 'en', default: true)],
        );
        foreach ([true, false] as $forced) {
            $entry = $this->entry([$this->spec(0, StreamKind::Video, ['title_policy' => 'leave']), $this->spec(1, StreamKind::Text, ['forced' => $forced])]);
            self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('mp4', $entry, $record));
        }
    }

    /** @return iterable<string, array{string, string|null, bool, string}> */
    public static function serviceFlags(): iterable
    {
        yield 'on and reported on' => ['26.05', 'HI', true, TrackEditApplier::MODE_NOCHANGE];
        yield 'on and reported off' => ['26.05', null, true, TrackEditApplier::MODE_PROPS];
        yield 'off and reported off' => ['26.05', null, false, TrackEditApplier::MODE_NOCHANGE];
        yield 'off and reported on' => ['26.05', 'HI', false, TrackEditApplier::MODE_PROPS];
        yield 'off and not reported' => ['24.06', null, false, TrackEditApplier::MODE_PROPS];
    }

    /** A flag the file already carries is no change, so SDH Flag writes a file once. */
    #[DataProvider('serviceFlags')]
    public function testAReportedFlagThatAlreadyMatchesIsNoChange(string $version, ?string $serviceKind, bool $planned, string $expected): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, mediainfoVersion: $version),
            textTracks: [new MediaInfoText(streamOrder: 0, trackId: 0, uniqueId: '1000', title: '', language: 'en', serviceKind: $serviceKind, default: false, forced: false)],
        );

        self::assertSame($expected, $this->applier()->decideMode('mkv', $this->entry([$this->spec(0, StreamKind::Text, ['hearing' => $planned])]), $record));
    }

    /** @return iterable<string, array{array<string, bool>, array<string, bool>, list<string>}> */
    public static function unreportedFlags(): iterable
    {
        $off = ['enabled' => true, 'hearing_impaired' => false, 'visual_impaired' => false, 'commentary' => false, 'original' => false];
        yield 'SDH on, and the file has it on' => [['hearing' => true], ['hearing_impaired' => true] + $off, []];
        yield 'SDH on, and the file has it off' => [['hearing' => true], $off, ['setTrackHearingImpaired']];
        yield 'SDH off, and the file has it off' => [['hearing' => false], $off, []];
        yield 'SDH off, and the file has it on' => [['hearing' => false], ['hearing_impaired' => true] + $off, ['setTrackHearingImpaired']];
        yield 'Commentary on, and the file has it on' => [['commentary' => true], ['commentary' => true] + $off, []];
        yield 'Commentary on, and the file has it off' => [['commentary' => true], $off, ['setTrackCommentary']];
        yield 'Audio Description on, and the file has it on' => [['visual' => true], ['visual_impaired' => true] + $off, []];
        yield 'Original on, and the file has it on' => [['original' => true], ['original' => true] + $off, []];
        yield 'Enabled on, and the file has it on' => [['enabled' => true], $off, []];
        yield 'Enabled off, and the file has it on' => [['enabled' => false], $off, ['setTrackEnabled']];
        yield 'Enabled off, and the file has it off' => [['enabled' => false], ['enabled' => false] + $off, []];
        yield 'SDH and Commentary on, and the file has only SDH' => [['hearing' => true, 'commentary' => true], ['hearing_impaired' => true] + $off, ['setTrackCommentary']];
    }

    /**
     * MediaInfo before 26.05 reports none of these flags of a Matroska track, and no MediaInfo
     * reports the Enabled flag, so the file itself is read before an edit that writes one. A flag
     * the file already has as the edit wants it is not written again, so a schedule or a trigger
     * changes the file once and then leaves it as it is.
     *
     * @param array<string, bool> $planned
     * @param array<string, bool> $inTheFile
     * @param list<string> $written
     */
    #[DataProvider('unreportedFlags')]
    public function testAFlagMediaInfoDoesNotReportIsReadFromTheFileBeforeItIsWritten(array $planned, array $inTheFile, array $written): void
    {
        $record = self::recordOfMediaInfoBeforeTheFlags();
        $setters = ['setTrackHearingImpaired', 'setTrackVisualImpaired', 'setTrackCommentary', 'setTrackOriginal', 'setTrackEnabled'];
        $processor = $this->createMock(MkvPropEditProcessor::class);
        foreach ($setters as $setter) {
            $processor->expects(in_array($setter, $written, true) ? self::once() : self::never())->method($setter);
        }
        $processor->expects($written === [] ? self::never() : self::once())->method('applyTrackProperties')->willReturn(Result::successWithObject(new \stdClass()));
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray(['1000' => ['title' => '', 'language' => 'eng', 'language_ietf' => 'en', 'default' => false, 'forced' => false] + $inTheFile]));

        $result = $this->applierWith($processor, $recorder)->apply(self::mkvItem(), $this->entry([$this->spec(0, StreamKind::Text, $planned)], $record), $record, false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($written === [] ? TrackEditDisposition::Completed : TrackEditDisposition::Changed, $result->getValue());
    }

    /** A dry run reads the file too, so it says what the run would do. */
    public function testADryRunReadsTheUnreportedFlagsOfTheFileToo(): void
    {
        $record = self::recordOfMediaInfoBeforeTheFlags();
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray(['1000' => ['enabled' => true, 'hearing_impaired' => true, 'visual_impaired' => false, 'commentary' => false, 'original' => false]]));
        $applier = $this->applierWith(self::createStub(MkvPropEditProcessor::class), $recorder);

        $already = $applier->apply(self::mkvItem(), $this->entry([$this->spec(0, StreamKind::Text, ['hearing' => true])], $record), $record, true);

        self::assertSame(TrackEditDisposition::Completed, $already->getValue());
    }

    /** A file whose flags cannot be read is not edited, because the edit could not be told from no edit. */
    public function testAFileWhoseUnreportedFlagsCannotBeReadIsNotEdited(): void
    {
        $record = self::recordOfMediaInfoBeforeTheFlags();
        $processor = $this->createMock(MkvPropEditProcessor::class);
        $processor->expects(self::never())->method('applyTrackProperties');
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::commandFailure('mkvmerge did not answer'));

        $result = $this->applierWith($processor, $recorder)->apply(self::mkvItem(), $this->entry([$this->spec(0, StreamKind::Text, ['hearing' => true])], $record), $record, false);

        self::assertTrue($result->isFailure());
    }

    /** One subtitle track, read by a MediaInfo that reports no service flag of a Matroska track. */
    private static function recordOfMediaInfoBeforeTheFlags(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, mediainfoVersion: '25.04'),
            textTracks: [new MediaInfoText(streamOrder: 0, trackId: 0, uniqueId: '1000', title: '', language: 'en', default: false, forced: false)],
        );
    }

    private function applierWith(MkvPropEditProcessor $processor, TrackPropertyRecorder $recorder): TrackEditApplier
    {
        return new TrackEditApplier(
            $processor,
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $recorder,
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
    }

    private static function mkvItem(): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('mkv');
        $item->method('getRealPath')->willReturn('/x/x.mkv');

        return $item;
    }

    /** @return iterable<string, array{string, string}> */
    public static function mp4Languages(): iterable
    {
        yield 'two letters' => ['en', 'eng'];
        yield 'regional' => ['en-US', 'eng'];
        yield 'three letters' => ['jpn', 'jpn'];
        yield 'Filipino' => ['fil', 'fil'];
        yield 'Tagalog' => ['tl', 'tgl'];
        yield 'no language' => ['und', 'und'];
        yield 'multiple' => ['mul', 'mul'];
    }

    /** ffmpeg drops a two-letter or regional language from an MP4, which leaves the track with none. */
    #[DataProvider('mp4Languages')]
    public function testAnMp4TakesTheThreeLetterLanguage(string $language, string $expected): void
    {
        $args = $this->applier()->buildFfmpegArgs($this->entry([$this->spec(1, StreamKind::Audio, ['language' => $language])]));

        self::assertContains('language=' . $expected, $args);
    }

    /** A plan keeps tracks by name, so a track the file gained since would be dropped unasked. */
    public function testAFileThatGainedATrackSinceThePlanIsNotWritten(): void
    {
        $props = self::createMock(MkvPropEditProcessor::class);
        $props->expects(self::never())->method('applyTrackProperties');
        $merge = self::createMock(MkvMergeProcessor::class);
        $merge->expects(self::never())->method('remux');
        $applier = new TrackEditApplier($props, $merge, self::createStub(FfmpegProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('mkv');
        $entry = new TrackEditEntry(1, 'x.mkv', 'mkv', [$this->spec(0, StreamKind::Video), $this->spec(1, StreamKind::Audio)], [
            new TrackSourceRef(0, '1000', StreamKind::Video, 'en', ''),
            new TrackSourceRef(1, '1001', StreamKind::Audio, 'en', ''),
        ]);

        $result = $applier->apply($item, $entry, $this->sourceRecord(), false);

        self::assertSame(TrackSourceMatcher::OTHER_COUNT, $result->getMessage());
    }

    /**
     * A track with no UID is named by its position, the stream order counted from 1, so a flag or
     * name edit stays in place as the Edit Tracks manual says, and no new file is written. A
     * compiled plan stores a missing UID as null.
     */
    public function testATrackWithNoUidIsEditedInPlaceByItsPosition(): void
    {
        $props = self::createMock(MkvPropEditProcessor::class);
        $props->expects(self::once())->method('setTrackTitle')->with('#2', 'Surround');
        $props->expects(self::once())->method('applyTrackProperties')->willReturn(Result::successWithObject(new \stdClass()));
        $merge = self::createMock(MkvMergeProcessor::class);
        $merge->expects(self::never())->method('remux');
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray(['#2' => ['title' => null]]));
        $applier = new TrackEditApplier($props, $merge, self::createStub(FfmpegProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $recorder, new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 1, language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 2, title: '', language: 'en', default: true, forced: false)],
        );
        $audio = new TrackSpec(1, null, StreamKind::Audio, null, new TrackTitleEdit('set', 'Surround'), []);
        $video = new TrackSpec(0, null, StreamKind::Video, null, new TrackTitleEdit('leave'), []);

        $result = $applier->apply(self::mkvItem(), $this->entry([$video, $audio], $record), $record, false);

        self::assertSame(TrackEditDisposition::Changed, $result->getValue(), $result->getMessage());
    }

    /** A track with a UID is still named by it, as before. */
    public function testATrackWithAUidIsStillEditedByItsUid(): void
    {
        $props = self::createMock(MkvPropEditProcessor::class);
        $props->expects(self::once())->method('setTrackTitle')->with('1001', 'Surround');
        $props->method('applyTrackProperties')->willReturn(Result::successWithObject(new \stdClass()));
        $spec = new TrackSpec(1, '1001', StreamKind::Audio, null, new TrackTitleEdit('set', 'Surround'), []);
        $video = new TrackSpec(0, '1000', StreamKind::Video, null, new TrackTitleEdit('leave'), []);
        $text = new TrackSpec(2, '1002', StreamKind::Text, null, new TrackTitleEdit('leave'), []);

        $result = $this->applierWith($props, self::trackRecorder())->apply(self::mkvItem(), $this->entry([$video, $spec, $text]), $this->sourceRecord(), true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testSoleMp4DefaultOffIsSkippedWithoutCallingFfmpeg(): void
    {
        $ffmpeg = self::createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::never())->method('applyTrackEdits');
        $applier = new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            $ffmpeg,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('mp4');
        $entry = new TrackEditEntry(1, 'movie.mp4', 'mkv', [
            $this->spec(0, StreamKind::Video), $this->spec(1, StreamKind::Audio, ['default' => false]),
        ], PlanSource::of($this->sourceRecord()));
        $result = $applier->apply($item, $entry, $this->sourceRecord(), false, offersConversion: true);
        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, $result->getValue());
        self::assertStringContainsString('Convert Unsupported Videos to MKV', $result->getMessage());
        $this->assertNormalResult($result, NameMark::fromStars('An MP4 cannot hold this edit, because it needs a *Default* audio track. Turn on *Convert Unsupported Videos to MKV* to edit it.'));
    }

    /**
     * A task without Convert Unsupported Videos to MKV, such as Mark Commentary Tracks, says why it
     * skips in its own words, so the applier's sentence that names the option goes to the debug
     * level there, for an MP4 that would lose its Default track and a MOV that cannot hold a flag.
     */
    public function testARefusalThatNamesTheConvertOptionIsDebugForATaskWithoutIt(): void
    {
        $applier = new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
        $levels = [];
        foreach (['mp4' => ['default' => false], 'mov' => ['commentary' => true]] as $extension => $flags) {
            $item = self::createStub(TaskRunFile::class);
            $item->method('getExtension')->willReturn($extension);
            $entry = new TrackEditEntry(1, 'movie.' . $extension, $extension, [
                $this->spec(0, StreamKind::Video), $this->spec(1, StreamKind::Audio, $flags),
            ], PlanSource::of($this->sourceRecord()));
            $result = $applier->apply($item, $entry, $this->sourceRecord(), false);
            $levels[$extension] = [$result->getValue(), $result->getLogLevel()];
        }

        self::assertSame([
            'mp4' => [\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, \App\Core\Models\LogLevel::Debug],
            'mov' => [\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, \App\Core\Models\LogLevel::Debug],
        ], $levels);
    }

    public function testReorderedMp4PlanPassesDefaultsInOutputOrder(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, uniqueId: '1000')],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, uniqueId: '1001', default: true), new MediaInfoAudio(streamOrder: 5, uniqueId: '1005', default: false)],
        );
        $entry = new TrackEditEntry(1, 'movie.mp4', 'mp4', [
            $this->spec(0, StreamKind::Video), $this->spec(5, StreamKind::Audio, ['default' => true]), $this->spec(1, StreamKind::Audio, ['default' => false]),
        ], PlanSource::of($record));
        $ffmpeg = self::createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('applyTrackEdits')->with(
            self::isInstanceOf(TaskRunFile::class),
            self::anything(),
            [['kind' => 'video', 'default' => null], ['kind' => 'audio', 'default' => true], ['kind' => 'audio', 'default' => false]],
        )->willReturn(Result::success());
        $applier = new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            $ffmpeg,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('m4v');
        $result = $applier->apply($item, $entry, $record, false);
        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Tasks\TrackEdit\TrackEditDisposition::Changed, $result->getValue());
    }

    public function testConformingMkvIsNoChange(): void
    {
        // Same set, same order, same props to no change.
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(2, StreamKind::Text, ['title_policy' => 'leave', 'default' => false]),
        ]);
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mkv', $entry, $this->sourceRecord()));
    }

    public function testDroppedTrackTriggersRemux(): void
    {
        // Drop the subtitle to structural to remux.
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true]),
        ]);
        self::assertSame(TrackEditApplier::MODE_REMUX, $this->applier()->decideMode('mkv', $entry, $this->sourceRecord()));
    }

    public function testReorderTriggersRemux(): void
    {
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(2, StreamKind::Text, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true]),
        ]);
        self::assertSame(TrackEditApplier::MODE_REMUX, $this->applier()->decideMode('mkv', $entry, $this->sourceRecord()));
    }

    public function testFlagChangeTriggersProps(): void
    {
        // Same set + order, but flip the audio default flag to props-only.
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave', 'default' => false]),
            $this->spec(2, StreamKind::Text, ['title_policy' => 'leave', 'default' => true]),
        ]);
        self::assertSame(TrackEditApplier::MODE_PROPS, $this->applier()->decideMode('mkv', $entry, $this->sourceRecord()));
    }

    // language: raw region preservation + change detection

    /** @return list<TrackSpec> conforming set/order/flags, only the audio language varies */
    private function conformingSpecs(string $audioLanguage): array
    {
        return [
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave', 'default' => true]),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave', 'default' => true, 'language' => $audioLanguage]),
            $this->spec(2, StreamKind::Text, ['title_policy' => 'leave', 'default' => false, 'language' => 'en']),
        ];
    }

    private function recordWithAudioLang(?string $raw, ?string $normalized): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: $raw, languageNormalized: $normalized, default: true, forced: false)],
            textTracks : [new MediaInfoText(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'en', default: false, forced: false)],
        );
    }

    public function testModalRegionalLanguageMatchingRawIsNoChange(): void
    {
        // File audio is en-US (raw) / en (normalized); the modal pre-fills and
        // re-submits the raw en-US to must NOT be seen as a change (no version churn).
        $entry = $this->entry($this->conformingSpecs('en-US'));
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mkv', $entry, $this->recordWithAudioLang('en-US', 'en')));
    }

    public function testPlannerNormalizedLanguageMatchesRegionalSourceIsNoChange(): void
    {
        // Planner-style spec carries the normalized 'en' against an en-US file to
        // still no change, so scheduled edit-tracks never strips the region.
        $entry = $this->entry($this->conformingSpecs('en'));
        self::assertSame(TrackEditApplier::MODE_NOCHANGE, $this->applier()->decideMode('mkv', $entry, $this->recordWithAudioLang('en-US', 'en')));
    }

    public function testRegionChangeIsDetectedAsPropsEdit(): void
    {
        // A deliberate en-US to en-GB switch is a real change and must register.
        $entry = $this->entry($this->conformingSpecs('en-GB'));
        self::assertSame(TrackEditApplier::MODE_PROPS, $this->applier()->decideMode('mkv', $entry, $this->recordWithAudioLang('en-US', 'en')));
    }

    public function testRegionalLanguageWritesIetfAndBaseViaMkvpropedit(): void
    {
        // A base-'en' file switched to regional 'en-US' must emit BOTH
        // language-ietf=en-US (region) and language=en (base) for the audio uid.
        $processor = $this->createMock(MkvPropEditProcessor::class);
        $processor->expects(self::once())->method('setTrackLanguageIetf')->with('1001', 'en-US');
        $processor->expects(self::once())->method('setTrackLanguage')->with('1001', 'en');
        $processor->method('applyTrackProperties')->willReturn(Result::successWithObject(new \stdClass()));

        $applier = new TrackEditApplier(
            $processor,
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );

        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn('mkv');
        $item->method('getRealPath')->willReturn('/x/x.mkv');

        $entry = $this->entry($this->conformingSpecs('en-US'), $this->recordWithAudioLang('en', 'en'));
        $result = $applier->apply($item, $entry, $this->recordWithAudioLang('en', 'en'), true);

        self::assertTrue($result->isSuccess());
    }

    // buildMkvMergeArgs

    public function testMkvMergeArgsReorderAndKeepList(): void
    {
        // Keep video(0) + audio(1); drop subtitle. Order: video, audio.
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Audio, ['title' => 'English', 'default' => true, 'language' => 'en']),
        ]);
        $args = $this->applier()->buildMkvMergeArgs($entry);

        self::assertSame(['0:0', '0:1'], $args['order']);
        // video kept = [0], audio kept = [1]; no subtitles kept
        self::assertContains('--video-tracks', $args['preInput']);
        self::assertContains('--audio-tracks', $args['preInput']);
        self::assertContains('1', $args['preInput']);
        self::assertContains('--no-subtitles', $args['preInput']);
        // per-track default flag for the audio
        self::assertContains('1:1', $args['preInput']); // --default-track-flag 1:1
    }

    // buildFfmpegArgs

    public function testFfmpegArgsMapDispositionMetadata(): void
    {
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Audio, ['title' => 'English 5.1', 'default' => true, 'language' => 'eng']),
        ]);
        $args = $this->applier()->buildFfmpegArgs($entry);

        // maps in order
        self::assertSame('-map', $args[0]);
        self::assertSame('0:0', $args[1]);
        self::assertSame('-map', $args[2]);
        self::assertSame('0:1', $args[3]);
        // audio (output index 1) default disposition + metadata present
        self::assertContains('-disposition:1', $args);
        self::assertContains('+default', $args);
        self::assertContains('-metadata:s:1', $args);
        // Raw, not shell-escaped: these are argv elements handed to proc_open, so a
        // quote would become part of the metadata value rather than syntax around it.
        self::assertContains('title=English 5.1', $args);
        self::assertContains('language=eng', $args);
        self::assertContains('mp4', $args);
    }

    /**
     * A flag the plan leaves is never named, so ffmpeg keeps the source's value for it.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function ffmpegDispositionDecisions(): iterable
    {
        yield 'on' => [['forced' => true], '+forced'];
        yield 'off' => [['default' => false], '-default'];
        yield 'two' => [['default' => true, 'commentary' => false], '+default-comment'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('ffmpegDispositionDecisions')]
    public function testFfmpegDispositionNamesOnlyTheEditedFlags(array $options, string $expected): void
    {
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave'] + $options),
        ]);

        $args = $this->applier()->buildFfmpegArgs($entry);
        $dispositionIndex = array_search('-disposition:1', $args, true);

        self::assertIsInt($dispositionIndex);
        self::assertSame($expected, $args[$dispositionIndex + 1]);
        self::assertNotContains('-disposition:0', $args);
    }

    /** The report names the tracks a plan leaves out, in file order, and nothing it keeps. */
    public function testDroppedTracksAreTheSourceTracksThePlanLeavesOut(): void
    {
        $entry = $this->entry([
            $this->spec(0, StreamKind::Video, ['title_policy' => 'leave']),
            $this->spec(1, StreamKind::Audio, ['title_policy' => 'leave']),
        ]);

        self::assertSame(
            [['type' => StreamKind::Text, 'language' => 'en', 'title' => '']],
            $this->applier()->droppedTracks($entry, $this->sourceRecord()),
        );
    }

    private static function trackRecorder(): TrackPropertyRecorder
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return $recorder;
    }
}
