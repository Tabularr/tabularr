<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\ImageCache\IconCacheStore;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Presets\UiPreset;
use App\Tasks\Results\TaskResultState;
use App\Web\Presenters\GridCellText;
use App\Web\Presenters\MediaGridRows;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Services\IconAvailability;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The server half of Copy Rows as Text: the text the server reads from the grid's cells, beside
 * the cells it read them from.
 *
 * `tests/Fixtures/MediaGrid/selection-text.json` holds every cell of the cell contract and some
 * edge cases with their text, and the flat and folder views' rows with their lines. The
 * browser's `cellText()` is held to the same text in `tests/js/copy-rows.test.js`, so the
 * server's copy reads as the browser's. Run with `UPDATE_GRID_CELL_FIXTURE=1` to write it again.
 */
final class MediaGridSelectionTextContractTest extends TestCase
{
    private const string FIXTURE = '/tests/Fixtures/MediaGrid/selection-text.json';
    private const string CELLS = '/tests/Fixtures/MediaGrid/cells.json';

    /** Cells whose reading turns on white space, references or the name an icon carries. */
    private const array EDGE_CELLS = [
        "  A\tB\nC  D ",
        "&nbsp;x&#160;y\u{2003}z\u{3000}",
        "\u{FEFF}<span>  inner  </span>\u{A0}",
        'Caf&eacute; &lt;b&gt; &amp;amp; &quot;q&quot; &#039;s&#039;',
        '&#x1F600; &#128512;',
        'a<br>b',
        '<!-- note -->x',
        '<span title="Title"> visible </span>',
        '<i class="fa-solid fa-star" aria-hidden="true"></i>',
        '<span aria-label="Label" title="Title"></span>',
        '<span title="" aria-label="">x</span>',
        '<i class="fa" title="" alt="Alt"></i>',
        '<span alt="Not an image"></span>',
        '<i aria-hidden="true"></i><img src="/assets/flags/cn.svg" alt="🇨🇳">',
        '<span><i title="First"></i><i title="Second"></i></span>',
        "<span title='single &amp; quoted'></span>",
        '<span title=unquoted></span>',
        '<IMG SRC="/x.svg" ALT="Upper">',
        '<img alt="" title="">',
        '<img src="/x.svg">',
        "<span>  </span><b title=\"Bold\">\n</b>",
        '<span title="  Spaced   name "></span>',
        '<span data-title="no" title="yes"></span>',
        '<span title="first" title="second"></span>',
        '<svg aria-label="Drawn"><path d="M0 0"/></svg>',
        '<span><span class="utf-icon">&#9733;</span> <span class="utf-icon">✓</span></span>',
        '<span title=""><span class="utf-icon">★</span></span>',
        '<a class="title-tag-chip" href="/a"><span class="utf-icon">★</span>Fav</a><span class="title-tag-chip title-tag-overflow">+2</span>',
        '',
    ];

    public function testTheFixtureHoldsTheTextTheServerReads(): void
    {
        $json = json_encode($this->contract(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $path = dirname(__DIR__, 4) . self::FIXTURE;

        if (getenv('UPDATE_GRID_CELL_FIXTURE') === '1') {
            file_put_contents($path, $json);
        }

        self::assertFileExists($path, 'Run with UPDATE_GRID_CELL_FIXTURE=1 to write the fixture.');
        self::assertSame(
            (string) file_get_contents($path),
            $json,
            'The copy\'s text changed. Run with UPDATE_GRID_CELL_FIXTURE=1, then make copy-rows.test.js pass against it.',
        );
    }

    public function testEveryViewGivesAFileALineAndAFolderNone(): void
    {
        $views = $this->contract()['views'];

        foreach ($views as $name => $view) {
            $files = array_values(array_filter($view['rows'], static fn(array $row): bool => $row['kind'] === 'file'));
            self::assertCount(count($files), $view['lines'], $name);
            foreach ($files as $index => $row) {
                self::assertSame(implode("\t", array_map(GridCellText::fromHtml(...), $row['cells'])), $view['lines'][$index], $name);
            }
        }
        self::assertContains('folder', array_column($views['folder']['rows'], 'kind'));
        self::assertContains('folder', array_column($views['folder_virtual']['rows'], 'kind'));
    }

    /**
     * @return array{
     *     cells: list<array{html: string, text: string}>,
     *     views: array<string, array{keys: list<string>, rows: list<array{kind: string, cells: list<string>}>, lines: list<string>}>
     * }
     */
    private function contract(): array
    {
        /** @var array<string, string> $contractCells */
        $contractCells = json_decode((string) file_get_contents(dirname(__DIR__, 4) . self::CELLS), true, 512, JSON_THROW_ON_ERROR);
        $cells = [];
        foreach ([...array_values($contractCells), ...self::EDGE_CELLS] as $html) {
            $cells[] = ['html' => $html, 'text' => GridCellText::fromHtml($html)];
        }

        $views = [];
        foreach (['flat' => ['flat', 'paged'], 'folder' => ['folder', 'paged'], 'folder_virtual' => ['folder', 'virtual']] as $name => [$view, $mode]) {
            $payload = $this->payload($view, $mode);
            $fileIcons = ['mkv' => 'fa-file-video-#00ae9e', 'srt' => 'fa-closed-captioning'];
            $dates = new DateFormatter('absolute', 'UTC');
            $rows = [];
            foreach ($this->gridRows()->rows($payload, $fileIcons, $dates, ['/library']) as $row) {
                $rows[] = ['kind' => $row['kind'], 'cells' => $row['cells']];
            }
            $views[$name] = [
                'keys' => $this->gridRows()->columns($payload)['keys'],
                'rows' => $rows,
                'lines' => $this->gridRows()->textLines($payload, $fileIcons, $dates),
            ];
        }

        return ['cells' => $cells, 'views' => $views];
    }

    /** @return array<string, mixed> */
    private function payload(string $view, string $mode): array
    {
        $tags = implode(chr(30), [
            implode(chr(31), ['anime', 'Anime', 'style-purple', '']),
            implode(chr(31), ['kids', 'Kids', '#22aa44', 'fa-child']),
            implode(chr(31), ['4k', '4K', '', '']),
        ]);
        $files = [
            $this->file(1, 'Winter Camp (2024).mkv', '/library/Winter Camp (2024)', ['codec' => 'HEVC', 'lang' => 'zh', 'audio' => 'AAC | AC3 | DTS', 'note' => 'Tom & Jerry <Uncut> "Pilot"', 'title_tags' => $tags, '__task_result' => ['state' => TaskResultState::Match, 'report_summary' => 'Two tracks share a language.']]),
            $this->file(2, 'Winter Camp (2024).en.srt', '/library/Winter Camp (2024)', ['codec' => 'AV1', 'lang' => 'en', 'audio' => 'Opus', 'note' => '', 'title_tags' => '']),
            $this->file(3, 'Summer.mkv', '/library/Summer', ['codec' => 'H264', 'lang' => 'fr', 'audio' => 'AC3', 'note' => "  spaced\tout  ", 'title_tags' => $tags]),
            $this->file(4, "Caf\xE9.mkv", '/library/Summer', ['codec' => 'VP9', 'lang' => 'de', 'audio' => 'FLAC | AC3', 'note' => 'Fill', 'title_tags' => '']),
        ];
        $rows = [];
        $lastFolder = null;
        foreach ($files as $file) {
            if ($mode === 'virtual' && $file['group_label'] !== $lastFolder) {
                $rows[] = ['__row_type' => 'folder', 'group_label' => $file['group_label'], 'file_count' => 2];
            }
            $lastFolder = $file['group_label'];
            $rows[] = $file;
        }

        $text = ['display' => ['type' => 'text'], 'default_format' => 'auto'];

        return [
            'rows' => $rows,
            'state' => ['view' => $view, 'q' => 'winter', 'additional_files' => ''],
            'meta' => ['mode' => $mode, 'filter_narrows' => false],
            'style_evaluator' => $this->styles(),
            'visible_column_keys' => [
                'file.filename', 'file.file_size', 'general.codec', 'general.lang', 'general.audio',
                'general.note', 'title.title_tags', 'task_result.verdict',
            ],
            'visible_column_configs' => [['key' => 'task_result.verdict', 'meta' => ['scope' => 'match', 'words' => []]]],
            'column_metadata' => [
                ['key' => 'file.filename', 'row_key' => 'filename', 'type' => 'filename'],
                ['key' => 'file.file_size', 'row_key' => 'file_size', 'type' => 'bytes'],
                ['key' => 'general.codec', 'row_key' => 'codec'] + $text,
                ['key' => 'general.lang', 'row_key' => 'lang'] + $text,
                ['key' => 'general.audio', 'row_key' => 'audio'] + $text,
                ['key' => 'general.note', 'row_key' => 'note'] + $text,
                ['key' => 'title.title_tags', 'row_key' => 'title_tags'] + $text,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function file(int $id, string $filename, string $folder, array $values): array
    {
        return [
            'id' => $id,
            'media_title_id' => 40 + $id,
            'file_path' => $folder . '/' . $filename,
            'filename' => $filename,
            'file_extension' => pathinfo($filename, PATHINFO_EXTENSION),
            'file_size' => 1_500_000_000 + $id,
            'exists' => true,
            'group_label' => $folder,
        ] + $values;
    }

    /** A style of every decoration kind: a Font Awesome, UTF, selfh.st and Iconify icon, an icon alone, a border and a fill. */
    private function styles(): StyleEvaluator
    {
        $style = static fn(string $id, string $field, string $value, array $decoration): array => [
            'id' => $id, 'enabled' => true, 'columns' => [['source' => 'general', 'field' => $field]],
            'operator' => 'eq', 'values' => [$value], 'decoration' => $decoration,
        ];
        $preset = new UiPreset(1, 'style', 'Copy', false, false, ['version' => 1, 'styles' => [
            $style('hevc', 'codec', 'HEVC', ['icon' => 'fa-star', 'iconColor' => '#ff0000']),
            $style('av1', 'codec', 'AV1', ['icon' => 'fa-closed-captioning', 'iconOnly' => true, 'iconColor' => '#00ae9e']),
            $style('h264', 'codec', 'H264', ['icon' => 'utf:★', 'iconOnly' => true]),
            $style('vp9', 'codec', 'VP9', ['icon' => 'fa-heart-#00ff00', 'textColor' => '#112233']),
            $style('zh', 'lang', 'zh', ['icon' => 'utf:🇨🇳', 'textColor' => '#cc0000']),
            $style('en', 'lang', 'en', ['icon' => 'md-movie', 'iconColor' => '#3366ff']),
            $style('fr', 'lang', 'fr', ['icon' => 'sh-plex', 'iconOnly' => true]),
            $style('de', 'lang', 'de', ['icon' => 'md-movie', 'iconOnly' => true]),
            $style('ac3', 'audio', 'AC3', ['borderColor' => '#ff8800']),
            $style('opus', 'audio', 'Opus', ['fillColor' => 'navy', 'borderColor' => 'navy']),
            $style('fill', 'note', 'Fill', ['fillColor' => '#ffcc00']),
        ]], '', '');

        return new StyleEvaluator([$preset], new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()));
    }

    private function gridRows(): MediaGridRows
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $pathDisplay = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $writePolicy = self::createStub(WritePolicy::class);
        $writePolicy->method('verdictFor')->willReturn(WriteVerdict::allowed());

        return new MediaGridRows(
            new MediaRowPresenterFactory(
                new LanguageUtils(),
                new ByteFormatter(),
                $pathDisplay,
                $config,
                new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
            ),
            $writePolicy,
            self::createStub(TitlePathResolver::class),
            $pathDisplay,
            self::createStub(\App\Web\Repositories\RunRemovedFileCounts::class),
            self::createStub(\App\Core\Utils\ResultHandler::class),
        );
    }
}
