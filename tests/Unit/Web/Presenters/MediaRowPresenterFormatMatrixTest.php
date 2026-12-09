<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Presenters\MediaRowPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every format style the column builder offers, rendered.
 *
 * ## Why the whole matrix and not a sample
 *
 * `MediaRowPresenter::formatByDisplay()` is a dispatch on display type and format style.
 * Fourteen types, seventy-odd styles between them, and every one of its arms falls through to a
 * default that says nothing. There is no unknown-style branch anywhere in it. A style the
 * catalog offers but the presenter does not implement renders as the value it was handed, which
 * for a number is the raw number, and for a packed ordinal is a meaningless integer. Nothing
 * throws, nothing logs, and the cell looks like a cell.
 *
 * That is not hypothetical. The `volume_plus_entry` arm was spelled
 * `season_plus_episode` for seven weeks after the V21 vocabulary rename moved the display
 * type out from under it. So "Season / Disc + Episode / Track" showed `1002` where it
 * meant `S01E02`, and all six of its declared styles were inert, in a dispatch whose
 * other thirteen types were fine. A sample test picks the type it already believes in;
 * only the whole matrix catches the type nobody was thinking about.
 *
 * So there are two tests here and they need each other:
 *
 *  - {@see testEveryDeclaredStyleRendersAsSpecified()} pins what each pair produces.
 *  - {@see testTheMatrixCoversEveryStyleTheColumnBuilderOffers()} proves the first one is
 *    complete, by deriving the expected set from
 *    {@see MediaColumnReferenceCatalog::groupedBuilderOptions()}. The same list the
 *    column builder's dropdown is drawn from. Add a style to the catalog and this fails
 *    until the matrix says what it renders.
 */
final class MediaRowPresenterFormatMatrixTest extends TestCase
{
    private function presenter(?DateFormatter $dateFormatter = null): MediaRowPresenter
    {
        return new MediaRowPresenter(
            [],
            $dateFormatter,
            null,
            new LanguageUtils(),
            new ByteFormatter(),
            null,
            false,
        );
    }

    #[DataProvider('formatMatrixProvider')]
    public function testEveryDeclaredStyleRendersAsSpecified(
        mixed $value,
        string $displayType,
        string $style,
        string $expected,
    ): void {
        self::assertSame($expected, $this->presenter()->formatByDisplay($value, $displayType, $style));
    }

    /**
     * `value, display type, style => rendered`.
     *
     * The keys name the pair so a failure reads as "bitrate/auto_scale is wrong" rather
     * than as a row number. `unix_timestamp` is not here. It needs a
     * {@see DateFormatter}, and gets its own test below.
     *
     * @return array<string, array{0: mixed, 1: string, 2: string, 3: string}>
     */
    public static function formatMatrixProvider(): array
    {
        $cases = [];

        // bytes binary units throughout, matching what ByteFormatter labels them.
        $gib = 1024 ** 3;
        foreach ([
            'auto'  => '1.00 GB',
            'bytes' => '1,073,741,824 B',
            'kb'    => '1,048,576.00 KB',
            'mb'    => '1,024.00 MB',
            'gb'    => '1.00 GB',
            'tb'    => '0.00 TB',
        ] as $style => $expected) {
            $cases["bytes/{$style}"] = [$gib, 'bytes', $style, $expected];
        }
        // A value that lands mid-scale, so `auto` has to choose rather than agreeing
        // with `gb` by accident.
        $cases['bytes/auto picks the unit'] = [1536, 'bytes', 'auto', '1.50 KB'];

        // the three duration domains each converts to all the others.
        foreach ([
            'auto'    => '3,661.00 s',
            'seconds' => '3,661.00 s',
            'minutes' => '61.02 min',
            'hours'   => '1.02 hr',
            'hms'     => '01:01:01',
            'ms'      => '3,661,000 ms',
        ] as $style => $expected) {
            $cases["seconds/{$style}"] = [3661, 'seconds', $style, $expected];
        }
        foreach ([
            'auto'    => '90 min',
            'minutes' => '90 min',
            'seconds' => '5,400.00 s',
            'hours'   => '1.50 hr',
            'hms'     => '01:30:00',
            'ms'      => '5,400,000 ms',
        ] as $style => $expected) {
            $cases["minutes/{$style}"] = [90, 'minutes', $style, $expected];
        }
        foreach ([
            'auto'    => '2.50 hr',
            'hours'   => '2.50 hr',
            'minutes' => '150.00 min',
            'seconds' => '9,000.00 s',
            'hms'     => '02:30:00',
        ] as $style => $expected) {
            $cases["hours/{$style}"] = [2.5, 'hours', $style, $expected];
        }
        // hms truncates rather than rounds. 3661.9 s is still one second past the hour.
        $cases['seconds/hms truncates'] = [3661.9, 'seconds', 'hms', '01:01:01'];

        // boolean both faces of each style, because a style that always answers
        // the same thing is indistinguishable from one that reads the value.
        foreach ([
            ['auto', 'Yes', 'No'],
            ['yes_no', 'Yes', 'No'],
            ['true_false', 'True', 'False'],
            ['one_zero', '1', '0'],
        ] as [$style, $whenTrue, $whenFalse]) {
            $cases["boolean/{$style} true"] = [1, 'boolean', $style, $whenTrue];
            $cases["boolean/{$style} false"] = [0, 'boolean', $style, $whenFalse];
        }

        // fps three precisions of the same awkward number.
        foreach ([
            'auto'        => '23.976 fps',
            'fps'         => '23.976 fps',
            'fps_2'       => '23.98 fps',
            'fps_rounded' => '24 fps',
        ] as $style => $expected) {
            $cases["fps/{$style}"] = [23.976, 'fps', $style, $expected];
        }

        // ratio a decimal is snapped to the nearest common ratio only for
        // `proportional`; a value already written as a ratio survives every style.
        foreach ([
            'auto'         => '1.778',
            'proportional' => '16:9',
            'decimal_3'    => '1.778',
            'decimal_2'    => '1.78',
        ] as $style => $expected) {
            $cases["ratio/{$style}"] = [16 / 9, 'ratio', $style, $expected];
        }
        $cases['ratio/proportional keeps a written ratio'] = ['4:3', 'ratio', 'proportional', '4:3'];

        // integer `compact` is the only one that changes the magnitude.
        foreach ([
            'auto'      => '1,500,000',
            'thousands' => '1,500,000',
            'compact'   => '1.5M',
            'raw'       => '1500000',
        ] as $style => $expected) {
            $cases["integer/{$style}"] = [1_500_000, 'integer', $style, $expected];
        }
        $cases['integer/compact below a million'] = [1500, 'integer', 'compact', '1.5K'];

        // bitrate `auto` is Kbps whatever the magnitude; `auto_scale` is the one
        // that picks. The pair below is what tells them apart.
        foreach ([
            'auto'       => '5,000 Kbps',
            'auto_scale' => '5.0 Mbps',
            'bps'        => '5,000,000 bps',
            'kbps'       => '5,000 Kbps',
            'mbps'       => '5.0 Mbps',
        ] as $style => $expected) {
            $cases["bitrate/{$style}"] = [5_000_000, 'bitrate', $style, $expected];
        }
        $cases['bitrate/auto_scale steps down'] = [5000, 'bitrate', 'auto_scale', '5 Kbps'];
        $cases['bitrate/mbps keeps one decimal'] = [24_530_000, 'bitrate', 'mbps', '24.5 Mbps'];
        $cases['bitrate/auto_scale keeps one decimal of Mbps'] = [24_560_000, 'bitrate', 'auto_scale', '24.6 Mbps'];
        $cases['bitrate/auto_scale keeps one decimal of Gbps'] = [1_250_000_000, 'bitrate', 'auto_scale', '1.3 Gbps'];

        // decimal
        foreach ([
            'auto'      => '1.235',
            'decimal_3' => '1.235',
            'decimal_2' => '1.23',
            'decimal_1' => '1.2',
        ] as $style => $expected) {
            $cases["decimal/{$style}"] = [1.23456, 'decimal', $style, $expected];
        }

        // volume_plus_entry the packed `volume * 1000 + entry` ordinal. This is
        // the arm the V21 rename left dead; every row here failed before it was fixed.
        foreach ([
            'auto'     => 'S01E02',
            'standard' => 'S01E02',
            'dotted'   => 'S01.E02',
            'dash'     => 'S01 - E02',
            'x_padded' => '01 x 02',
            'x_plain'  => '1 x 2',
            'numeric'  => '1.02',
        ] as $style => $expected) {
            $cases["volume_plus_entry/{$style}"] = [1002, 'volume_plus_entry', $style, $expected];
        }
        // Two digits either side, so a format that pads and one that does not diverge.
        $cases['volume_plus_entry/x_plain two-digit volume'] = [10_001, 'volume_plus_entry', 'x_plain', '10 x 1'];
        $cases['volume_plus_entry/x_padded two-digit volume'] = [10_001, 'volume_plus_entry', 'x_padded', '10 x 01'];
        // Neither ordinal known. The row has no place in its title, so say nothing
        // rather than "S00E00".
        $cases['volume_plus_entry/unplaced'] = [0, 'volume_plus_entry', 'auto', '-'];

        // resolution the SQL side hands over "label:width:height".
        foreach ([
            'auto'             => '1080p',
            'dimensions'       => '1920 × 1080',
            'label_dimensions' => '1080p (1920×1080)',
            'uppercase'        => '1080P',
            'lowercase'        => '1080p',
        ] as $style => $expected) {
            $cases["resolution/{$style}"] = ['1080p:1920:1080', 'resolution', $style, $expected];
        }

        // filename truncation only, and the two families differ in where they cut:
        // `mid_*` is symmetric, `path_*` keeps more of the head because that is where a
        // path's meaning is.
        $long = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijklmnop';
        foreach ([
            'auto'    => $long,
            'mid_sm'  => 'abcdefgh…ijklmnop',
            'mid_md'  => 'abcdefghijklmnop…abcdefghijklmnop',
            'mid_lg'  => 'abcdefghijklmnopqrstuvwxyz012345…UVWXYZ0123456789abcdefghijklmnop',
            'path_sm' => 'abcdefghijklmnopqrstuvwxyz012345…abcdefghijklmnop',
            'path_lg' => $long,
        ] as $style => $expected) {
            $cases["filename/{$style}"] = [$long, 'filename', $style, $expected];
        }

        // text the default family, which is also where every unrecognized display
        // type lands.
        foreach ([
            'auto'         => 'hello world of things',
            'uppercase'    => 'HELLO WORLD OF THINGS',
            'lowercase'    => 'hello world of things',
            'titlecase'    => 'Hello World Of Things',
            'alphanumeric' => 'helloworldofthings',
            'initials'     => 'hwot',
            'first_word'   => 'hello',
            'last_word'    => 'things',
            'mid_sm'       => 'hello wo…f things',
            // Shorter than the cut, so it comes back whole. The branch that proves the
            // truncators do not cut unconditionally.
            'mid_md'       => 'hello world of things',
            'mid_lg'       => 'hello world of things',
            'path_sm'      => 'hello world of things',
            'path_lg'      => 'hello world of things',
        ] as $style => $expected) {
            $cases["text/{$style}"] = ['hello world of things', 'text', $style, $expected];
        }
        // An apostrophe is a word character to first_word/last_word, and lowercasing is
        // multibyte-aware.
        $cases['text/first_word keeps an apostrophe'] = ["it's a test", 'text', 'first_word', "it's"];
        $cases['text/uppercase is multibyte'] = ['café', 'text', 'uppercase', 'CAFÉ'];

        // the empty cell the one answer that is the same for every type.
        $cases['null renders the empty dash'] = [null, 'bytes', 'auto', '-'];
        $cases['empty string renders the empty dash'] = ['', 'text', 'auto', '-'];

        // a non-numeric value in a numeric domain is passed through, not coerced to 0.
        $cases['bytes/non-numeric passes through'] = ['n/a', 'bytes', 'auto', 'n/a'];
        $cases['integer/non-numeric passes through'] = ['unknown', 'integer', 'raw', 'unknown'];

        return $cases;
    }

    /**
     * The provider above names every `(display type, style)` pair the column builder can
     * produce.
     *
     * Without this, the matrix is only as complete as whoever last edited it. And the
     * `volume_plus_entry` bug is exactly what an incomplete matrix looks like. The
     * expected set is read from {@see MediaColumnReferenceCatalog::groupedBuilderOptions()},
     * which is what the builder's own dropdown renders, so the two cannot drift.
     *
     * `unix_timestamp` is excluded and covered separately: its styles are
     * {@see DateFormatter}'s, not this dispatch's.
     */
    public function testTheMatrixCoversEveryStyleTheColumnBuilderOffers(): void
    {
        $covered = [];
        foreach (self::formatMatrixProvider() as [$_value, $type, $style, $_expected]) {
            $covered[$type . '/' . $style] = true;
        }

        $missing = [];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $display = is_array($column['display'] ?? null) ? $column['display'] : [];
            $type = Cast::toString($display['type'] ?? 'text');
            if ($type === 'unix_timestamp' || $type === 'title_tags') {
                continue;
            }

            foreach (array_keys(self::formatOptionsFor($type)) as $style) {
                if (!isset($covered[$type . '/' . $style])) {
                    $missing[] = $type . '/' . $style;
                }
            }
        }

        self::assertSame(
            [],
            array_values(array_unique($missing)),
            'Every style the column builder offers must have a row in formatMatrixProvider(): '
            . 'an unlisted style renders through the silent default and nothing says so.',
        );
    }

    /**
     * The styles the builder offers for one display type.
     *
     * Read through reflection because the catalog exposes them only folded into
     * `groupedBuilderOptions()`, keyed by column rather than by type; the private method
     * is the type-keyed form, and going through it keeps this test asking the catalog
     * rather than restating it.
     *
     * @return array<string, string>
     */
    private static function formatOptionsFor(string $displayType): array
    {
        $method = new \ReflectionMethod(MediaColumnReferenceCatalog::class, 'formatOptionsByDisplayType');

        /** @var array<string, string> $options */
        $options = $method->invoke(null, $displayType);

        return $options;
    }

    /**
     * `unix_timestamp` delegates every style to the request's {@see DateFormatter}, and
     * renders the empty dash when the column holds no usable epoch.
     *
     * The delegation is the contract worth pinning: this dispatch must not grow date
     * formatting of its own, because `DateFormatter` is the app's single authority for
     * date display and a second copy here would be a second answer.
     */
    #[DataProvider('timestampStyleProvider')]
    public function testTimestampStylesAreDelegatedToTheDateFormatter(string $style, string $expected): void
    {
        $presenter = $this->presenter(new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'));

        self::assertSame($expected, $presenter->formatByDisplay(1_700_000_000, 'unix_timestamp', $style));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function timestampStyleProvider(): array
    {
        $formatter = new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC');
        $cases = [];

        foreach (['epoch', 'date', 'datetime', 'time_only', 'friendly_long', 'friendly_short',
            'us_date', 'us_datetime', 'iso8601', 'rfc2822', 'auto'] as $style) {
            $cases['unix_timestamp/' . $style] = [$style, $formatter->styled($style, 1_700_000_000)];
        }

        return $cases;
    }

    /**
     * A zero or negative epoch is "we do not know", not 1970.
     *
     * The guard is in this dispatch rather than in the formatter, because a media row's
     * `0` means an absent timestamp while a formatter asked for epoch 0 has been asked a
     * legitimate question.
     */
    public function testAnAbsentTimestampRendersTheEmptyDash(): void
    {
        $presenter = $this->presenter(new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC'));

        self::assertSame('-', $presenter->formatByDisplay(0, 'unix_timestamp', 'date'));
        self::assertSame('-', $presenter->formatByDisplay(-1, 'unix_timestamp', 'date'));
    }

    /**
     * With no formatter. The tree partials and the single-row update render before one
     * is resolved. The epoch is shown rather than a formatted guess.
     */
    public function testWithoutAFormatterTheRawEpochIsShown(): void
    {
        self::assertSame('1700000000', $this->presenter()->formatByDisplay(1_700_000_000, 'unix_timestamp', 'date'));
    }

    /**
     * A multi-track value is formatted part by part, and the parts keep their glue.
     *
     * The contract of this method is an *unescaped* string, so the rendered divider
     * belongs to the callers that emit HTML. The join here stays the raw glue.
     */
    public function testEachTrackOfAMultiValueCellIsFormattedOnItsOwn(): void
    {
        $presenter = $this->presenter();

        self::assertSame('1.00 KB | 2.00 KB', $presenter->formatByDisplay('1024 | 2048', 'bytes', 'auto'));
        self::assertSame('S01E02 | S01E03', $presenter->formatByDisplay('1002 | 1003', 'volume_plus_entry', 'auto'));
        // Nothing but glue is nothing.
        self::assertSame('-', $presenter->formatByDisplay(' | ', 'text', 'auto'));
    }
}
