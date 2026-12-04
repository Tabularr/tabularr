<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/** Pins display types and escaping through the public cell renderer. */
final class MediaRowPresenterCellCoverageTest extends TestCase
{
    /** Each display type formats a cell using its configured format. */
    #[DataProvider('cellCases')]
    public function testDisplayTypesRenderTheirCells(string $type, mixed $value, string $format, string $expected): void
    {
        $key = $type === 'title_tags' ? 'title.title_tags' : 'general.cell';

        self::assertSame($expected, $this->presenter()->renderCellFromMetadata(
            $key,
            ['value' => $value],
            $this->metadata($key, $type),
            [$key => ['format' => $format]],
        ));
    }

    /** @return array<string, array{string, mixed, string, string}> */
    public static function cellCases(): array
    {
        return [
            'bytes' => ['bytes', 1536, 'auto', '1.50 KB'],
            'seconds' => ['seconds', 90, 'minutes', '1.50 min'],
            'minutes' => ['minutes', 1.5, 'seconds', '90.00 s'],
            'hours' => ['hours', 1.5, 'minutes', '90.00 min'],
            'fps' => ['fps', 23.976, 'fps_2', '23.98 fps'],
            'boolean true' => ['boolean', 1, 'true_false', 'True'],
            'boolean false' => ['boolean', 0, 'true_false', 'False'],
            'unix_timestamp' => ['unix_timestamp', 1700000000, 'date', '2023-11-14'],
            'ratio' => ['ratio', '32/18', 'proportional', '16:9'],
            'ratio uncommon' => ['ratio', 1.123, 'proportional', '1123:1000'],
            'ratio tiny' => ['ratio', 0.0001, 'proportional', '0.000'],
            'ratio zero' => ['ratio', 0, 'proportional', '0'],
            'ratio invalid denominator' => ['ratio', '1:0', 'proportional', '1:0'],
            'integer' => ['integer', 1500, 'compact', '1.5K'],
            'integer small' => ['integer', 12, 'compact', '12'],
            'bitrate' => ['bitrate', 500, 'auto_scale', '500 bps'],
            'decimal' => ['decimal', 1.23456, 'decimal_2', '1.23'],
            'volume_plus_entry' => ['volume_plus_entry', 1002, 'dotted', 'S01.E02'],
            'volume_plus_entry past 999' => ['volume_plus_entry', 1999.001001, 'auto', 'S01E1001'],
            'volume_plus_entry past 999 as text' => ['volume_plus_entry', '1999.001', 'x_plain', '1 x 1000'],
            'resolution' => ['resolution', '1080p:1920:1080', 'dimensions', '1920 × 1080'],
            'resolution label' => ['resolution', 'unknown', 'dimensions', 'unknown'],
            'filename' => ['filename', 'abcdefghijklmnopqrstuvwxyz', 'mid_sm', 'abcdefgh…stuvwxyz'],
            'text' => ['text', 'a & "b" <c>', 'auto', 'a &amp; &quot;b&quot; &lt;c&gt;'],
            'title_tags' => ['title_tags', "tag\x1fA & \"B\" <C>\x1f\x1f", 'first', 'A &amp; &quot;B&quot; &lt;C&gt;'],
            'title_tags count' => ['title_tags', "one\x1fOne\x1f\x1f\x1etwo\x1fTwo\x1f\x1f", 'count', '2'],
        ];
    }

    /**
     * Missing, null, empty and placeholder values render the empty cell for every type.
     * @param array<string, mixed> $row
     */
    #[DataProvider('emptyCells')]
    public function testEmptyValuesRenderThePlaceholder(string $type, array $row): void
    {
        $key = $type === 'title_tags' ? 'title.title_tags' : 'general.cell';
        self::assertSame('-', $this->presenter()->renderCellFromMetadata(
            $key,
            $row,
            $this->metadata($key, $type),
            [$key => ['format' => 'first']],
        ));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function emptyCells(): array
    {
        $cases = [];
        foreach (['bytes', 'seconds', 'minutes', 'hours', 'fps', 'boolean', 'unix_timestamp', 'ratio',
            'integer', 'bitrate', 'decimal', 'volume_plus_entry', 'resolution', 'filename', 'text', 'title_tags'] as $type) {
            foreach (['missing' => [], 'null' => ['value' => null], 'empty' => ['value' => ''],
                'placeholder' => ['value' => '-']] as $name => $row) {
                $cases[$type . '/' . $name] = [$type, $row];
            }
        }
        return $cases;
    }

    /** A metadata default supplies the format until the column config overrides it. */
    public function testMetadataDefaultsAndColumnOverridesChooseTheFormat(): void
    {
        $meta = $this->metadata('general.cell', 'integer');
        $meta['general.cell']['default_format'] = 'compact';
        $presenter = $this->presenter();
        self::assertSame(['1.5K', '1500'], [
            $presenter->renderCellFromMetadata('general.cell', ['value' => 1500], $meta, []),
            $presenter->renderCellFromMetadata(
                'general.cell',
                ['value' => 1500],
                $meta,
                ['general.cell' => ['format' => 'raw']],
            ),
        ]);
    }

    /** Styles match raw track values before formatting and leave other tracks undecorated. */
    public function testStyleEvaluatorDecoratesOnlyTheMatchingRawTrack(): void
    {
        $presenter = $this->styledPresenter('general.cell', '1024', [
            'borderColor' => 'style-blue', 'textColor' => '#112233', 'fillColor' => 'style-yellow',
        ]);
        self::assertSame(
            '<span class="style-deco" style="--style-deco-border-color:var(--style-blue);'
            . '--style-deco-fill-color:var(--style-yellow-solid);--style-deco-fill-ink:var(--style-yellow-content);'
            . '--style-deco-text-color:#112233" data-style-border="true" data-style-fill="true">1.00 KB</span>'
            . ' <span class="mv-sep" aria-hidden="true">|</span> 2.00 KB',
            $presenter->renderCellFromMetadata(
                'general.cell',
                ['value' => '1024 | 2048'],
                $this->metadata('general.cell', 'bytes'),
                [],
            ),
        );
    }

    /**
     * Filename escaping applies to both the metadata pipeline and fallback renderer.
     * @param array<string, array<string, mixed>> $metadata
     */
    #[DataProvider('filenamePaths')]
    public function testFilenamesAreEscapedOnEveryRenderingPath(array $metadata): void
    {
        self::assertSame(
            '<i class="fa-solid fa-film" aria-hidden="true"></i>'
            . ' <span class="filename-cell-text">A &amp; &quot;B&quot; &lt;C&gt;&#039;s.mkv</span>',
            $this->presenter()->renderCellFromMetadata(
                'file.filename',
                ['filename' => 'A & "B" <C>\'s.mkv', 'file_extension' => ' MKV '],
                $metadata,
                [],
            ),
        );
    }

    /** @return array<string, array{array<string, array<string, mixed>>}> */
    public static function filenamePaths(): array
    {
        return [
            'metadata' => [['file.filename' => ['row_key' => 'filename', 'display' => ['type' => 'filename']]]],
            'no metadata' => [[]],
            'no row key' => [['file.filename' => ['display' => ['type' => 'filename']]]],
            'empty metadata value' => [['file.filename' => ['row_key' => 'missing', 'display' => ['type' => 'filename']]]],
        ];
    }

    /** Titles retain escaped text when a style wraps the rendered value. */
    public function testStyledTitlesEscapeTheirContent(): void
    {
        $title = 'A & "B" <C>\'s';
        self::assertSame(
            '<span class="style-deco" style="--style-deco-text-color:#112233">'
            . 'A &amp; &quot;B&quot; &lt;C&gt;&#039;s</span>',
            $this->styledPresenter('title.title', $title, ['textColor' => '#112233'])
                ->renderCellFromMetadata('title.title', ['value' => $title], $this->metadata('title.title', 'text'), []),
        );
    }

    /** A stored code shows its name, formatted as the column asks, in each track of a track column. */
    public function testAStoredCodeShowsItsName(): void
    {
        $cell = fn(string $key, string $value, string $format = 'auto'): string => $this->presenter()->renderCellFromMetadata(
            $key,
            ['value' => $value],
            $this->metadata($key, 'text'),
            [$key => ['format' => $format]],
        );
        self::assertSame('In Cinemas', $cell('title.status', 'inCinemas'));
        self::assertSame('IN CINEMAS', $cell('title.status', 'inCinemas', 'uppercase'));
        self::assertSame('Source ID', $cell('themoviedb_title.match_method', 'source_id'));
        self::assertSame('rumored', $cell('title.status', 'rumored'));
        self::assertSame(
            'Complete Main <span class="mv-sep" aria-hidden="true">|</span> - <span class="mv-sep" aria-hidden="true">|</span> Commentary',
            $cell('audio.service_kind', 'CM | - | C'),
        );
        self::assertSame('-', $cell('title.status', ''));
    }

    /** A style reads the code its rule holds, and the cell it draws shows the name. */
    public function testAStyleReadsTheCodeOfANamedCell(): void
    {
        $cell = fn(string $value): string => $this->styledPresenter('title.status', $value, ['textColor' => '#112233'])
            ->renderCellFromMetadata('title.status', ['value' => 'inCinemas'], $this->metadata('title.status', 'text'), []);

        self::assertSame('<span class="style-deco" style="--style-deco-text-color:#112233">In Cinemas</span>', $cell('inCinemas'));
        self::assertSame('In Cinemas', $cell('In Cinemas'));
    }

    /** A Rotten Tomatoes score is a percentage, and a missing one is no percentage. */
    public function testARottenTomatoesScoreShowsItsPercentSign(): void
    {
        foreach (['title.rating_rt_critic', 'mediamanager_title.rating_rt_critic', 'plex_title.rating_rt_audience'] as $key) {
            $cell = fn(mixed $value): string => $this->presenter()->renderCellFromMetadata($key, ['value' => $value], $this->metadata($key, 'integer'), []);
            self::assertSame('85%', $cell(85), $key);
            self::assertSame('0%', $cell(0), $key);
            self::assertSame('-', $cell(null), $key);
        }
        self::assertSame('85', $this->presenter()->renderCellFromMetadata('title.rating_metacritic', ['value' => 85], $this->metadata('title.rating_metacritic', 'integer'), []));
    }

    /** Group values format separately from file values and escape their tooltip titles. */
    public function testTaskGroupValuesEscapeTheirTitleAndContent(): void
    {
        self::assertSame(
            '<span class="task-result-value" data-tooltip="A &amp; &quot;B&quot; &lt;C&gt;&#039;s">'
            . '&lt;one&gt; <span class="mv-sep" aria-hidden="true">|</span> &amp;two</span>',
            $this->presenter()->renderCellFromMetadata('task_result.summary', ['__task_result' => [
                'group_values' => ['summary' => '<one> | &two'], 'file_values' => ['summary' => 'wrong scope'],
                'group_label' => 'A & "B" <C>\'s',
            ]], [], ['task_result.summary' => ['meta' => ['scope' => 'group', 'type' => 'text']]]),
        );
    }

    /**
     * Empty task scopes render the task placeholder while zero remains a value.
     * @param array<string, mixed> $result
     */
    #[DataProvider('taskValues')]
    public function testTaskValuesDistinguishEmptyFromZero(array $result, string $scope, string $expected): void
    {
        self::assertSame($expected, $this->presenter()->renderCellFromMetadata(
            'task_result.count',
            ['__task_result' => $result],
            [],
            ['task_result.count' => ['meta' => ['scope' => $scope, 'type' => 'integer']]],
        ));
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function taskValues(): array
    {
        $empty = '<span class="task-result-empty">–</span>';
        return [
            'missing file scope' => [[], 'file', $empty],
            'invalid group scope' => [['group_values' => 'invalid'], 'group', $empty],
            'null file value' => [['file_values' => ['count' => null]], 'file', $empty],
            'empty group value' => [['group_values' => ['count' => '']], 'group', $empty],
            'zero file value' => [['file_values' => ['count' => 0]], 'file', '<span class="task-result-value">0</span>'],
            'zero group value' => [['group_values' => ['count' => 0]], 'group', '<span class="task-result-value">0</span>'],
            'only glue' => [['file_values' => ['count' => ' | ']], 'file', '<span class="task-result-value">-</span>'],
        ];
    }

    /** Builds a renderer with a fixed timezone and file icon mapping. */
    private function presenter(?StyleEvaluator $evaluator = null): MediaRowPresenter
    {
        return new MediaRowPresenter(
            ['mkv' => 'fa-film'],
            new DateFormatter('absolute', 'UTC'),
            $evaluator,
            new LanguageUtils(),
            new ByteFormatter(),
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function metadata(string $key, string $type): array
    {
        return [$key => ['row_key' => 'value', 'display' => ['type' => $type], 'default_format' => 'auto']];
    }

    /**
     * Builds a real style evaluator for one equality rule.
     * @param array<string, mixed> $decoration
     */
    private function styledPresenter(string $key, string $value, array $decoration): MediaRowPresenter
    {
        [$source, $field] = explode('.', $key, 2);
        $preset = new UiPreset(1, 'style', 'Cell', false, false, ['version' => 1, 'styles' => [[
            'id' => 'cell', 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]],
            'operator' => 'eq', 'values' => [$value], 'decoration' => $decoration,
        ]]], '', '');
        return $this->presenter(new StyleEvaluator(
            [$preset],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        ));
    }
}
