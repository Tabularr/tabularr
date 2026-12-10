<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\UiPreset;
use App\Tasks\Results\TaskResultState;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Presenters\SearchMatchHighlighter;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Covers the pure cell-formatting logic of the media table's cells. Every expectation is
 * the exact HTML or string the media grid draws, so this is a regression lock on it.
 */
final class MediaRowPresenterTest extends TestCase
{
    /** Both Font Awesome prefixes preserve the glyph and optional color. */
    #[\PHPUnit\Framework\Attributes\DataProvider('iconSpecs')]
    public function testIconSpecsRenderTheExpectedHtml(string $spec, string $expected): void
    {
        $method = new \ReflectionMethod(MediaRowPresenter::class, 'renderIconHtml');
        self::assertSame($expected, $method->invoke($this->presenter(), $spec));
    }

    /** @return array<string, array{string, string}> */
    public static function iconSpecs(): array
    {
        return [
            'short' => ['fa-film', '<i class="fa-solid fa-film" aria-hidden="true"></i>'],
            'long' => ['fa-solid-film', '<i class="fa-solid fa-film" aria-hidden="true"></i>'],
            'short color' => ['fa-film-#ff0000', '<i class="fa-solid fa-film" style="color:#ff0000" aria-hidden="true"></i>'],
            'long color' => ['fa-solid-film-#ff0000', '<i class="fa-solid fa-film" style="color:#ff0000" aria-hidden="true"></i>'],
            'iconify' => ['mdi-film', '<span class="style-deco-icon-mask" style="mask-image:url(/ui/icons/iconify/mdi/film)" aria-hidden="true"></span>'],
        ];
    }

    /**
     * @param array<string, string> $fileIconMap
     */
    private function presenter(array $fileIconMap = [], bool $styledDividers = true): MediaRowPresenter
    {
        return new MediaRowPresenter($fileIconMap, null, null, new LanguageUtils(), new ByteFormatter(), null, $styledDividers);
    }

    // The former testFormatBytes() covered the presenter's private copy of the
    // byte-format algorithm. The presenter now delegates to ByteFormatter, whose
    // own test already asserts every case that test did (and more). See
    // tests/Unit/Core/Utils/ByteFormatterTest.php. Byte rendering *through* the
    // presenter stays covered by the formatByDisplay tests below.

    public function testFormatByDisplayNullAndEmpty(): void
    {
        $p = $this->presenter();
        self::assertSame('-', $p->formatByDisplay(null, 'bytes', 'auto'));
        self::assertSame('-', $p->formatByDisplay('', 'bytes', 'auto'));
    }

    public function testFormatByDisplayBytes(): void
    {
        $p = $this->presenter();
        self::assertSame('1.00 GB', $p->formatByDisplay(1024 ** 3, 'bytes', 'auto'));
        self::assertSame('1.00 GB', $p->formatByDisplay(1024 ** 3, 'bytes', 'gb'));
        self::assertSame('1,024 B', $p->formatByDisplay(1024, 'bytes', 'bytes'));
        self::assertSame('n/a', $p->formatByDisplay('n/a', 'bytes', 'auto'));
    }

    public function testFormatByDisplayDurations(): void
    {
        $p = $this->presenter();
        self::assertSame('01:01:01', $p->formatByDisplay(3661, 'seconds', 'hms'));
        self::assertSame('01:01:01', $p->formatByDisplay(3661.9, 'seconds', 'hms'));
        self::assertSame('1.50 min', $p->formatByDisplay(90, 'seconds', 'minutes'));
        self::assertSame('90.00 s', $p->formatByDisplay(1.5, 'minutes', 'seconds'));
        self::assertSame('2.00 hr', $p->formatByDisplay(120, 'minutes', 'hours'));
        self::assertSame('90.00 min', $p->formatByDisplay(1.5, 'hours', 'minutes'));
    }

    public function testFormatByDisplayBoolean(): void
    {
        $p = $this->presenter();
        self::assertSame('Yes', $p->formatByDisplay(1, 'boolean', 'auto'));
        self::assertSame('No', $p->formatByDisplay(0, 'boolean', 'auto'));
        self::assertSame('0', $p->formatByDisplay(0, 'boolean', 'one_zero'));
        self::assertSame('True', $p->formatByDisplay(1, 'boolean', 'true_false'));
    }

    public function testFormatByDisplayRatio(): void
    {
        $p = $this->presenter();
        self::assertSame('16:9', $p->formatByDisplay(16 / 9, 'ratio', 'proportional'));
        self::assertSame('16:9', $p->formatByDisplay('16:9', 'ratio', 'proportional'));
        self::assertSame('4:3', $p->formatByDisplay('4:3', 'ratio', 'proportional'));
        self::assertSame('1.78', $p->formatByDisplay(16 / 9, 'ratio', 'decimal_2'));
    }

    public function testFormatByDisplayResolution(): void
    {
        $p = $this->presenter();
        self::assertSame('1920 × 1080', $p->formatByDisplay('1080p:1920:1080', 'resolution', 'dimensions'));
        self::assertSame('1080p (1920×1080)', $p->formatByDisplay('1080p:1920:1080', 'resolution', 'label_dimensions'));
        self::assertSame('1080p', $p->formatByDisplay('1080p:1920:1080', 'resolution', 'auto'));
    }

    public function testFormatByDisplayInteger(): void
    {
        $p = $this->presenter();
        self::assertSame('1.5M', $p->formatByDisplay(1_500_000, 'integer', 'compact'));
        self::assertSame('1500000', $p->formatByDisplay(1_500_000, 'integer', 'raw'));
        self::assertSame('1,500', $p->formatByDisplay(1500, 'integer', 'auto'));
    }

    public function testFormatByDisplayBitrate(): void
    {
        $p = $this->presenter();
        self::assertSame('5.0 Mbps', $p->formatByDisplay(5_000_000, 'bitrate', 'mbps'));
        self::assertSame('24.5 Mbps', $p->formatByDisplay(24_530_000, 'bitrate', 'mbps'));
        self::assertSame('5.0 Mbps', $p->formatByDisplay(5_000_000, 'bitrate', 'auto_scale'));
        self::assertSame('2.5 Gbps', $p->formatByDisplay(2_460_000_000, 'bitrate', 'auto_scale'));
        self::assertSame('5 Kbps', $p->formatByDisplay(5000, 'bitrate', 'auto'));
    }

    // The former testFormatByDisplaySeasonPlusEpisode() asserted against the display type
    // `season_plus_episode`, which the catalog stopped producing at the V21 volume/entry
    // rename. So it passed against an arm no column could reach while the live type,
    // `volume_plus_entry`, fell through to the text default and rendered its raw packed
    // integer. Both the rename and the whole style matrix are covered by
    // MediaRowPresenterFormatMatrixTest, which derives its cases from the catalog and so
    // cannot go stale the same way.

    public function testInitialsRetainZeroWordsAndIgnoreEmptyWords(): void
    {
        self::assertSame('0h0w', $this->presenter()->formatByDisplay('0  hello 0 world', 'text', 'initials'));
        self::assertSame('0', $this->presenter()->formatByDisplay('0', 'text', 'initials'));
    }

    public function testFormatByDisplayTextModifiers(): void
    {
        $p = $this->presenter();
        self::assertSame('HELLO WORLD', $p->formatByDisplay('hello world', 'text', 'uppercase'));
        self::assertSame('hw', $p->formatByDisplay('hello world', 'text', 'initials'));
        self::assertSame('hello world', $p->formatByDisplay('hello world', 'text', 'mid_sm'));
        self::assertSame('abcdefgh…stuvwxyz', $p->formatByDisplay('abcdefghijklmnopqrstuvwxyz', 'text', 'mid_sm'));
    }

    public function testFormatByDisplayMultiValueJoin(): void
    {
        $p = $this->presenter();
        self::assertSame('A | B', $p->formatByDisplay('a | b', 'text', 'uppercase'));
    }

    // Raw JSON cells (general.extra / general.misc)

    /**
     * @param array<int, array<string, mixed>> $styles
     * @return array{0: MediaRowPresenter, 1: StyleEvaluator}
     */
    private function styledPresenter(array $styles): array
    {
        $preset = new UiPreset(
            id       : 1,
            type     : 'style',
            name     : 'JSON',
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'styles' => $styles],
            createdAt: '',
            updatedAt: '',
        );
        $evaluator = new StyleEvaluator(
            [$preset],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
        $presenter = new MediaRowPresenter([], null, $evaluator, new LanguageUtils(), new ByteFormatter(), null, true);

        return [$presenter, $evaluator];
    }

    /** @return array<string, array<string, mixed>> */
    private function jsonColumnMetadata(string $key, string $rowKey): array
    {
        return [$key => ['key' => $key, 'row_key' => $rowKey, 'display' => ['type' => 'text'], 'default_format' => 'auto']];
    }

    /**
     * The bug this locks: the cell holds a 512-char PREVIEW, and on the production library
     * 518 of the 607 `"IsTruncated"` keys sit past it. The decoration must come from the
     * match set the enricher recorded. Keyed on the row's id. Not from the visible text,
     * which here deliberately contains no trace of the needle.
     */
    public function testAJsonCellDecoratesFromTheMatchSetEvenWhenTheNeedleIsPastTheCap(): void
    {
        [$presenter, $evaluator] = $this->styledPresenter([[
            'id' => 'trunc', 'enabled' => true, 'columns' => [['source' => 'general', 'field' => 'extra']],
            'operator' => 'contains', 'values' => ['"IsTruncated"'],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '#dc2626', 'textColor' => ''],
        ]]);
        $evaluator->applyMatchSet($evaluator->rulesFor('general.extra')[0]['ref'], [7 => true]);

        $preview = '{"Attachments":"' . str_repeat('a', 200) . '"}…';
        $meta = $this->jsonColumnMetadata('general.extra', 'col_general_extra');

        $decorated = $presenter->renderCellFromMetadata('general.extra', ['id' => 7, 'col_general_extra' => $preview], $meta, []);
        self::assertStringContainsString('style-deco', $decorated);

        // A row outside the set renders the same text undecorated.
        $plain = $presenter->renderCellFromMetadata('general.extra', ['id' => 8, 'col_general_extra' => $preview], $meta, []);
        self::assertStringNotContainsString('style-deco', $plain);
    }

    /**
     * The Next Episode cell names its day in the date format of Settings, as every other date
     * Tabularr shows does, though the stored text it sorts and filters by keeps `YYYY-MM-DD`.
     */
    public function testTheNextEpisodeCellNamesItsDayInTheDateFormatOfSettings(): void
    {
        $meta = ['title.next_episode' => ['key' => 'title.next_episode', 'row_key' => 'title_next_episode', 'display' => ['type' => 'text'], 'default_format' => 'auto']];
        $row = ['id' => 7, 'title_next_episode' => 'S02E13 on 2026-12-03'];
        $cell = static fn(DateFormatter $dates): string => (new MediaRowPresenter([], $dates, null, new LanguageUtils(), new ByteFormatter()))
            ->renderCellFromMetadata('title.next_episode', $row, $meta, []);

        self::assertSame('S02E13 on 2026-12-03', $cell(new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC')));
        if (class_exists(\IntlDateFormatter::class)) {
            self::assertSame('S02E13 on Dec 3, 2026', $cell(new DateFormatter(DateFormatter::FORMAT_LOCALE, 'UTC', 'en_US')));
        }
        self::assertMatchesRegularExpression('/^S02E13 (today|tomorrow|yesterday|in \d+ \w+|\d+ \w+ ago)$/', $cell(new DateFormatter(DateFormatter::FORMAT_RELATIVE, 'UTC')));
    }

    public function testAStyleFillRendersOnAMatchedValue(): void
    {
        [$presenter, $evaluator] = $this->styledPresenter([[
            'id' => 'filled', 'enabled' => true, 'columns' => [['source' => 'general', 'field' => 'extra']],
            'operator' => 'contains', 'values' => ['filled'],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-blue', 'fillColor' => 'style-yellow', 'textColor' => ''],
        ]]);
        $evaluator->applyMatchSet($evaluator->rulesFor('general.extra')[0]['ref'], [7 => true]);

        $html = $presenter->renderCellFromMetadata(
            'general.extra',
            ['id' => 7, 'col_general_extra' => 'filled'],
            $this->jsonColumnMetadata('general.extra', 'col_general_extra'),
            [],
        );

        self::assertStringContainsString('data-style-fill="true"', $html);
        self::assertStringContainsString('--style-deco-fill-color:var(--style-yellow-solid)', $html);
        self::assertStringContainsString('--style-deco-fill-ink:var(--style-yellow-content)', $html);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function undrawableDecorations(): array
    {
        $texts = [
            'closes' => '#fff"><a href="https://example.invalid">x</a><span x="',
            'declares' => '#f00;position:fixed;inset:0;background:url(/z)',
            'leaves' => 'x);--y:url(/z',
            'palette' => 'style-red);--y:url(/z',
        ];
        $cases = [
            'classes of the app' => [['icon' => 'fa-skull modal-overlay is-open toast']],
            'text as an icon' => [['icon' => 'utf:SIGN IN AGAIN', 'iconOnly' => true]],
            'a reversing icon' => [['icon' => "utf:\u{202E}gpj.exe"]],
        ];
        foreach ($texts as $name => $text) {
            foreach (['iconColor', 'borderColor', 'fillColor', 'textColor'] as $key) {
                $cases[$name . ' in ' . $key] = [[$key => $text]];
                $cases[$name . ' in soft ' . $key] = [['icon' => 'fa-star', $key => $text, 'fillSoft' => true]];
            }
            $cases[$name . ' in a shape'] = [['display' => ['as' => 'bar', 'from' => '0', 'to' => '10', 'color' => $text]]];
            $cases[$name . ' in a scale'] = [['display' => ['as' => 'value', 'from' => '0', 'to' => '10', 'scale' => [$text, $text], 'on' => 'pill']]];
            $cases[$name . ' in an icon'] = [['icon' => 'fa-star-' . $text]];
            $cases[$name . ' as an icon'] = [['icon' => 'fa-' . $text, 'iconOnly' => true]];
        }

        return $cases;
    }

    /**
     * A preset saved before its parts were checked draws each cell's own value, and nothing the
     * preset wrote beyond a color, an icon, or a shape the app knows.
     *
     * @param array<string, mixed> $decoration
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('undrawableDecorations')]
    public function testAStoredDecorationTheAppDoesNotKnowIsNotDrawn(array $decoration): void
    {
        $style = static fn(string $source, string $field): array => [
            'id' => $field, 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]], 'operator' => 'is_not_null', 'values' => [], 'decoration' => $decoration,
        ];
        [$presenter] = $this->styledPresenter([$style('title', 'rating_imdb'), $style('file', 'filename'), $style('title', 'title')]);
        $row = ['id' => 7, 'filename' => 'Own value.mkv', 'title' => 'Own value', 'rating' => '7'];
        $metadata = [];
        foreach (['file.filename' => 'filename', 'title.title' => 'title', 'title.rating_imdb' => 'rating'] as $key => $rowKey) {
            $metadata[$key] = ['key' => $key, 'row_key' => $rowKey, 'display' => ['type' => 'text'], 'default_format' => 'auto'];
        }

        foreach ($metadata as $key => $_column) {
            $html = $presenter->renderCellFromMetadata($key, $row, $metadata, []);
            self::assertStringContainsString($key === 'title.rating_imdb' ? '7' : 'Own value', $html, $key);
            self::assertDoesNotMatchRegularExpression('/<a[ >]|example\.invalid|position|inset|url\(\/z|--y|modal-overlay|is-open|SIGN IN|gpj|\x{202E}/u', $html, $key);
        }
    }

    /**
     * A list cell shows its first 50 values and says how many more there are, so a title with 411
     * keywords no longer writes a 30 KB cell on every row of its series. A track cell keeps
     * every track, because each track is a value of its own.
     */
    public function testAListCellShowsItsFirstFiftyValuesAndHowManyMoreThereAre(): void
    {
        $values = array_map(static fn(int $n): string => 'keyword ' . $n, range(1, 411));
        $meta = ['themoviedb_details.keywords' => ['key' => 'themoviedb_details.keywords', 'row_key' => 'col_kw', 'display' => ['type' => 'text'], 'default_format' => 'auto']];

        $html = $this->presenter()->renderCellFromMetadata('themoviedb_details.keywords', ['id' => 1, 'col_kw' => implode(' | ', $values)], $meta, []);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

        self::assertStringContainsString('keyword 50 |', $text);
        self::assertStringNotContainsString('keyword 51 ', $text);
        self::assertStringEndsWith('| and 361 more', trim($text));
        self::assertSame(50, substr_count($text, 'keyword '));

        $fifty = implode(' | ', array_slice($values, 0, 50));
        $whole = html_entity_decode(strip_tags($this->presenter()->renderCellFromMetadata('themoviedb_details.keywords', ['id' => 1, 'col_kw' => $fifty], $meta, [])), ENT_QUOTES, 'UTF-8');
        self::assertStringNotContainsString('more', $whole, 'a list of 50 shows whole');

        $tracks = implode(' | ', array_fill(0, 60, 'eng'));
        $audio = ['audio.language' => ['key' => 'audio.language', 'row_key' => 'col_al', 'display' => ['type' => 'text'], 'default_format' => 'auto']];
        $trackText = strip_tags($this->presenter()->renderCellFromMetadata('audio.language', ['id' => 1, 'col_al' => $tracks], $audio, []));
        self::assertSame(60, substr_count($trackText, 'ENG'));
    }

    /**
     * A General row is one document per file, so a ' | ' inside the JSON (397 rows on the
     * production library carry one) must not be drawn as a multi-track divider.
     */
    public function testAJsonCellContainingThePipeGlueIsNotSplitIntoTrackParts(): void
    {
        $p = $this->presenter();
        $meta = $this->jsonColumnMetadata('general.misc', 'col_general_misc');
        $value = '{"Comment":"remux | 2160p"}';

        $rendered = $p->renderCellFromMetadata('general.misc', ['id' => 1, 'col_general_misc' => $value], $meta, []);

        self::assertStringNotContainsString('mv-sep', $rendered);
        self::assertStringContainsString('remux | 2160p', html_entity_decode($rendered, ENT_QUOTES, 'UTF-8'));
    }

    public function testRenderCellFromMetadataTaskResultEmpty(): void
    {
        $p = $this->presenter();
        self::assertSame(
            '<span class="task-result-empty">–</span>',
            $p->renderCellFromMetadata('task_result.foo', ['id' => 1], [], []),
        );
    }

    public function testRenderCellFromMetadataFilenameFallback(): void
    {
        $p = $this->presenter(['mkv' => 'fa-film']);
        $row = ['id' => 1, 'filename' => 'movie.mkv', 'file_extension' => 'mkv', 'exists' => true];
        self::assertSame(
            '<i class="fa-solid fa-film" aria-hidden="true"></i>'
            . ' <span class="filename-cell-text">movie.mkv</span>',
            $p->renderCellFromMetadata('file.filename', $row, [], []),
        );
    }

    public function testTheFilenameCellMarksTheSearchMatchesOnBothPaths(): void
    {
        $p = new MediaRowPresenter(
            ['mkv' => 'fa-film'],
            null,
            null,
            new LanguageUtils(),
            new ByteFormatter(),
            null,
            true,
            null,
            SearchMatchHighlighter::fromQuery('tom <i>'),
        );
        $row = ['id' => 1, 'filename' => 'Tom & <i>.mkv', 'file_extension' => 'mkv', 'exists' => true];
        $expected = '<i class="fa-solid fa-film" aria-hidden="true"></i>'
            . ' <span class="filename-cell-text"><mark class="filename-match">Tom</mark> &amp; '
            . '<mark class="filename-match">&lt;i&gt;</mark>.mkv</span>';

        self::assertSame($expected, $p->renderCellFromMetadata('file.filename', $row, [], []));
        self::assertSame(
            $expected,
            $p->renderCellFromMetadata('file.filename', $row, $this->textColumnMetadata('file.filename', 'filename'), []),
        );
        self::assertSame(
            'Tom &amp; &lt;i&gt;.mkv',
            $p->renderCellFromMetadata('general.misc', ['id' => 1, 'col_general_misc' => 'Tom & <i>.mkv'], $this->textColumnMetadata('general.misc', 'col_general_misc'), []),
        );
    }

    public function testRenderCellFromMetadataFormatsBytesColumn(): void
    {
        $p = $this->presenter();
        $metadataByKey = [
            'file.file_size' => [
                'key' => 'file.file_size',
                'row_key' => 'file_size',
                'display' => ['type' => 'bytes'],
                'default_format' => 'auto',
            ],
        ];
        $row = ['id' => 1, 'file_size' => 1024 ** 3];
        self::assertSame(
            '1.00 GB',
            $p->renderCellFromMetadata('file.file_size', $row, $metadataByKey, []),
        );
    }

    /**
     * On Auto a rating shows one decimal and a rotation keeps three, read from the real
     * catalog, as a column preset saves Auto.
     */
    #[DataProvider('autoDecimals')]
    public function testAutoDecimalColumnsFollowTheCatalogDefault(string $columnKey, float $value, string $expected): void
    {
        $metadataByKey = [$columnKey => MediaColumnReferenceCatalog::columns()[$columnKey]];
        $rowKey = Cast::toString($metadataByKey[$columnKey]['row_key'] ?? '');

        self::assertSame($expected, $this->presenter()->renderCellFromMetadata(
            $columnKey,
            ['id' => 1, $rowKey => $value],
            $metadataByKey,
            [$columnKey => ['key' => $columnKey, 'format' => 'auto']],
        ));
    }

    /** @return array<string, array{string, float, string}> */
    public static function autoDecimals(): array
    {
        return [
            'IMDb rating' => ['title.rating_imdb', 8.3, '8.3'],
            'Plex audience rating' => ['plex_title.rating_audience', 7.25, '7.3'],
            'rotation' => ['video.rotation', 90.0, '90.000'],
        ];
    }

    public function testMissingTrackPlaceholderSurvivesNumericAndTextFormats(): void
    {
        $presenter = $this->presenter();

        self::assertSame('- | 192 Kbps', $presenter->formatByDisplay('- | 192000', 'bitrate', 'auto'));
        self::assertSame('English | -', $presenter->formatByDisplay('English | -', 'text', 'alphanumeric'));
    }

    public function testTitleTagColumnRendersFourChipsAndACompactOverflow(): void
    {
        $packed = implode(chr(30), [
            'one' . chr(31) . 'One' . chr(31) . '#112233' . chr(31) . 'fa-one',
            'two' . chr(31) . 'Two' . chr(31) . '#223344' . chr(31),
            'three' . chr(31) . 'Three' . chr(31) . '#334455' . chr(31),
            'four' . chr(31) . 'Four' . chr(31) . '#445566' . chr(31),
            'five' . chr(31) . 'Five' . chr(31) . '#556677' . chr(31),
        ]);
        $metadata = [
            'title.title_tags' => [
                'row_key' => 'title_tags',
                'display' => ['type' => 'title_tag_set'],
                'default_format' => 'chips',
            ],
        ];

        $html = $this->presenter()->renderCellFromMetadata(
            'title.title_tags',
            ['id' => 1, 'title_tags' => $packed],
            $metadata,
            ['title.title_tags' => ['format' => 'chips']],
        );

        // Anchors, not spans: the same chip in the detail-panel lane already
        // opened the filtered browser view, so an inert one here made the same
        // thing behave two ways on one screen. Keyed by tag_key, which is the
        // identity saved filters point at and which survives a rename.
        self::assertStringContainsString('<span class="title-tag-chip-label"><bdi>One</bdi></span></a>', $html);
        self::assertStringContainsString('fa-one', $html);
        self::assertStringContainsString('<span class="title-tag-chip-label"><bdi>Four</bdi></span></a>', $html);
        self::assertStringNotContainsString('>Five<', $html);
        self::assertStringContainsString('href="' . htmlspecialchars(
            TitleTag::filterUrl('one'),
            ENT_QUOTES,
            'UTF-8',
        ) . '"', $html);
        // The overflow marker stands for several tags at once, so it opens nothing.
        self::assertStringContainsString(
            'title-tag-overflow"><span class="title-tag-chip-label"><bdi>+1</bdi></span></span>',
            $html,
        );
    }

    /**
     * A palette token reaches the column's chips.
     *
     * This column used to keep only a literal hex and blank everything else, which
     * threw away the form the tag editor actually writes. So the one place that
     * shows many chips at once was the one place they were all the same shade.
     * TitleTag::cssColor() is the single authority for resolving either spelling.
     */
    public function testTitleTagColumnKeepsAPaletteTokenAsWellAsAHex(): void
    {
        $packed = implode(chr(30), [
            'anime' . chr(31) . 'Anime' . chr(31) . 'style-red' . chr(31) . 'fa-dragon',
            'kids' . chr(31) . 'Kids' . chr(31) . '#112233' . chr(31),
        ]);
        $metadata = [
            'title.title_tags' => [
                'row_key' => 'title_tags',
                'display' => ['type' => 'title_tag_set'],
                'default_format' => 'chips',
            ],
        ];

        $html = $this->presenter()->renderCellFromMetadata(
            'title.title_tags',
            ['id' => 1, 'title_tags' => $packed],
            $metadata,
            ['title.title_tags' => ['format' => 'chips']],
        );

        self::assertStringContainsString('--title-tag-color:var(--style-red)', $html);
        self::assertStringContainsString('--title-tag-color:#112233', $html);
    }

    /**
     * The rendered divider is spelled out literally here rather than read from
     * the presenter: this is the regression lock on the exact markup, including
     * the two literal spaces that keep "AAC | AC3" on the clipboard.
     */
    private const string SEP = ' <span class="mv-sep" aria-hidden="true">|</span> ';

    /**
     * @return array<string, array<string, mixed>>
     */
    private function textColumnMetadata(string $key, string $rowKey): array
    {
        return [$key => ['row_key' => $rowKey, 'display' => ['type' => 'text'], 'default_format' => 'auto']];
    }

    /**
     * A style on track 3 decorates the third value only. The empty second value is not
     * rendered, and the third value still counts as track 3 rather than moving up to 2.
     */
    public function testAStyleOnATrackPositionDecoratesThatTracksValue(): void
    {
        [$presenter] = $this->styledPresenter([[
            'id' => 'third', 'enabled' => true, 'columns' => [['source' => 'audio', 'field' => 'format']], 'track' => 3,
            'operator' => 'eq', 'values' => ['AAC'],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-blue', 'textColor' => ''],
        ]]);
        $meta = $this->textColumnMetadata('audio.format', 'audio_formats');

        $html = $presenter->renderCellFromMetadata('audio.format', ['id' => 1, 'audio_formats' => 'AAC |  | AAC'], $meta, []);
        self::assertSame(1, substr_count($html, 'class="style-deco"'));
        self::assertStringStartsWith('AAC <span class="mv-sep"', $html);
        self::assertStringEndsWith('data-style-border="true">AAC</span>', $html);

        $shorter = $presenter->renderCellFromMetadata('audio.format', ['id' => 2, 'audio_formats' => 'AAC | AAC'], $meta, []);
        self::assertStringNotContainsString('style-deco', $shorter);
    }

    /** A negative style reads a list whole, as the filter does, and judges each track alone. */
    public function testANegativeStyleReadsAListCellWholeAndEachTrackAlone(): void
    {
        $style = static fn(string $source, string $field): array => [
            'id' => $source, 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]],
            'operator' => 'neq', 'values' => ['AAC'],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-blue', 'textColor' => ''],
        ];
        [$presenter] = $this->styledPresenter([$style('title', 'genres'), $style('audio', 'format'), $style('plex_title', 'library_title')]);
        $marks = fn(string $key, string $value): int => substr_count(
            $presenter->renderCellFromMetadata($key, ['id' => 1, 'cell' => $value], $this->textColumnMetadata($key, 'cell'), []),
            'class="style-deco"',
        );

        self::assertSame(0, $marks('title.genres', 'AAC | AC3'));
        self::assertSame(2, $marks('title.genres', 'DTS | AC3'));
        self::assertSame(1, $marks('title.genres', ''));
        self::assertSame(1, $marks('audio.format', 'AAC | AC3'));
        self::assertSame(0, $marks('plex_title.library_title', 'AAC, AC3'));
        self::assertSame(1, $marks('plex_title.library_title', 'DTS, AC3'));
    }

    public function testMultiValueCellSeparatesPartsWithTheStyledDivider(): void
    {
        $p = $this->presenter();
        self::assertSame(
            'AAC' . self::SEP . 'AC3' . self::SEP . 'AAC',
            $p->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'audio_formats' => 'AAC | AC3 | AAC'],
                $this->textColumnMetadata('audio.format', 'audio_formats'),
                [],
            ),
        );
    }

    /**
     * The divider only reaches unstyled columns because the split now happens
     * for every multi value, not just style-decorated ones. Escaping therefore
     * has to run per part. A single escape of the joined string would have
     * swallowed the separator's markup.
     */
    public function testMultiValueCellEscapesEachPartIndependently(): void
    {
        $p = $this->presenter();
        self::assertSame(
            '&lt;b&gt;' . self::SEP . 'A&amp;B',
            $p->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'audio_formats' => '<b> | A&B'],
                $this->textColumnMetadata('audio.format', 'audio_formats'),
                [],
            ),
        );
    }

    public function testSingleValueCellCarriesNoDivider(): void
    {
        $p = $this->presenter();
        self::assertSame(
            'AAC',
            $p->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'audio_formats' => 'AAC'],
                $this->textColumnMetadata('audio.format', 'audio_formats'),
                [],
            ),
        );
    }

    public function testValueThatIsNothingButGlueFallsBackToTheEmptyDash(): void
    {
        $p = $this->presenter();
        self::assertSame(
            '-',
            $p->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'audio_formats' => ' | '],
                $this->textColumnMetadata('audio.format', 'audio_formats'),
                [],
            ),
        );
    }

    public function testTaskResultColumnUsesTheSameDivider(): void
    {
        $p = $this->presenter();
        self::assertSame(
            '<span class="task-result-value">first' . self::SEP . 'second</span>',
            $p->renderCellFromMetadata(
                'task_result.foo',
                ['id' => 1, '__task_result' => ['file_values' => ['foo' => 'first | second']]],
                [],
                ['task_result.foo' => ['meta' => ['scope' => 'file', 'type' => 'text']]],
            ),
        );
    }

    /** The Result cell names each stored state in the task's words, with the report as its tooltip. */
    public function testResultCellNamesEachStateInTheTasksWords(): void
    {
        $config = ['task_result.match' => ['meta' => ['scope' => 'match', 'type' => 'text', 'words' => ['match' => 'Untracked', 'not_match' => 'Tracked']]]];
        $presenter = $this->presenter();
        $cell = static fn(?array $result): string => $presenter->renderCellFromMetadata(
            'task_result.match',
            $result === null ? ['id' => 1] : ['id' => 1, '__task_result' => $result],
            [],
            $config,
        );

        self::assertSame(
            '<span class="task-result-value task-result-match" data-result-state="match" data-tooltip="Sonarr does not track this file">Untracked</span>',
            $cell(['state' => TaskResultState::Match, 'report_summary' => 'Sonarr does not track this file']),
        );
        self::assertSame(
            '<span class="task-result-empty task-result-match" data-result-state="not_match">Tracked</span>',
            $cell(['state' => TaskResultState::NotMatch, 'report_summary' => '']),
        );
        self::assertStringContainsString('>Related</span>', $cell(['state' => TaskResultState::Related]));
        self::assertStringContainsString('>Skipped</span>', $cell(['state' => TaskResultState::Skipped]));
        self::assertStringContainsString('>Failed</span>', $cell(['state' => TaskResultState::Failed]));
        self::assertStringContainsString('>Not recorded</span>', $cell(['state' => TaskResultState::NotRecorded]));
        self::assertStringContainsString('data-result-state="not_checked">Not checked</span>', $cell(null));
        self::assertStringContainsString('data-tooltip="&lt;b&gt;"', $cell(['state' => TaskResultState::Skipped, 'report_summary' => '<b>']));
    }

    /** A style on a recorded value decorates its cell, and one on the Result column names the state, not the word. */
    public function testAStyleDecoratesAResultValueAndAResultState(): void
    {
        $decoration = ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-red', 'fillColor' => '', 'textColor' => ''];
        [$presenter] = $this->styledPresenter([
            ['id' => 'big', 'enabled' => true, 'columns' => [['source' => 'task_result', 'field' => 'deviation_pct']], 'operator' => 'gt', 'values' => ['50'], 'decoration' => $decoration],
            ['id' => 'none', 'enabled' => true, 'columns' => [['source' => 'task_result', 'field' => 'tracked_file']], 'operator' => 'is_null', 'values' => [], 'decoration' => $decoration],
            ['id' => 'hit', 'enabled' => true, 'columns' => [['source' => 'task_result', 'field' => 'match']], 'operator' => 'eq', 'values' => ['match'], 'decoration' => $decoration],
        ]);
        $config = [
            'task_result.deviation_pct' => ['meta' => ['scope' => 'file', 'type' => 'decimal']],
            'task_result.tracked_file'  => ['meta' => ['scope' => 'file', 'type' => 'text']],
            'task_result.match'         => ['meta' => ['scope' => 'match', 'type' => 'text', 'words' => ['match' => 'Abnormal']]],
        ];
        $cell = static fn(string $key, array $result): string => $presenter->renderCellFromMetadata($key, ['id' => 1, '__task_result' => $result], [], $config);

        self::assertStringContainsString('class="style-deco"', $cell('task_result.deviation_pct', ['file_values' => ['deviation_pct' => 120.5]]));
        self::assertStringNotContainsString('style-deco', $cell('task_result.deviation_pct', ['file_values' => ['deviation_pct' => 12]]));
        self::assertStringContainsString('class="style-deco"', $cell('task_result.tracked_file', ['file_values' => []]));
        self::assertStringNotContainsString('style-deco', $cell('task_result.tracked_file', ['file_values' => ['tracked_file' => 'S01E01.mkv']]));
        $match = $cell('task_result.match', ['state' => TaskResultState::Match]);
        self::assertStringContainsString('class="style-deco"', $match);
        self::assertStringContainsString('Abnormal', $match);
        self::assertStringNotContainsString('style-deco', $cell('task_result.match', ['state' => TaskResultState::Related]));
    }

    /** A task on the default words reads Found and Not a match, and a value cell outside the run stays a dash. */
    public function testResultCellFallsBackToTheDefaultWords(): void
    {
        $config = [
            'task_result.match' => ['meta' => ['scope' => 'match', 'words' => 'bad']],
            'task_result.size'  => ['meta' => ['scope' => 'file']],
        ];
        $presenter = $this->presenter();

        self::assertStringContainsString('>Found</span>', $presenter->renderCellFromMetadata('task_result.match', ['id' => 1, '__task_result' => ['state' => TaskResultState::Match]], [], $config));
        self::assertStringContainsString('>Not a match</span>', $presenter->renderCellFromMetadata('task_result.match', ['id' => 1, '__task_result' => ['state' => TaskResultState::NotMatch]], [], $config));
        self::assertStringContainsString('>Not checked</span>', $presenter->renderCellFromMetadata('task_result.match', ['id' => 1, '__task_result' => ['state' => 'match']], [], $config));
        self::assertSame('<span class="task-result-empty">–</span>', $presenter->renderCellFromMetadata('task_result.size', ['id' => 1], [], $config));
    }

    public function testMultiValueCellJoinsWithPlainTextWhenStyledDividersAreOff(): void
    {
        $p = $this->presenter([], false);
        self::assertSame(
            'AAC | AC3 | AAC',
            $p->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'audio_formats' => 'AAC | AC3 | AAC'],
                $this->textColumnMetadata('audio.format', 'audio_formats'),
                [],
            ),
        );
    }

    public function testTitleTagPipeFormatUsesPlainTextWhenStyledDividersAreOff(): void
    {
        $packed = implode(chr(30), [
            'one' . chr(31) . 'One' . chr(31) . chr(31),
            'two' . chr(31) . 'T&W' . chr(31) . chr(31),
        ]);

        self::assertSame(
            'One | T&amp;W',
            $this->presenter([], false)->renderCellFromMetadata(
                'title.title_tags',
                ['id' => 1, 'title_tags' => $packed],
                ['title.title_tags' => [
                    'row_key' => 'title_tags',
                    'display' => ['type' => 'title_tag_set'],
                    'default_format' => 'pipe',
                ]],
                ['title.title_tags' => ['format' => 'pipe']],
            ),
        );
    }

    public function testTitleTagPipeFormatUsesTheSameDivider(): void
    {
        $packed = implode(chr(30), [
            'one' . chr(31) . 'One' . chr(31) . chr(31),
            'two' . chr(31) . 'T&W' . chr(31) . chr(31),
        ]);

        self::assertSame(
            'One' . self::SEP . 'T&amp;W',
            $this->presenter()->renderCellFromMetadata(
                'title.title_tags',
                ['id' => 1, 'title_tags' => $packed],
                ['title.title_tags' => [
                    'row_key' => 'title_tags',
                    'display' => ['type' => 'title_tag_set'],
                    'default_format' => 'pipe',
                ]],
                ['title.title_tags' => ['format' => 'pipe']],
            ),
        );
    }

    public function testRenderCellFromMetadataUnknownColumnReturnsDash(): void
    {
        $p = $this->presenter();
        self::assertSame('-', $p->renderCellFromMetadata('video.unknown', ['id' => 1], [], []));
    }

    /**
     * The extension column escaped the pipeline's output a second time, so a style preset on
     * File / File Extension drew its own wrapper markup as visible text in every row.
     */
    public function testExtensionColumnReturnsAStyleDecorationAsMarkup(): void
    {
        [$presenter] = $this->styledPresenter([[
            'id' => 'mkv', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'file_extension']],
            'operator' => 'eq', 'values' => ['mkv'],
            'decoration' => ['icon' => 'mdi-movie', 'iconColor' => '', 'borderColor' => '', 'textColor' => ''],
        ]]);

        $rendered = $presenter->renderCellFromMetadata(
            'file.file_extension',
            ['id' => 1, 'file_extension' => 'mkv'],
            $this->textColumnMetadata('file.file_extension', 'file_extension'),
            [],
        );

        self::assertStringContainsString('<span class="style-deco"', $rendered);
        self::assertStringContainsString('<span class="style-deco-text">mkv</span>', $rendered);
        self::assertStringContainsString('/ui/icons/iconify/mdi/movie', $rendered);
        self::assertStringNotContainsString('&lt;span', $rendered);
    }

    public function testIconOnlyHidesAnExtensionAndKeepsItsValueInTheTitle(): void
    {
        [$presenter] = $this->styledPresenter([[
            'id' => 'mkv', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'file_extension']],
            'operator' => 'eq', 'values' => ['mkv'],
            'decoration' => ['icon' => 'fa-star', 'iconColor' => '', 'borderColor' => '', 'textColor' => '', 'iconOnly' => true],
        ]]);

        $rendered = $presenter->renderCellFromMetadata(
            'file.file_extension',
            ['id' => 1, 'file_extension' => 'mkv'],
            $this->textColumnMetadata('file.file_extension', 'file_extension'),
            [],
        );

        self::assertStringContainsString('data-style-icon-only="true" data-tooltip="mkv" aria-label="mkv"', $rendered);
        self::assertStringContainsString('fa-star', $rendered);
        self::assertStringNotContainsString('>mkv<', $rendered);
    }

    public function testIconOnlyFilenameHasItsFullValueOnTheIcon(): void
    {
        [$presenter] = $this->styledPresenter([[
            'id' => 'name', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'filename']],
            'operator' => 'eq', 'values' => ['Movie & More.mkv'],
            'decoration' => ['icon' => 'fa-star', 'iconColor' => '', 'borderColor' => '', 'textColor' => '', 'iconOnly' => true],
        ]]);

        $rendered = $presenter->renderCellFromMetadata(
            'file.filename',
            ['id' => 1, 'filename' => 'Movie & More.mkv', 'file_extension' => 'mkv'],
            $this->textColumnMetadata('file.filename', 'filename'),
            [],
        );

        self::assertStringContainsString('data-tooltip="Movie &amp; More.mkv"', $rendered);
        self::assertStringContainsString('data-style-icon-only="true"', $rendered);
        self::assertStringContainsString('<span class="filename-cell-text"></span>', $rendered);
        self::assertStringNotContainsString('>Movie &amp; More.mkv<', $rendered);
    }

    public function testExtensionColumnWithoutADecorationIsEscapedExactlyOnce(): void
    {
        $p = $this->presenter();
        $meta = $this->textColumnMetadata('file.file_extension', 'file_extension');

        self::assertSame(
            'mkv',
            $p->renderCellFromMetadata('file.file_extension', ['id' => 1, 'file_extension' => 'mkv'], $meta, []),
        );
        self::assertSame(
            'a&amp;b',
            $p->renderCellFromMetadata('file.file_extension', ['id' => 1, 'file_extension' => 'a&b'], $meta, []),
        );
        self::assertSame(
            '-',
            $p->renderCellFromMetadata('file.file_extension', ['id' => 1, 'file_extension' => ''], $meta, []),
        );
    }

    public function testATransformOfANameThatIsNotUtf8ShowsItCleaned(): void
    {
        $presenter = $this->presenter();

        self::assertSame('Film1', $presenter->formatByDisplay("Film\xE9 1", 'text', 'alphanumeric'));
        self::assertSame("FILM \u{FFFD}", $presenter->formatByDisplay("Film \xE9", 'text', 'uppercase'));
    }
}
