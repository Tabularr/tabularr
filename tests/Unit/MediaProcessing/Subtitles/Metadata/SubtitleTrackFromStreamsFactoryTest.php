<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Metadata;

use App\Core\Logging\LoggerInterface;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFromStreamsFactory;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;

/**
 * Real `SubtitleTrackFactory` and `TaskRunFileFactory`, both dependency-free, because this
 * class's job is to populate the objects those two hand back, and a stubbed
 * `createSubtitleFile()` answers a double whose path is empty.
 *
 * Most tests pair one ffprobe stream with one MediaInfo text track through {@see one()}, which
 * gives both track id 1, so the MediaInfo fields reach the track.
 */
final class SubtitleTrackFromStreamsFactoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubtitleTrackFromStreamsFactory $factory;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('stream-tracks');

        $this->factory = new SubtitleTrackFromStreamsFactory(
            TempPathProviderFactory::under($this->tempDir, '77'),
            self::createStub(LoggerInterface::class),
            new SubtitleTrackFactory(),
            new TaskRunFileFactory(),
        );
    }

    public function testNoStreamsGiveAnEmptyCollection(): void
    {
        $result = $this->factory->createCollection('/media/movie.mp4', [], [new MediaInfoText(trackId: 1, format: 'SubRip')]);

        $this->assertInstanceOf(SubtitleTrackCollection::class, $result);
        $this->assertTrue($result->isEmpty());
    }

    /** An EIA-608 caption MediaInfo lists inside the video has no stream, so it takes no number. */
    public function testACaptionWithNoStreamTakesNoNumber(): void
    {
        $tracks = $this->factory->createCollection('/media/Film.mp4', [
            self::stream(2, 'mov_text', '0x3', 'tx3g', ['language' => 'fre']),
            self::stream(3, 'mov_text', '0x4', 'tx3g', ['language' => 'ger']),
        ], [
            new MediaInfoText(format: 'EIA-608'),
            new MediaInfoText(trackId: 3, format: 'Timed Text', codecId: 'tx3g', language: 'fr'),
            new MediaInfoText(trackId: 4, format: 'Timed Text', codecId: 'tx3g', language: 'de'),
        ])->toArray();

        $this->assertSame([0, 1], array_map(static fn(SubtitleTrack $track): int => $track->getId(), $tracks));
        $this->assertSame(['fr', 'de'], array_map(static fn(SubtitleTrack $track): string => $track->getLanguage(), $tracks));
        $this->assertSame([2, 3], array_map(static fn(SubtitleTrack $track): ?int => $track->getStreamOrder(), $tracks));
    }

    /** A stream MediaInfo does not name takes ffprobe's own language, title, flags and format. */
    public function testAStreamWithNoMediaInfoMatchTakesFfprobesOwnFields(): void
    {
        $track = $this->factory->createCollection('/media/Film.mp4', [
            self::stream(4, 'mov_text', '0x5', 'tx3g', ['language' => 'eng', 'title' => 'SDH'], ['default' => 1, 'forced' => 1, 'hearing_impaired' => 1]),
        ])->toArray()[0];

        $this->assertSame(0, $track->getId());
        $this->assertSame(4, $track->getStreamOrder());
        $this->assertSame('srt', $track->getExtension());
        $this->assertSame('tx3g', $track->getCodecId());
        $this->assertSame('', $track->getUid());
        $this->assertSame('eng', $track->getLanguage());
        $this->assertSame('SDH', $track->getTitle());
        $this->assertTrue($track->isDefault());
        $this->assertTrue($track->isForced());
        $this->assertTrue($track->isHearingImpaired());
        $this->assertFalse($track->isCommentary());
    }

    /** An MPEG-TS stream id is the PID in hex, which MediaInfo stores as its decimal track id. */
    public function testATransportStreamPidPairsWithItsDecimalTrackId(): void
    {
        $track = $this->factory->createCollection('/media/Film.ts', [
            self::stream(2, 'dvb_teletext', '0x1200'),
        ], [
            new MediaInfoText(trackId: 4608, format: 'DVB Teletext', language: 'nl'),
        ])->toArray()[0];

        $this->assertSame('srt', $track->getExtension());
        $this->assertSame('nl', $track->getLanguage());
    }

    public function testAStreamWithNoWritableFormatIsLeftOutAndKeepsItsNumber(): void
    {
        $tracks = $this->factory->createCollection('/media/Film.ts', [
            self::stream(2, 'dvb_subtitle', '0x1201'),
            self::stream(3, 'subrip', '0x1202', '', ['language' => 'eng']),
        ])->toArray();

        $this->assertCount(1, $tracks);
        $this->assertSame(1, $tracks[0]->getId());
        $this->assertSame('srt', $tracks[0]->getExtension());
    }

    public function testStreamsAreNumberedByTheirPlace(): void
    {
        $tracks = $this->factory->createCollection('/media/movie.mp4', [
            self::stream(2, 'subrip', '0x3', '', ['language' => 'eng']),
            self::stream(3, 'ass', '0x4', '', ['language' => 'jpn']),
        ])->toArray();

        $this->assertSame([0, 1], array_map(static fn(SubtitleTrack $track): int => $track->getId(), $tracks));
        $this->assertSame(['srt', 'ass'], array_map(static fn(SubtitleTrack $track): string => $track->getExtension(), $tracks));
    }

    public function testSourcePositionsCountTheStreamsLeftOut(): void
    {
        $tracks = $this->factory->createCollection('/media/movie.ts', [
            self::stream(1, 'dvb_subtitle', '0x10'),
            self::stream(2, 'subrip', '0x11', '', ['language' => 'en']),
            self::stream(3, 'dvb_subtitle', '0x12'),
        ])->toArray();

        self::assertCount(1, $tracks);
        self::assertSame(1, $tracks[0]->getSourceKindOrder());
        self::assertSame(3, $tracks[0]->getSourceKindCount());
    }

    /**
     * The subtitle path, whole.
     *
     * It is the file the extractor writes to and the workflow reads back, and it is built
     * from six fragments. Temp dir, `/.`, the video's stem, `_track<n>`, `_[<language>]`
     * and the extension. Every `Concat`/`ConcatOperandRemoval` mutant of those escaped: no
     * test read the path at all, because the file was a stub.
     */
    public function testTheSubtitlePathIsBuiltFromTheVideoStemTheIndexAndTheLanguage(): void
    {
        $textTrack = new MediaInfoText(trackId: 1, codecId: 'S_TEXT/ASS', language: 'jpn');

        $tracks = $this->one('/media/Some Film (2019).mkv', $textTrack)->toArray();

        $this->assertSame(
            $this->tempDir . '/scratch-77/.Some Film (2019)_track0_[jpn].ass',
            $tracks[0]->getSubtitleFile()->getRealPath(),
        );
    }

    /** The index in the name is the track's ffmpeg index, gaps from left-out streams included. */
    public function testTheSubtitlePathCarriesTheFfmpegIndexNotThePosition(): void
    {
        $tracks = $this->factory->createCollection('/media/Film.ts', [
            self::stream(1, 'dvb_subtitle', '0x10'),
            self::stream(2, 'subrip', '0x11', '', ['language' => 'eng']),
        ])->toArray();

        $this->assertCount(1, $tracks);
        $this->assertSame($this->tempDir . '/scratch-77/.Film_track1_[eng].srt', $tracks[0]->getSubtitleFile()->getRealPath());
    }

    /** A video whose own name is near the limit still gives a subtitle name that fits one name. */
    public function testALongVideoNameGivesASubtitleNameThatFits(): void
    {
        $tracks = $this->one('/media/' . str_repeat('n', 243) . '.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/ASS', language: 'eng'))->toArray();

        $name = basename($tracks[0]->getSubtitleFile()->getRealPath());
        $this->assertSame(255, strlen($name));
        $this->assertStringEndsWith('_track0_[eng].ass', $name);
    }

    /** A track with no language still gets a well-formed name, with an empty bracket. */
    public function testAnAbsentLanguageLeavesTheBracketsEmpty(): void
    {
        $tracks = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/UTF8'))->toArray();

        $this->assertSame('', $tracks[0]->getLanguage());
        $this->assertSame($this->tempDir . '/scratch-77/.Film_track0_[].srt', $tracks[0]->getSubtitleFile()->getRealPath());
    }

    /**
     * Every field this factory sets, on one track, in both polarities.
     *
     * The five MKV-only flags are hard-coded `false` because MediaInfo does not report
     * them, and `enabled` hard-coded `true`; each was a `FalseValue`/`TrueValue` mutant
     * nothing observed, and each `set*()` call a `MethodCallRemoval` that a
     * default-constructed `SubtitleTrack` answers identically. Asserting all of them
     * against a track whose defaults DIFFER from the expected values is what separates
     * "the factory set it" from "the model happened to start there".
     */
    public function testEveryFieldTheFactorySets(): void
    {
        $flagged = new MediaInfoText(
            trackId    : 1,
            codecId    : 'S_TEXT/ASS',
            title      : 'Signs & Songs',
            language   : 'jpn',
            default    : true,
            forced     : true,
            streamOrder: 5,
            uniqueId   : '123456789',
        );

        $track = $this->one('/media/Film.mkv', $flagged)->toArray()[0];

        $this->assertSame(0, $track->getId());
        $this->assertSame(5, $track->getStreamOrder(), 'a plan names the track by its stream order, not the ffmpeg index');
        $this->assertSame('123456789', $track->getUid());
        $this->assertSame('S_TEXT/ASS', $track->getCodecId());
        $this->assertSame('ass', $track->getExtension());
        $this->assertSame('jpn', $track->getLanguage());
        $this->assertSame('Signs & Songs', $track->getTitle());
        $this->assertTrue($track->isDefault());
        $this->assertTrue($track->isForced());
        $this->assertTrue($track->isEnabled());
        // A track with no service kind is none of these, pinned off rather than left to
        // whatever the model's own defaults happen to be.
        $this->assertFalse($track->isCommentary());
        $this->assertFalse($track->isHearingImpaired());
        $this->assertFalse($track->isOriginal());
        $this->assertFalse($track->hasTextDescriptions());
        $this->assertFalse($track->isVisualImpaired());
    }

    /** MediaInfo reports the Matroska SDH, commentary, original and visual flags as service kinds from 26.05. */
    public function testTheServiceKindsSetTheirFlags(): void
    {
        $track = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/UTF8', serviceKind: 'HI C O VI'))->toArray()[0];
        $hearing = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/UTF8', serviceKind: 'HI'))->toArray()[0];

        $this->assertTrue($track->isHearingImpaired());
        $this->assertTrue($track->isCommentary());
        $this->assertTrue($track->isOriginal());
        $this->assertTrue($track->isVisualImpaired());
        $this->assertFalse($track->hasTextDescriptions());
        $this->assertTrue($hearing->isHearingImpaired());
        $this->assertFalse($hearing->isCommentary());
    }

    /** The other polarity of the two flags MediaInfo does report, and their null case. */
    public function testDefaultAndForcedAreReadFromMediaInfoAndFallBackToFalse(): void
    {
        $off = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/UTF8', default: false, forced: false))->toArray()[0];

        $this->assertFalse($off->isDefault());
        $this->assertFalse($off->isForced());

        $absent = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: 'S_TEXT/UTF8'))->toArray()[0];

        $this->assertFalse($absent->isDefault());
        $this->assertFalse($absent->isForced());
        $this->assertSame('', $absent->getTitle());
        $this->assertSame('S_TEXT/UTF8', $absent->getCodecId());
    }

    /**
     * The codec-id table, entry by entry. `ArrayItemRemoval` takes one row out at a time and
     * a test that names two of fourteen cannot see the other twelve go.
     *
     * @param non-empty-string $codecId
     */
    #[DataProvider('codecIdProvider')]
    public function testEveryCodecIdMapsToItsExtension(string $codecId, string $expected): void
    {
        $tracks = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, codecId: $codecId))->toArray();

        $this->assertCount(1, $tracks, $codecId . ' should resolve');
        $this->assertSame($expected, $tracks[0]->getExtension());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function codecIdProvider(): array
    {
        return [
            'S_TEXT/ASS'         => ['S_TEXT/ASS', 'ass'],
            'S_TEXT/SSA'         => ['S_TEXT/SSA', 'ass'],
            'S_SSA'              => ['S_SSA', 'ass'],
            'S_ASS'              => ['S_ASS', 'ass'],
            'S_TEXT/UTF8'        => ['S_TEXT/UTF8', 'srt'],
            'S_TEXT/ASCII'       => ['S_TEXT/ASCII', 'srt'],
            'S_VOBSUB'           => ['S_VOBSUB', 'idx'],
            'S_TEXT/USF'         => ['S_TEXT/USF', 'usf'],
            'S_HDMV/PGS'         => ['S_HDMV/PGS', 'sup'],
            'S_HDMV/TEXTST'      => ['S_HDMV/TEXTST', 'textst'],
            'D_WEBVTT/SUBTITLES' => ['D_WEBVTT/SUBTITLES', 'vtt'],
            'S_TEXT/WEBVTT'      => ['S_TEXT/WEBVTT', 'vtt'],
            'S_WEBVTT'           => ['S_WEBVTT', 'vtt'],
            'V_WEBVTT'           => ['V_WEBVTT', 'vtt'],
        ];
    }

    /**
     * The format fallback, entry by entry. The branch that carries non-MKV containers,
     * where MediaInfo reports a format name and no Matroska codec id at all. Matching is
     * case-insensitive on the format, which is how MediaInfo spells them (`SubRip`, `PGS`).
     *
     * @param non-empty-string $format
     */
    #[DataProvider('formatProvider')]
    public function testEveryFormatFallsBackToItsExtension(string $format, string $expected): void
    {
        $tracks = $this->one('/media/Film.mp4', new MediaInfoText(trackId: 1, format: $format))->toArray();

        $this->assertCount(1, $tracks, $format . ' should resolve');
        $this->assertSame($expected, $tracks[0]->getExtension());
    }

    /** A DVB subtitle is a bitmap, which ffmpeg cannot write as SRT, so the track is skipped. */
    public function testADvbSubtitleTrackIsSkipped(): void
    {
        $tracks = $this->factory->createCollection('/media/Film.ts', [
            self::stream(2, 'dvb_subtitle', '0x1'),
        ], [
            new MediaInfoText(trackId: 1, codecId: 'S_DVBSUB', format: 'DVB Subtitle'),
        ]);

        $this->assertTrue($tracks->isEmpty());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function formatProvider(): array
    {
        return [
            'ASS'          => ['ASS', 'ass'],
            'SSA'          => ['SSA', 'ass'],
            'SubRip'       => ['SubRip', 'srt'],
            'WebVTT'       => ['WebVTT', 'vtt'],
            'PGS'          => ['PGS', 'sup'],
            'VobSub'       => ['VobSub', 'idx'],
            'tx3g'         => ['tx3g', 'srt'],
            'DVB Teletext' => ['DVB Teletext', 'srt'],
        ];
    }

    /** A codec id that IS in the table wins over a format that would map elsewhere. */
    public function testTheCodecIdIsPreferredOverTheFormat(): void
    {
        $tracks = $this->one('/media/Film.mkv', new MediaInfoText(trackId: 1, format: 'SubRip', codecId: 'S_TEXT/ASS'))->toArray();

        $this->assertSame('ass', $tracks[0]->getExtension());
    }

    /**
     * One stream with id `0x1`, a bitmap with no text format of its own, paired with $info,
     * which carries track id 1, so the track's fields come from $info.
     */
    private function one(string $path, MediaInfoText $info): SubtitleTrackCollection
    {
        return $this->factory->createCollection($path, [self::stream(0, 'dvb_subtitle', '0x1')], [$info]);
    }

    /**
     * An ffprobe subtitle stream as `-show_streams -print_format json` gives it.
     *
     * @param array<string, string> $tags
     * @param array<string, int> $disposition
     * @return array<string, mixed>
     */
    private static function stream(int $index, string $codecName, string $id, string $codecTag = '', array $tags = [], array $disposition = []): array
    {
        return [
            'index'            => $index,
            'codec_name'       => $codecName,
            'codec_type'       => 'subtitle',
            'codec_tag_string' => $codecTag !== '' ? $codecTag : '[0][0][0][0]',
            'id'               => $id,
            'tags'             => $tags,
            'disposition'      => $disposition,
        ];
    }
}
