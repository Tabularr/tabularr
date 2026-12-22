<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\PlanSource;

/**
 * The three argument builders. {@see TrackEditApplier::buildFfmpegArgs()}, the
 * mkvpropedit setter queue behind `apply()`, and the source-inventory gate that runs
 * before either. Graded element by element.
 *
 * An Infection run measured 178 escaped mutants in `TrackEditApplier`, concentrated in exactly
 * these three, and named the reason: their only observable output is a list nothing
 * asserted element-wise. `TrackEditApplierTest` reaches the ffmpeg argv with
 * `assertContains()`, which cannot see a dropped `-map`, a swapped output index, a
 * reordered disposition token or a setter that fired when it should not have. And each
 * of those is a differently-edited file, not a cosmetic difference.
 *
 * So every test here builds a case where each field carries a distinct value and then
 * compares the whole list with `assertSame()`: the full argv for ffmpeg, and for
 * mkvpropedit the full ordered sequence of setter calls the applier makes on the
 * processor (the processor turns each one into `--set <property>=<value>` at a fixed
 * position, so the call sequence *is* the argument list at this seam).
 */
final class TrackEditApplierArgumentBuildersTest extends TestCase
{
    public function testMkvMergeArgumentsPreserveEveryIndependentFlagAndTitle(): void
    {
        $entry = $this->entry([$this->spec(1, StreamKind::Audio, 'fr', new TrackTitleEdit('append_if_missing', 'Commentary'), [
            'default' => TrackFlagEdit::Off, 'forced' => TrackFlagEdit::On, 'enabled' => TrackFlagEdit::Off,
            'hearing_impaired' => TrackFlagEdit::On, 'visual_impaired' => TrackFlagEdit::Off,
            'commentary' => TrackFlagEdit::On, 'original' => TrackFlagEdit::Off,
        ])]);
        self::assertSame([
            'preInput' => ['--no-video', '--audio-tracks', '1', '--no-subtitles', '--default-track-flag', '1:0', '--forced-display-flag', '1:1', '--track-enabled-flag', '1:0', '--language', '1:fr', '--track-name', '1:Director Commentary', '--hearing-impaired-flag', '1:1', '--visual-impaired-flag', '1:0', '--commentary-flag', '1:1', '--original-flag', '1:0'],
            'order' => ['0:1'],
        ], $this->applier()->buildMkvMergeArgs($entry, $this->sourceRecord()));
    }

    /**
     * A dropped second video track, such as an MJPEG cover stored as a track, is left out
     * of the video keep-list. Without that list mkvmerge copies every video track and
     * appends the dropped one after the `--track-order` tracks.
     */
    public function testMkvMergeArgumentsDropAnUnlistedVideoTrack(): void
    {
        $entry = $this->entry([
            self::specFor(0, StreamKind::Video),
            self::specFor(1, StreamKind::Audio),
            self::specFor(2, StreamKind::Audio),
            self::specFor(3, StreamKind::Text),
            self::specFor(4, StreamKind::Text),
        ]);

        self::assertSame([
            'preInput' => ['--video-tracks', '0', '--audio-tracks', '1,2', '--subtitle-tracks', '3,4'],
            'order' => ['0:0', '0:1', '0:2', '0:3', '0:4'],
        ], $this->applier()->buildMkvMergeArgs($entry));
    }

    /** An in-place edit keeps no copy, so it reads the old values first and stores them after. */
    public function testAnEditReadsTheOldPropertiesFirstAndRecordsThemAfter(): void
    {
        $before = ['1001' => ['language' => 'eng']];
        $recorder = $this->createMock(TrackPropertyRecorder::class);
        $recorder->expects(self::once())->method('read')->with('/library/show/episode.mkv')->willReturnCallback(function () use ($before): Result {
            $this->calls[] = ['read'];

            return Result::successWithArray($before);
        });
        $recorder->expects(self::once())->method('recordEdit')->with(self::isInstanceOf(TaskRunFile::class), $before)->willReturnCallback(function (): void {
            $this->calls[] = ['recordEdit'];
        });

        $entry = $this->entry([self::specFor(0, StreamKind::Video), $this->spec(1, StreamKind::Audio, 'fr', new TrackTitleEdit('keep'), []), self::specFor(2, StreamKind::Text)]);
        $result = $this->applier($this->recordingPropEditProcessor(false), $recorder)->apply($this->item('mkv'), $entry, $this->sourceRecord(), false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['read'], ['applyTrackProperties'], ['recordEdit']], array_values(array_filter(
            $this->calls,
            static fn(array $call): bool => in_array($call[0], ['read', 'applyTrackProperties', 'recordEdit'], true),
        )));
    }

    public function testAFileThatCannotBeReadIsNotEdited(): void
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::commandFailure('mkvmerge said no'));

        $entry = $this->entry([self::specFor(0, StreamKind::Video), $this->spec(1, StreamKind::Audio, 'fr', new TrackTitleEdit('keep'), []), self::specFor(2, StreamKind::Text)]);
        $result = $this->applier($this->recordingPropEditProcessor(false), $recorder)->apply($this->item('mkv'), $entry, $this->sourceRecord(), false);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the tracks before the edit', $result->getMessage());
        self::assertNotContains(['applyTrackProperties'], $this->calls);
    }

    public function testADryRunReadsAndRecordsNothing(): void
    {
        $recorder = $this->createMock(TrackPropertyRecorder::class);
        $recorder->expects(self::never())->method('read');
        $recorder->expects(self::never())->method('recordEdit');

        $entry = $this->entry([self::specFor(0, StreamKind::Video), $this->spec(1, StreamKind::Audio, 'fr', new TrackTitleEdit('keep'), []), self::specFor(2, StreamKind::Text)]);
        $result = $this->applier($this->recordingPropEditProcessor(true), $recorder)->apply($this->item('mkv'), $entry, $this->sourceRecord(), true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testMultiplePropertyChangesAccumulateBeforeApplying(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, 'fr', new TrackTitleEdit('set', 'French'), ['default' => TrackFlagEdit::Off]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(\App\Tasks\TrackEdit\TrackEditDisposition::Changed, $result->getValue());
        self::assertSame([
            ['clearTrackArguments'], ['setIsDryRun', false], ['setTrackTitle', '1001', 'French'],
            ['setTrackLanguage', '1001', 'fr'], ['setTrackDefault', '1001', false], ['applyTrackProperties'],
        ], $this->calls);
    }

    /**
 * Ordered record of every call the applier made on the mkvpropedit processor.
 *
 * @var list<array{0: string, 1?: string|bool, 2?: string|bool}>
 */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
    }

    // =====================================================================
    // buildFfmpegArgs(). The whole argv, element by element
    // =====================================================================

    /**
 * One recipe touching every field the builder reads, with a distinct value in each,
 * and the entry order deliberately different from the source stream order so the
 * output index (`-disposition:N`, `-metadata:s:N`) cannot be confused with the source
 * index (`-map 0:N`). Swapping those two writes the metadata onto the wrong stream.
 */
    public function testTheFfmpegArgvIsExactForARecipeTouchingEveryField(): void
    {
        $entry = $this->entry([
            // output 0 from source 2
            $this->spec(2, StreamKind::Text, 'fre', new TrackTitleEdit('set', 'Forced French'), [
                'default' => TrackFlagEdit::Off,
                'forced' => TrackFlagEdit::On,
                'hearing_impaired' => TrackFlagEdit::Off,
                'visual_impaired' => TrackFlagEdit::On,
                'commentary' => TrackFlagEdit::Off,
                'original' => TrackFlagEdit::On,
            ]),
            // output 1 from source 0; nothing edited at all, so it contributes its map and its own title
            $this->spec(0, StreamKind::Video, null, new TrackTitleEdit('leave'), []),
            // output 2 from source 1
            $this->spec(1, StreamKind::Audio, 'ger', new TrackTitleEdit('append_if_missing', 'Commentary'), [
                'default' => TrackFlagEdit::On,
                'forced' => TrackFlagEdit::Off,
                'hearing_impaired' => TrackFlagEdit::On,
                'visual_impaired' => TrackFlagEdit::Off,
                'commentary' => TrackFlagEdit::On,
                'original' => TrackFlagEdit::Off,
            ]),
        ]);

        $args = $this->applier()->buildFfmpegArgs($entry, $this->sourceRecord());

        self::assertSame([
            '-map', '0:2',
            '-map', '0:0',
            '-map', '0:1',
            '-disposition:0', '-default+forced-hearing_impaired+visual_impaired-comment+original',
            '-metadata:s:0', 'title=Forced French', '-metadata:s:0', 'handler_name=',
            '-metadata:s:0', 'language=fre',
            '-disposition:2', '+default-forced+hearing_impaired-visual_impaired+comment-original',
            // append_if_missing reads the SOURCE title out of the record. 'Director'.
            '-metadata:s:2', 'title=Director Commentary', '-metadata:s:2', 'handler_name=',
            '-metadata:s:2', 'language=ger',
            '-f', 'mp4',
        ], $args);
    }

    /**
 * Every flag explicitly off removes each one by name. An absolute `0` would also clear
 * flags the plan never names, such as dub or captions.
 */
    public function testEveryFlagClearedRemovesEachFlagByName(): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('leave'), [
                'default' => TrackFlagEdit::Off,
                'forced' => TrackFlagEdit::Off,
                'hearing_impaired' => TrackFlagEdit::Off,
                'visual_impaired' => TrackFlagEdit::Off,
                'commentary' => TrackFlagEdit::Off,
                'original' => TrackFlagEdit::Off,
            ]),
        ]);

        self::assertSame(
            ['-map', '0:1', '-disposition:0', '-default-forced-hearing_impaired-visual_impaired-comment-original', '-f', 'mp4'],
            $this->applier()->buildFfmpegArgs($entry, $this->sourceRecord()),
        );
    }

    /**
 * With no record the builder still emits a complete, well-formed
 * argv. The source title reads as empty rather than the mapper being consulted.
 */
    public function testWithoutASourceRecordTheTitleIsBuiltFromAnEmptyCurrentValue(): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, 'eng', new TrackTitleEdit('append_if_missing', 'Commentary'), []),
        ]);

        self::assertSame([
            '-map', '0:1',
            '-metadata:s:0', 'title=Commentary', '-metadata:s:0', 'handler_name=',
            '-metadata:s:0', 'language=eng',
            '-f', 'mp4',
        ], $this->applier()->buildFfmpegArgs($entry));
    }

    /** A MOV is written by ffmpeg's `mov` muxer, so the copy stays a QuickTime file, and an M4V by the `mp4` one. */
    public function testEachContainerOfTheMp4FamilyNamesItsOwnMuxer(): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, 'eng', new TrackTitleEdit('leave', ''), []),
        ]);

        self::assertSame(['-map', '0:1', '-metadata:s:0', 'language=eng', '-f', 'mov'], $this->applier()->buildFfmpegArgs($entry, null, 'mov'));
        self::assertSame(['-map', '0:1', '-metadata:s:0', 'language=eng', '-f', 'mp4'], $this->applier()->buildFfmpegArgs($entry, null, 'm4v'));
    }

    /**
 * `Leave` on an MP4 disposition means *preserve*. A stream copy starts from the source's
 * disposition, so the argument names the one edited flag alone, and ffmpeg keeps the other
 * five whatever they are. MediaInfo reports no forced state for an MP4 track, so naming a
 * flag the plan leaves would have to guess it.
 *
 * @return iterable<string, array{string, TrackFlagEdit, string}>
 */
    public static function soleFlagEdits(): iterable
    {
        foreach ([
            'default' => 'default',
            'forced' => 'forced',
            'hearing_impaired' => 'hearing_impaired',
            'visual_impaired' => 'visual_impaired',
            'commentary' => 'comment',
            'original' => 'original',
        ] as $flag => $token) {
            yield $flag . ' on' => [$flag, TrackFlagEdit::On, '+' . $token];
            yield $flag . ' off' => [$flag, TrackFlagEdit::Off, '-' . $token];
        }
    }

    #[DataProvider('soleFlagEdits')]
    public function testASoleFlagEditNamesThatFlagAlone(string $flag, TrackFlagEdit $edit, string $expected): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('leave'), [$flag => $edit]),
        ]);

        self::assertSame(
            ['-map', '0:1', '-disposition:0', $expected, '-f', 'mp4'],
            $this->applier()->buildFfmpegArgs($entry, $this->sourceRecord()),
        );
    }

    /**
 * With no edit at all there is no disposition argument. Not an empty one. Emitting
 * `-disposition:0 0` here would clear every flag on a stream the recipe never asked
 * to touch.
 */
    public function testATrackWithNoFlagEditGetsNoDispositionArgumentAtAll(): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('leave'), []),
        ]);

        self::assertSame(
            ['-map', '0:1', '-f', 'mp4'],
            $this->applier()->buildFfmpegArgs($entry, $this->sourceRecord()),
        );
    }

    // =====================================================================
    // The mkvpropedit setter queue. The whole ordered call sequence
    // =====================================================================

    /**
 * The full queue for a track whose every property differs from the source. The order
 * is the file's own: title, language, then the seven flags. A regional tag writes
 * BOTH `language-ietf` (the full tag) and `language` (the lower-cased primary
 * subtag), because the legacy element cannot hold a region.
 */
    public function testEveryDifferingPropertyIsQueuedOnceInTheFileOrder(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, 'PT-BR', new TrackTitleEdit('set', 'Portuguese'), [
            'default' => TrackFlagEdit::Off,
            'forced' => TrackFlagEdit::On,
            'enabled' => TrackFlagEdit::On,
            'hearing_impaired' => TrackFlagEdit::On,
            'visual_impaired' => TrackFlagEdit::On,
            'commentary' => TrackFlagEdit::On,
            'original' => TrackFlagEdit::On,
        ]));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'Portuguese'],
            ['setTrackLanguageIetf', '1001', 'PT-BR'],
            ['setTrackLanguage', '1001', 'pt'],
            ['setTrackDefault', '1001', false],
            ['setTrackForced', '1001', true],
            ['setTrackEnabled', '1001', true],
            ['setTrackHearingImpaired', '1001', true],
            ['setTrackVisualImpaired', '1001', true],
            ['setTrackCommentary', '1001', true],
            ['setTrackOriginal', '1001', true],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * A plain (non-regional) language writes the legacy element only. One setter, not
 * the IETF pair.
 */
    public function testAPlainLanguageWritesTheLegacyElementAlone(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, 'ger', new TrackTitleEdit('set', 'German'), []));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'German'],
            ['setTrackLanguage', '1001', 'ger'],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * A `Leave` flag queues nothing. Left to itself, a dropped early-out would queue
 * `flag-<name>=0` for all seven. Writing every unmentioned flag off on a file the
 * recipe only asked to retitle.
 */
    public function testATitleOnlyEditQueuesNothingElse(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Retitled'), []));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'Retitled'],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * A flag stated explicitly but already holding that value in the source is not an
 * edit. This is the *other* early-out in `queueKnownFlag()`. The source comparison,
 * as opposed to the `Leave` check above. And only `default`/`forced` have a source
 * value to compare against.
 */
    public function testAFlagAlreadyMatchingTheSourceQueuesNoSetter(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Retitled'), [
            // source audio 1 is default=true, forced=false
            'default' => TrackFlagEdit::On,
            'forced' => TrackFlagEdit::Off,
        ]));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'Retitled'],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * One case per flag: with the title as the only other edit, each flag must queue its
 * own setter and no other's. A setter wired to the wrong flag writes the wrong
 * property, which no count of queued edits can see.
 *
 * @return iterable<string, array{string, TrackFlagEdit, string, bool}>
 */
    public static function perFlagSetters(): iterable
    {
        yield 'default' => ['default', TrackFlagEdit::Off, 'setTrackDefault', false];
        yield 'forced' => ['forced', TrackFlagEdit::On, 'setTrackForced', true];
        yield 'enabled' => ['enabled', TrackFlagEdit::Off, 'setTrackEnabled', false];
        yield 'hearing_impaired' => ['hearing_impaired', TrackFlagEdit::On, 'setTrackHearingImpaired', true];
        yield 'visual_impaired' => ['visual_impaired', TrackFlagEdit::Off, 'setTrackVisualImpaired', false];
        yield 'commentary' => ['commentary', TrackFlagEdit::On, 'setTrackCommentary', true];
        yield 'original' => ['original', TrackFlagEdit::Off, 'setTrackOriginal', false];
    }

    #[DataProvider('perFlagSetters')]
    public function testEachFlagEditQueuesOnlyItsOwnSetter(string $flag, TrackFlagEdit $edit, string $setter, bool $value): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Retitled'), [$flag => $edit]));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'Retitled'],
            [$setter, '1001', $value],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * A known flag whose source value it matches sits beside one that differs: the
 * matching one is skipped and the differing one is queued, with nothing else.
 */
    public function testOneKnownFlagEditAloneReachesMkvpropedit(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('leave'), [
            'default' => TrackFlagEdit::Off,
        ]));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackDefault', '1001', false],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /**
 * Two unknown-state flags edited beside a title change. The three that stay `Leave`
 * must contribute nothing. Neither a setter nor a place in the queue count.
 */
    public function testTwoUnknownFlagEditsQueueBesideTheTitleAndNothingElse(): void
    {
        $result = $this->applyProps($this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Retitled'), [
            'enabled' => TrackFlagEdit::On,
            'commentary' => TrackFlagEdit::On,
        ]));

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', false],
            ['setTrackTitle', '1001', 'Retitled'],
            ['setTrackEnabled', '1001', true],
            ['setTrackCommentary', '1001', true],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Track properties applied.', $result->getMessage());
    }

    /** A dry run still builds the whole queue. It is the processor that declines to run. */
    public function testADryRunQueuesTheSameSettersAndReportsTheDryRunOutcome(): void
    {
        $result = $this->applyProps(
            $this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Retitled'), []),
            dryRun: true,
        );

        self::assertSame([
            ['clearTrackArguments'],
            ['setIsDryRun', true],
            ['setTrackTitle', '1001', 'Retitled'],
            ['applyTrackProperties'],
        ], $this->calls);
        self::assertTrue($result->isSuccess());
        self::assertSame('Dry run: would edit track properties.', $result->getMessage());
    }

    // =====================================================================
    // validateSourceInventory(). The gate in front of both builders
    // =====================================================================

    /**
 * The last gate before a processor touches the file. Each case names the exact
 * refusal, because they are not interchangeable: an ambiguous *source* is a
 * mediainfo problem, a duplicate or unknown *plan* entry is a forged or stale plan.
 *
 * @return iterable<string, array{list<TrackSpec>, MediaInfoRecord, string}>
 */
    public static function refusedInventories(): iterable
    {
        yield 'a plan that drops every video stream' => [
            [self::specFor(1, StreamKind::Audio)],
            self::recordFor(),
            'A file keeps at least one video track. To keep only the audio, run Extract Audio.',
        ];
        yield 'a plan that drops every audio stream' => [
            [self::specFor(0, StreamKind::Video), self::specFor(2, StreamKind::Text)],
            self::recordFor(),
            'A file keeps at least one audio track. To keep only the video, run Extract Video.',
        ];
        yield 'a plan naming one source stream twice' => [
            [self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Audio), self::specFor(1, StreamKind::Audio)],
            self::recordFor(),
            sprintf(TrackSourceMatcher::REPEATED_TRACK, 1),
        ];
        yield 'a plan naming a stream the source does not have' => [
            [self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Audio), self::specFor(7, StreamKind::Text)],
            self::recordFor(),
            sprintf(TrackSourceMatcher::OTHER_TRACK, 7),
        ];
        yield 'a plan whose stream kind disagrees with the source' => [
            [self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Text), self::specFor(2, StreamKind::Audio)],
            self::recordFor(),
            sprintf(TrackSourceMatcher::OTHER_TRACK, 1),
        ];
        yield 'a plan whose UID disagrees with the source' => [
            [self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Audio, '9999')],
            self::recordFor(),
            sprintf(TrackSourceMatcher::OTHER_TRACK, 1),
        ];
        yield 'a source reporting two streams under one id' => [
            [self::specFor(0, StreamKind::Video)],
            new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
                audioTracks: [new MediaInfoAudio(streamOrder: 0, trackId: 0, uniqueId: '1001', title: '', language: 'en', default: true, forced: false)],
                textTracks : [],
            ),
            TrackSourceMatcher::SHARED_POSITION,
        ];
    }

    /**
 * @param list<TrackSpec> $tracks
 */
    #[DataProvider('refusedInventories')]
    public function testTheSourceInventoryGateRefusesWithItsOwnReason(array $tracks, MediaInfoRecord $record, string $message): void
    {
        $result = $this->applier()->apply($this->item('mkv'), $this->entry($tracks, $record), $record, false);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], $this->calls, 'Nothing may be queued once the inventory is refused.');
    }

    /**
 * The "must keep one" rule is scoped to kinds the source actually has. A file with
 * no video stream is not a plan that dropped one. Refusing it would make every
 * audio-only file unprocessable.
 *
 * @return iterable<string, array{MediaInfoRecord, list<TrackSpec>}>
 */
    public static function acceptedInventories(): iterable
    {
        yield 'a source with no video stream' => [
            new MediaInfoRecord(
                videoTracks: [],
                audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: true, forced: false)],
                textTracks : [new MediaInfoText(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'en', default: false, forced: false)],
            ),
            [self::specFor(1, StreamKind::Audio), self::specFor(2, StreamKind::Text)],
        ];
        yield 'a source with no audio stream' => [
            new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
                audioTracks: [],
                textTracks : [],
            ),
            [self::specFor(0, StreamKind::Video)],
        ];
        // A plan carrying no UID at all is legal. The UID check is a cross-check, not a
        // requirement, and the modal submits plans without one.
        yield 'a plan with no UID' => [self::recordFor(), [
            self::specFor(0, StreamKind::Video, null),
            self::specFor(1, StreamKind::Audio, null),
            self::specFor(2, StreamKind::Text, null),
        ]];
        yield 'a plan with an empty UID' => [self::recordFor(), [
            self::specFor(0, StreamKind::Video, ''),
            self::specFor(1, StreamKind::Audio, ''),
            self::specFor(2, StreamKind::Text, ''),
        ]];
        // The source is what is missing a UID here; the plan's own is then unverifiable
        // rather than wrong.
        yield 'a source with no UID' => [
            new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, language: 'en', default: true)],
                audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, title: '', language: 'en', default: true, forced: false)],
                textTracks : [],
            ),
            [self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Audio)],
        ];
    }

    /**
 * @param list<TrackSpec> $tracks
 */
    #[DataProvider('acceptedInventories')]
    public function testTheSourceInventoryGateAcceptsAConformingPlan(MediaInfoRecord $record, array $tracks): void
    {
        $result = $this->applier()->apply($this->item('mkv'), $this->entry($tracks, $record), $record, false);

        self::assertTrue($result->isSuccess());
    }

    /**
     * A MOV keeps a language only by the code of QuickTime's own table, so German is written as
     * `ger`, Dutch as `dut`, Chinese as `chi`, and Greek as `gre` there, where an MP4 takes the
     * `deu`, `nld`, `zho`, and `ell` FFmpeg's MOV muxer would write as no language.
     */
    #[DataProvider('quickTimeLanguages')]
    public function testAMovGetsTheLanguageCodeOfQuickTimesTable(string $language, string $inMov, string $inMp4): void
    {
        $entry = $this->entry([
            $this->spec(1, StreamKind::Audio, $language, new TrackTitleEdit('leave', ''), []),
        ]);

        self::assertSame(['-map', '0:1', '-metadata:s:0', 'language=' . $inMov, '-f', 'mov'], $this->applier()->buildFfmpegArgs($entry, null, 'mov'));
        self::assertSame(['-map', '0:1', '-metadata:s:0', 'language=' . $inMp4, '-f', 'mp4'], $this->applier()->buildFfmpegArgs($entry, null, 'mp4'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function quickTimeLanguages(): iterable
    {
        yield 'German' => ['de', 'ger', 'deu'];
        yield 'Dutch' => ['nl', 'dut', 'nld'];
        yield 'Chinese' => ['zh', 'chi', 'zho'];
        yield 'Greek' => ['el', 'gre', 'ell'];
        yield 'French' => ['fr', 'fra', 'fra'];
        yield 'Czech' => ['cs', 'ces', 'ces'];
        yield 'Swedish, whose code in the table is its own' => ['sv', 'sve', 'swe'];
        yield 'Irish, whose code in the table is its own' => ['ga', 'iri', 'gle'];
        yield 'a regional tag' => ['de-AT', 'ger', 'deu'];
        yield 'a three-letter code' => ['deu', 'ger', 'deu'];
        yield 'English' => ['en', 'eng', 'eng'];
    }

    /**
     * An edit that needs a language QuickTime's table does not hold, or a flag a MOV cannot hold,
     * leaves the MOV as it is, with the reason, and is one that only an MKV holds.
     *
     * @param array<string, TrackFlagEdit> $flags
     */
    #[DataProvider('editsAMovCannotHold')]
    public function testAMovIsNotEditedWhenItCannotHoldTheEdit(?string $language, array $flags, string $reason): void
    {
        $entry = $this->entry([
            self::specFor(0, StreamKind::Video),
            $this->spec(1, StreamKind::Audio, $language, new TrackTitleEdit('set', 'Second'), $flags),
            $this->spec(2, StreamKind::Text, null, new TrackTitleEdit('leave'), ['default' => TrackFlagEdit::On]),
        ]);

        $result = $this->applier()->apply($this->item('mov'), $entry, $this->sourceRecord(), false);

        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, $result->getValue());
        self::assertSame(NameMark::fromStars('A MOV file cannot hold this edit, because it cannot hold ' . $reason . '. Turn on *Convert Unsupported Videos to MKV* to edit it.'), $result->getMessage());
        self::assertTrue($this->applier()->needsMkv('mov', $entry, $this->sourceRecord()));
        self::assertFalse($this->applier()->needsMkv('mp4', $entry, $this->sourceRecord()), 'An MP4 holds the edit.');
    }

    /** @return iterable<string, array{?string, array<string, TrackFlagEdit>, string}> */
    public static function editsAMovCannotHold(): iterable
    {
        yield 'Zulu' => ['zu', [], 'the language Zulu'];
        yield 'Filipino, which Tabularr names Tagalog' => ['fil', [], 'the language code "fil"'];
        yield 'Croatian, whose entry in the table no code matches' => ['hr', [], 'the language Croatian'];
        yield 'the Commentary flag' => [null, ['commentary' => TrackFlagEdit::On], 'the *Commentary* flag'];
        yield 'the Forced flag' => [null, ['forced' => TrackFlagEdit::On], 'the *Forced* flag'];
        yield 'the Hearing Impaired flag' => [null, ['hearing_impaired' => TrackFlagEdit::On], 'the *Hearing Impaired (SDH)* flag'];
        yield 'the Visually Impaired flag' => [null, ['visual_impaired' => TrackFlagEdit::On], 'the *Visually Impaired (AD)* flag'];
    }

    /**
     * No video of the MP4 family keeps the Original flag, because FFmpeg's MP4 and MOV muxers write
     * none, so an edit that sets it leaves an MP4, an M4V, and a MOV as they are, with the reason in
     * the file's own container, and is one that only an MKV holds.
     */
    #[DataProvider('mp4Family')]
    public function testNoVideoOfTheMp4FamilyIsEditedToHoldTheOriginalFlag(string $container, string $file): void
    {
        $entry = $this->entry([
            self::specFor(0, StreamKind::Video),
            $this->spec(1, StreamKind::Audio, null, new TrackTitleEdit('set', 'Second'), ['original' => TrackFlagEdit::On]),
            $this->spec(2, StreamKind::Text, null, new TrackTitleEdit('leave'), ['default' => TrackFlagEdit::On]),
        ]);

        $result = $this->applier()->apply($this->item($container), $entry, $this->sourceRecord(), false, offersConversion: true);

        self::assertTrue($result->isSuccess());
        self::assertSame([\App\Tasks\TrackEdit\TrackEditDisposition::Skipped, NameMark::fromStars($file . ' cannot hold this edit, because it cannot hold the *Original* flag. Turn on *Convert Unsupported Videos to MKV* to edit it.'), true], [
            $result->getValue(), $result->getMessage(), $this->applier()->needsMkv($container, $entry, $this->sourceRecord()),
        ]);
        self::assertFalse($this->applier()->needsMkv('mkv', $entry, $this->sourceRecord()), 'An MKV holds the flag.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function mp4Family(): iterable
    {
        yield 'MP4' => ['mp4', 'An MP4 file'];
        yield 'M4V' => ['m4v', 'An M4V file'];
        yield 'MOV' => ['mov', 'A MOV file'];
    }

    /** A MOV holds a German language, a title, and a Default flag, and the edit is written. */
    public function testAMovThatHoldsTheEditIsEditedWithFfmpeg(): void
    {
        $entry = $this->entry([
            self::specFor(0, StreamKind::Video),
            $this->spec(1, StreamKind::Audio, 'de', new TrackTitleEdit('set', 'German Dub'), ['default' => TrackFlagEdit::On, 'commentary' => TrackFlagEdit::Off]),
            $this->spec(2, StreamKind::Text, null, new TrackTitleEdit('leave'), ['default' => TrackFlagEdit::On]),
        ]);

        self::assertSame(TrackEditApplier::MODE_FFMPEG, $this->applier()->decideMode('mov', $entry, $this->sourceRecord()));
        self::assertFalse($this->applier()->needsMkv('mov', $entry, $this->sourceRecord()));
    }

    /**
 * The container is matched case-insensitively. A file named `.MKV` is an mkv. The
 * alternative is a loud "convert to MKV first" on a file that already is one.
 */
    public function testAnUppercaseExtensionIsStillRecognizedAsItsContainer(): void
    {
        $result = $this->applier()->apply(
            $this->item('MKV'),
            $this->entry([self::specFor(0, StreamKind::Video), self::specFor(1, StreamKind::Audio), self::specFor(2, StreamKind::Text)]),
            $this->sourceRecord(),
            false,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame('The file already conforms, so there is nothing to do.', $result->getMessage());
    }

    // =====================================================================
    // Fixtures
    // =====================================================================

    private function applier(?MkvPropEditProcessor $propEdit = null, ?TrackPropertyRecorder $recorder = null): TrackEditApplier
    {
        return new TrackEditApplier(
            $propEdit ?? self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $recorder ?? self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
    }

    /**
 * Drive `apply()` down the mkvpropedit path against a recording processor, leaving
 * the ordered call sequence in `$this->calls`.
 */
    /** @return Result<\App\Tasks\TrackEdit\TrackEditDisposition> */
    private function applyProps(TrackSpec $edited, bool $dryRun = false): Result
    {
        $entry = $this->entry([
            self::specFor(0, StreamKind::Video),
            $edited,
            self::specFor(2, StreamKind::Text),
        ]);

        return $this->applier($this->recordingPropEditProcessor($dryRun))
            ->apply($this->item('mkv'), $entry, $this->sourceRecord(), $dryRun);
    }

    /**
 * A processor double that records what was asked of it, in order. The real
 * `MkvPropEditProcessor` turns each of these into a fixed `--set <property>=<value>`
 * pair at a fixed position in the mkvpropedit command line, so this sequence is the
 * argument list at this seam.
 */
    private function recordingPropEditProcessor(bool $dryRun): MkvPropEditProcessor
    {
        $processor = self::createStub(MkvPropEditProcessor::class);

        $processor->method('clearTrackArguments')->willReturnCallback(function (): void {
            $this->calls[] = ['clearTrackArguments'];
        });
        $processor->method('setIsDryRun')->willReturnCallback(function (bool $value): void {
            $this->calls[] = ['setIsDryRun', $value];
        });
        foreach ([
            'setTrackTitle',
            'setTrackLanguage',
            'setTrackLanguageIetf',
            'setTrackDefault',
            'setTrackForced',
            'setTrackEnabled',
            'setTrackHearingImpaired',
            'setTrackVisualImpaired',
            'setTrackCommentary',
            'setTrackOriginal',
        ] as $setter) {
            $processor->method($setter)->willReturnCallback(
                function (string $uid, string|bool $value) use ($processor, $setter): MkvPropEditProcessor {
                    $this->calls[] = [$setter, $uid, $value];

                    return $processor;
                },
            );
        }
        $processor->method('applyTrackProperties')->willReturnCallback(function () use ($dryRun): Result {
            $this->calls[] = ['applyTrackProperties'];

            return $dryRun ? Result::dryRunNoOp('Dry run: would apply track properties.') : Result::success();
        });

        return $processor;
    }

    private function item(string $extension): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn($extension);
        $item->method('getRealPath')->willReturn('/library/show/episode.' . strtolower($extension));

        return $item;
    }

    /** @param list<TrackSpec> $tracks */
    private function entry(array $tracks, ?MediaInfoRecord $record = null): TrackEditEntry
    {
        return new TrackEditEntry(1, '/library/show/episode.mkv', 'mkv', $tracks, PlanSource::of($record ?? $this->sourceRecord()));
    }

    /**
 * video 0 "Main Video" (default), audio 1 "Director" (en, default), text 2 "Subs" (en).
 * Every title is distinct so a builder reading the wrong one is visible.
 */
    private function sourceRecord(): MediaInfoRecord
    {
        return self::recordFor();
    }

    private static function recordFor(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', title: 'Main Video', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: 'Director', language: 'en', default: true, forced: false)],
            textTracks : [new MediaInfoText(streamOrder: 2, trackId: 2, uniqueId: '1002', title: 'Subs', language: 'en', default: false, forced: false)],
        );
    }

    /** A spec that matches the source record exactly. The neutral filler for a plan. */
    private static function specFor(int $id, StreamKind $kind, ?string $uid = null): TrackSpec
    {
        return new TrackSpec(
            sourceStreamOrder: $id,
            uid              : $uid ?? (string) (1000 + $id),
            streamKind       : $kind,
            languageEdit     : null,
            titleEdit        : new TrackTitleEdit('leave'),
            flags            : [],
        );
    }

    /** @param array<string, TrackFlagEdit> $flags */
    private function spec(int $id, StreamKind $kind, ?string $language, TrackTitleEdit $title, array $flags): TrackSpec
    {
        return new TrackSpec(
            sourceStreamOrder: $id,
            uid              : (string) (1000 + $id),
            streamKind       : $kind,
            languageEdit     : $language,
            titleEdit        : $title,
            flags            : $flags,
        );
    }

    private static function trackRecorder(): TrackPropertyRecorder
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return $recorder;
    }
}
