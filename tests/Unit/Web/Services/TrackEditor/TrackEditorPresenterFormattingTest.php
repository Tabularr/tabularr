<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\FileIconService;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;

/**
 * The track editor's number formatting, per value rather than per sample.
 *
 * Every figure the editor shows is rendered twice by two different pieces of this class:
 * once into the `spec` chips a row displays, and once into the `title_tokens` map the
 * title-format templates interpolate. A mutation baseline found the whole formatting layer
 * unheld. The existing test asserts one fully-populated track of each kind, which fixes
 * every threshold at present and comfortably above zero and leaves the boundaries, the
 * absent values and the rounding untouched.
 *
 * `{sample_rate}` and `{bit_depth}` go into filenames through the title format, so a
 * rounding change renames files. The resolution ladder decides whether a track reads
 * "1080p" or "1920x1080". A threshold off by one turns a real zero-valued field into a
 * chip that says "0 kHz" rather than saying nothing.
 *
 * The resolution ladder is written out twice in this class: once in `resolutionDisplay()`
 * for the token and once in `videoSpec()` for the chip. The last test here holds them to
 * the same answer, which is the only thing that stops one being edited without the other.
 */
final class TrackEditorPresenterFormattingTest extends TestCase
{
    // Audio

    /**
     * A sampling rate reads in kHz, with a decimal place only when it needs one: 44,100 Hz
     * is "44.1 kHz" and 48,000 Hz is "48 kHz", not "48.0 kHz". The `% 1000` test is what
     * decides that, and it is what a rounding mutant flips.
     */
    #[DataProvider('samplingRates')]
    public function testTheSamplingRateReadsInKilohertzWithADecimalOnlyWhenItNeedsOne(?int $rate, string $expected): void
    {
        $tokens = $this->audioTokens(new MediaInfoAudio(streamOrder: 1, uniqueId: 'a', format: 'AAC', samplingRate: $rate));

        self::assertSame($expected, $tokens['sample_rate']);
    }

    /** @return array<string, array{int|null, string}> */
    public static function samplingRates(): array
    {
        return [
            'a whole multiple has no decimal' => [48_000, '48 kHz'],
            'CD audio keeps its decimal'      => [44_100, '44.1 kHz'],
            'a high rate, whole'              => [96_000, '96 kHz'],
            'a high rate with a decimal'      => [88_200, '88.2 kHz'],
            'a rate that rounds to one place' => [22_050, '22.1 kHz'],
            'the lowest positive rate'        => [1, '0 kHz'],
            'zero is not a rate'              => [0, ''],
            'a negative is not a rate'        => [-48_000, ''],
            'an unknown rate says nothing'    => [null, ''],
        ];
    }

    /** A bit depth is suffixed, and a zero or absent one says nothing rather than "0-bit". */
    #[DataProvider('bitDepths')]
    public function testTheBitDepthIsSuffixedAndOnlyWhenItIsPositive(?int $depth, string $expected): void
    {
        $tokens = $this->audioTokens(new MediaInfoAudio(streamOrder: 1, uniqueId: 'a', format: 'AAC', bitDepth: $depth));

        self::assertSame($expected, $tokens['bit_depth']);
    }

    /** @return array<string, array{int|null, string}> */
    public static function bitDepths(): array
    {
        return [
            'sixteen'         => [16, '16-bit'],
            'twenty-four'     => [24, '24-bit'],
            'one'             => [1, '1-bit'],
            'zero says nothing'    => [0, ''],
            'negative says nothing' => [-8, ''],
            'unknown says nothing'  => [null, ''],
        ];
    }

    /**
     * A bitrate reads in kbps, rounded to the nearest whole. A decimal there is noise on
     * a figure whose source is already an estimate.
     */
    #[DataProvider('bitrates')]
    public function testTheBitrateReadsInWholeKilobitsPerSecond(?int $bitRate, string $expected): void
    {
        $tokens = $this->audioTokens(new MediaInfoAudio(streamOrder: 1, uniqueId: 'a', format: 'AAC', bitRate: $bitRate));

        self::assertSame($expected, $tokens['bitrate']);
    }

    /** @return array<string, array{int|null, string}> */
    public static function bitrates(): array
    {
        return [
            'a whole multiple'      => [640_000, '640 kbps'],
            'rounds down'           => [128_400, '128 kbps'],
            'rounds up'             => [128_600, '129 kbps'],
            'a half rounds up'      => [128_500, '129 kbps'],
            'the lowest positive'   => [1, '0 kbps'],
            'zero says nothing'     => [0, ''],
            'negative says nothing' => [-640_000, ''],
            'unknown says nothing'  => [null, ''],
        ];
    }

    // Video

    /**
     * The resolution is the label VideoResolution gives, judged by both sides, so a cropped
     * frame takes the tier of its width, a frame a line off a tier takes that tier, and a
     * frame with one side measured is named from that side. Only a frame with no size says
     * nothing.
     */
    #[DataProvider('resolutions')]
    public function testTheResolutionIsTheAuthoritysLabel(?int $width, ?int $height, string $expected): void
    {
        $tokens = $this->videoTokens(new MediaInfoVideo(
            streamOrder: 0,
            uniqueId: 'v',
            format: 'HEVC',
            width: $width,
            height: $height,
        ));

        self::assertSame($expected, $tokens['resolution']);
    }

    /** @return array<string, array{int|null, int|null, string}> */
    public static function resolutions(): array
    {
        return [
            'the 480 rung'                => [640, 480, '480p'],
            'the 576 rung'                => [720, 576, '576p'],
            'the 720 rung'                => [1_280, 720, '720p'],
            'the 1080 rung'               => [1_920, 1_080, '1080p'],
            'the 1440 rung'               => [2_560, 1_440, '1440p'],
            '2160 is named 4K'            => [3_840, 2_160, '4K'],
            '4320 is named 8K'            => [7_680, 4_320, '8K'],
            'one line under a tier'       => [1_920, 1_079, '1080p'],
            'one line over a tier'        => [1_920, 1_081, '1080p'],
            'a cropped widescreen frame'  => [1_920, 800, '1080p'],
            'no width reads the lines'    => [null, 800, '720p'],
            'a zero width reads the lines' => [0, 800, '720p'],
            'a zero height reads the width' => [1_920, 0, '1080p'],
            'a negative height reads the width' => [1_920, -1_080, '1080p'],
            'an unknown height reads the width' => [1_920, null, '1080p'],
            'no size says nothing'        => [null, null, ''],
            'a zero size says nothing'    => [0, 0, ''],
        ];
    }

    /**
     * The frame rate drops trailing zeros and a trailing point: 23.976 keeps its three
     * places, 25.000 reads "25". The two `rtrim`s do that in order, and dropping either
     * leaves "25.000 fps" or "25. fps" on screen.
     */
    #[DataProvider('frameRates')]
    public function testTheFrameRateDropsItsTrailingZerosAndPoint(?float $frameRate, ?string $expected): void
    {
        $spec = $this->videoSpec(new MediaInfoVideo(
            streamOrder: 0,
            uniqueId: 'v',
            format: 'HEVC',
            frameRate: $frameRate,
        ));

        if ($expected === null) {
            self::assertSame([], $spec, 'no frame rate means no chip at all');

            return;
        }
        self::assertSame([$expected], $spec);
    }

    /** @return array<string, array{float|null, string|null}> */
    public static function frameRates(): array
    {
        return [
            'a whole rate loses its zeros'  => [25.0, '25 fps'],
            'NTSC keeps three places'       => [23.976, '23.976 fps'],
            'one decimal place'             => [29.97, '29.97 fps'],
            'a trailing zero is dropped'    => [30.10, '30.1 fps'],
            'past three places rounds'      => [23.9765, '23.977 fps'],
            'zero is not a rate'            => [0.0, null],
            'a negative is not a rate'      => [-25.0, null],
            'unknown is not a rate'         => [null, null],
        ];
    }

    /**
     * The dynamic range fact is the short name the Media Table's detail panel and the file
     * names use, read from MediaInfo's HDR format and its compatibility together, because a
     * Dolby Vision row's raw text, "Dolby Vision / SMPTE ST 2086", is too wide for the facts
     * column at 1440 pixels. The fact's tooltip keeps MediaInfo's whole text. A format that
     * has no short name keeps MediaInfo's text, so no fact disappears.
     */
    #[DataProvider('dynamicRanges')]
    public function testTheDynamicRangeFactIsItsShortNameWithMediaInfosTextAsItsTooltip(
        string $format,
        ?string $compatibility,
        string $fact,
        string $tooltip,
    ): void {
        $row = $this->firstTrackRow(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            streamOrder: 0,
            uniqueId: 'v',
            format: 'HEVC',
            hdrFormat: $format,
            hdrFormatCompatibility: $compatibility,
        )]));

        self::assertSame([$fact], $row['spec']);
        // A fact whose text is its own tooltip is left out of the map, and the view gives it its text.
        self::assertSame($tooltip === $fact ? [] : [$fact => $tooltip], $row['spec_titles']);
    }

    /** @return array<string, array{string, string|null, string, string}> */
    public static function dynamicRanges(): array
    {
        return [
            'Dolby Vision over HDR10' => ['Dolby Vision / SMPTE ST 2086', 'HDR10 / HDR10', 'DV HDR10', 'Dolby Vision / SMPTE ST 2086, HDR10 / HDR10'],
            'HDR10'                   => ['SMPTE ST 2086', 'HDR10', 'HDR10', 'SMPTE ST 2086, HDR10'],
            'Dolby Vision alone'      => ['Dolby Vision', null, 'DV', 'Dolby Vision'],
            'HDR10+'                  => ['SMPTE ST 2094 App 4', 'HDR10+ Profile B', 'HDR10Plus', 'SMPTE ST 2094 App 4, HDR10+ Profile B'],
            'no short name'           => ['SMPTE ST 2086', null, 'SMPTE ST 2086', 'SMPTE ST 2086'],
        ];
    }

    /** A row with no dynamic range fact has no tooltips beyond each fact's own text. */
    public function testARowWithoutADynamicRangeHasNoFactTooltips(): void
    {
        $row = $this->firstTrackRow(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            streamOrder: 0,
            uniqueId: 'v',
            format: 'HEVC',
            height: 1_080,
        )]));

        self::assertSame([], $row['spec_titles']);
    }

    // Subtitles

    /** The cue count is thousands-separated, and absent below one. "0 cues" is not information. */
    #[DataProvider('cueCounts')]
    public function testTheCueCountIsGroupedAndOnlyShownWhenThereAreAny(?int $count, ?string $expected): void
    {
        $spec = $this->textSpec(new MediaInfoText(streamOrder: 2, uniqueId: 't', format: 'ASS', elementCount: $count));

        self::assertSame($expected === null ? [] : [$expected], $spec);
    }

    /** @return array<string, array{int|null, string|null}> */
    public static function cueCounts(): array
    {
        return [
            'under a thousand'      => [900, '900 cues'],
            'grouped at a thousand' => [1_200, '1,200 cues'],
            'grouped twice'         => [1_234_567, '1,234,567 cues'],
            'exactly one'           => [1, '1 cues'],
            'zero says nothing'     => [0, null],
            'negative says nothing' => [-5, null],
            'unknown says nothing'  => [null, null],
        ];
    }

    /** A subtitle track with no format at all still produces a row, with no chips on it. */
    public function testASubtitleTrackWithNothingKnownProducesAnEmptySpec(): void
    {
        self::assertSame([], $this->textSpec(new MediaInfoText(streamOrder: 2, uniqueId: 't', format: null)));
    }

    // The duplicated ladder

    /**
     * `resolutionDisplay()` (the `{resolution}` token) and `videoSpec()` (the Info chip)
     * each carry their own copy of the resolution ladder. They are identical today and
     * nothing makes them stay that way. Editing one is a change the other does not see,
     * and the two surfaces then disagree about the same file: the chip says "1080p" while
     * a filename built from the token says "1920x1080".
     *
     * Asserted across every rung plus the two fallbacks, so a divergence fails here rather
     * than showing up as a rename nobody asked for.
     */
    #[DataProvider('resolutions')]
    public function testTheChipAndTheTokenAgreeOnEveryResolution(?int $width, ?int $height, string $expected): void
    {
        $track = new MediaInfoVideo(streamOrder: 0, uniqueId: 'v', format: 'HEVC', width: $width, height: $height);

        $token = $this->videoTokens($track)['resolution'];
        $chip = $this->videoSpec($track);

        self::assertSame($expected, $token, 'the {resolution} token');
        if ($expected === '') {
            self::assertSame([], $chip, 'no resolution means no chip');

            return;
        }
        self::assertSame([$expected], $chip, 'the Info chip must agree with the token');
    }

    // Harness

    /** @return array<mixed> */
    private function audioTokens(MediaInfoAudio $track): array
    {
        return $this->tokensOfFirstTrack(new MediaInfoRecord(audioTracks: [$track]));
    }

    /** @return array<mixed> */
    private function videoTokens(MediaInfoVideo $track): array
    {
        return $this->tokensOfFirstTrack(new MediaInfoRecord(videoTracks: [$track]));
    }

    /** @return list<string> */
    private function videoSpec(MediaInfoVideo $track): array
    {
        return $this->specOfFirstTrack(new MediaInfoRecord(videoTracks: [$track]));
    }

    /** @return list<string> */
    private function textSpec(MediaInfoText $track): array
    {
        return $this->specOfFirstTrack(new MediaInfoRecord(textTracks: [$track]));
    }

    /** @return array<mixed> */
    private function tokensOfFirstTrack(MediaInfoRecord $record): array
    {
        $row = $this->firstTrackRow($record);
        self::assertIsArray($row['title_tokens']);

        return $row['title_tokens'];
    }

    /** @return list<string> */
    private function specOfFirstTrack(MediaInfoRecord $record): array
    {
        $row = $this->firstTrackRow($record);
        self::assertIsArray($row['spec']);

        $parts = [];
        foreach ($row['spec'] as $part) {
            self::assertIsString($part);
            $parts[] = $part;
        }

        return $parts;
    }

    /** @return array<mixed> */
    private function firstTrackRow(MediaInfoRecord $record): array
    {
        $views = $this->presenter($record)->fileViews([1])->getValue();

        self::assertArrayHasKey(0, $views);
        self::assertIsArray($views[0]['tracks']);
        self::assertArrayHasKey(0, $views[0]['tracks']);
        self::assertIsArray($views[0]['tracks'][0]);

        return $views[0]['tracks'][0];
    }

    private function presenter(MediaInfoRecord $record): TrackEditorPresenter
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findFileById')->willReturn(FileLookup::found(new MediaFile(
            1,
            10,
            1,
            'C:/library/movie.mkv',
            'movie.mkv',
            'mkv',
            1,
            null,
            1,
            null,
            null,
            '2026-01-01 00:00:00',
            'en',
        )));

        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject($record));

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);

        return new TrackEditorPresenter(
            $mediaFiles,
            $mediainfo,
            self::createStub(TaskPresetRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            new LanguageUtils(),
            $resultHandler,
            self::createStub(UiPresetRepository::class),
            $config,
            new FileIconService(),
            new LanguageCatalog(new LanguageUtils()),
            \Tests\Support\TrackIssueTestFactory::checks(),
            new TaskRegistry(),
        );
    }
}
