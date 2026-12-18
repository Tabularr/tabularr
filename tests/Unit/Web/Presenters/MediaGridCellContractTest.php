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
use App\Web\Presenters\MediaGridRows;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Presenters\SearchMatchHighlighter;
use App\Web\Query\WaitingMediaInfo;
use App\Web\Services\IconAvailability;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The server half of the media grid's cell contract: one rendered cell of every kind the
 * presenter, the icon renderer, a style decoration, a title tag chip and a folder row write.
 *
 * The cells live in `tests/Fixtures/MediaGrid/cells.json`, which the grid's cell compiler is
 * tested against in `tests/js/media-grid-cells.test.js`. A change to what a cell writes fails
 * here first. Run with `UPDATE_GRID_CELL_FIXTURE=1` to write the fixture again, then make the
 * compiler's test pass against it.
 */
final class MediaGridCellContractTest extends TestCase
{
    private const string FIXTURE = '/tests/Fixtures/MediaGrid/cells.json';

    public function testTheFixtureHoldsEveryCellKindAsTheServerWritesIt(): void
    {
        $cells = $this->cells();
        $json = json_encode($cells, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $path = dirname(__DIR__, 4) . self::FIXTURE;

        if (getenv('UPDATE_GRID_CELL_FIXTURE') === '1') {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o777, true);
            }
            file_put_contents($path, $json);
        }

        self::assertFileExists($path, 'Run with UPDATE_GRID_CELL_FIXTURE=1 to write the fixture.');
        self::assertSame(
            (string) file_get_contents($path),
            $json,
            'A cell changed. Run with UPDATE_GRID_CELL_FIXTURE=1, then update the grid cell compiler and its test.',
        );
    }

    /** @return array<string, string> */
    private function cells(): array
    {
        $cells = [];
        $plain = $this->presenter(null, ['mkv' => 'fa-file-video-#00ae9e']);

        $cells['text.plain'] = $this->cell($plain, 'WEBDL-1080p');
        $cells['text.escaped'] = $this->cell($plain, 'Tom & Jerry <Uncut> "Pilot"');
        $cells['text.dash'] = $this->cell($plain, '');
        $cells['text.multi'] = $this->cell($plain, 'AAC | AC3 | DTS');
        // A value Tabularr is working out again, faded, with the tooltip that says so.
        $cells['text.waiting'] = $plain->renderCellFromMetadata(
            'general.cell',
            ['id' => 7, 'value' => '1:58:04', WaitingMediaInfo::ROW_KEY => ['general.cell']],
            ['general.cell' => ['row_key' => 'value', 'display' => ['type' => 'text'], 'default_format' => 'auto']],
            [],
        );

        $file = ['id' => 7, 'filename' => 'Winter Camp (2024).mkv', 'file_extension' => 'mkv'];
        $filenameMeta = ['file.filename' => ['row_key' => 'filename', 'display' => ['type' => 'text'], 'default_format' => 'auto']];
        $cells['filename.icon'] = $plain->renderCellFromMetadata('file.filename', $file, $filenameMeta, []);
        $cells['filename.search'] = $this->presenter(null, ['mkv' => 'fa-file-video'], 'winter')
            ->renderCellFromMetadata('file.filename', $file, $filenameMeta, []);
        $cells['filename.deco_icon'] = $this->styled('file.filename', 'Winter Camp (2024).mkv', ['icon' => 'fa-star', 'iconColor' => '#ffcc00', 'textColor' => '#112233'])
            ->renderCellFromMetadata('file.filename', $file, $filenameMeta, []);
        $cells['filename.icon_only'] = $this->styled('file.filename', 'Winter Camp (2024).mkv', ['icon' => 'fa-star', 'iconOnly' => true])
            ->renderCellFromMetadata('file.filename', $file, $filenameMeta, []);

        $decorations = [
            'deco.text_color' => ['textColor' => '#112233'],
            'deco.border' => ['borderColor' => 'style-red', 'textColor' => 'style-red'],
            'deco.fill' => ['fillColor' => '#ffcc00'],
            'deco.fill_soft' => ['fillColor' => '#ffcc00', 'fillSoft' => true],
            'deco.fill_dark' => ['fillColor' => 'navy', 'borderColor' => 'navy'],
            'deco.icon_fa' => ['icon' => 'fa-star', 'iconColor' => '#ff0000'],
            'deco.icon_fa_hex' => ['icon' => 'fa-heart-#00ff00'],
            'deco.icon_utf' => ['icon' => 'utf:★', 'iconColor' => 'gold'],
            'deco.icon_selfhst' => ['icon' => 'sh-plex'],
            'deco.icon_iconify' => ['icon' => 'md-movie', 'iconColor' => '#3366ff'],
            'deco.icon_only' => ['icon' => 'fa-closed-captioning', 'iconOnly' => true, 'iconColor' => '#00ae9e'],
        ];
        foreach ($decorations as $id => $decoration) {
            $cells[$id] = $this->cell($this->styled('general.cell', 'HEVC', $decoration), 'HEVC');
        }
        $cells['deco.icon_flag'] = $this->cell(
            $this->styled('general.cell', 'zh', ['icon' => 'utf:🇨🇳', 'textColor' => '#cc0000']),
            'zh',
        );
        $cells['deco.multi'] = $this->cell($this->styled('general.cell', 'AC3', ['borderColor' => '#ff8800']), 'AAC | AC3');

        $shapes = [
            'shape.bar' => ['display' => ['as' => 'bar', 'color' => 'style-teal']],
            'shape.behind' => ['display' => ['as' => 'bar', 'form' => 'behind', 'color' => 'style-teal'], 'textColor' => '#112233'],
            'shape.tint' => ['display' => ['as' => 'bar', 'form' => 'tint', 'color' => 'style-teal']],
            'shape.under' => ['display' => ['as' => 'bar', 'form' => 'under', 'color' => 'style-teal']],
            'shape.under_wide' => ['display' => ['as' => 'bar', 'form' => 'under-wide', 'color' => 'style-teal']],
            'shape.above' => ['display' => ['as' => 'bar', 'form' => 'above', 'color' => 'style-teal']],
            'shape.stars' => ['display' => ['as' => 'stars']],
            'shape.meter' => ['display' => ['as' => 'meter', 'number' => true, 'scale' => ['style-red', 'style-amber', 'style-green']]],
            'shape.text' => ['display' => ['as' => 'value', 'scale' => ['style-red', '#00ff00']]],
            'shape.pill' => ['display' => ['as' => 'value', 'scale' => ['style-red', 'style-green'], 'on' => 'pill'], 'fillColor' => '#ffcc00'],
            'shape.icon' => ['display' => ['as' => 'bar'], 'icon' => 'fa-star', 'borderColor' => '#ff8800'],
            'shape.icon_only' => ['display' => ['as' => 'bar'], 'icon' => 'fa-closed-captioning', 'iconOnly' => true],
        ];
        $ratingMeta = ['title.rating_imdb' => ['row_key' => 'rating', 'display' => ['type' => 'decimal'], 'default_format' => 'decimal_1']];
        foreach ($shapes as $id => $decoration) {
            $cells[$id] = $this->styled('title.rating_imdb', '8.4', $decoration)
                ->renderCellFromMetadata('title.rating_imdb', ['id' => 7, 'rating' => 8.4], $ratingMeta, []);
        }
        $cells['shape.empty'] = $this->styled('title.rating_imdb', '', ['display' => ['as' => 'stars']], 'neq')
            ->renderCellFromMetadata('title.rating_imdb', ['id' => 7, 'rating' => null], $ratingMeta, []);

        $tags = implode(chr(30), [
            implode(chr(31), ['anime', 'Anime', 'style-purple', '']),
            implode(chr(31), ['kids', 'Kids', '#22aa44', 'fa-child']),
            implode(chr(31), ['4k', '4K', '', '']),
            implode(chr(31), ['hdr', 'HDR', 'style-orange', '']),
            implode(chr(31), ['atmos', 'Atmos', 'style-blue', '']),
        ]);
        $cells['tags.chips'] = $plain->renderCellFromMetadata(
            'title.title_tags',
            ['id' => 7, 'title_tags' => $tags],
            ['title.title_tags' => ['row_key' => 'title_tags', 'display' => ['type' => 'text'], 'default_format' => 'auto']],
            [],
        );

        $resultConfig = ['task_result.verdict' => ['meta' => ['scope' => 'match', 'words' => []]]];
        $cells['result.match'] = $plain->renderCellFromMetadata(
            'task_result.verdict',
            ['id' => 7, '__task_result' => ['state' => TaskResultState::Match, 'report_summary' => 'Two subtitle tracks share a language.']],
            [],
            $resultConfig,
        );
        $cells['result.value'] = $plain->renderCellFromMetadata(
            'task_result.size_after',
            ['id' => 7, '__task_result' => ['file_values' => ['size_after' => 'AAC | Opus']]],
            [],
            ['task_result.size_after' => ['meta' => ['scope' => 'file', 'type' => 'text']]],
        );
        $cells['result.empty'] = $plain->renderCellFromMetadata(
            'task_result.size_after',
            ['id' => 7],
            [],
            ['task_result.size_after' => ['meta' => ['scope' => 'file', 'type' => 'text']]],
        );

        $folders = $this->gridRows()->rows(
            [
                'rows' => [
                    ['__row_type' => 'folder', 'group_label' => '/library/Show (2024)/Season 01', 'file_count' => 1234, 'match_count' => 5],
                    ['__row_type' => 'folder', 'group_label' => '', 'file_count' => 2],
                ],
                'state' => ['view' => 'folder'],
                'meta' => ['mode' => 'virtual'],
            ],
            [],
            null,
            ['/library'],
        );
        $cells['folder.label'] = implode('', $folders[0]['cells']);
        $cells['folder.missing'] = implode('', $folders[1]['cells']);

        return $cells;
    }

    private function cell(MediaRowPresenter $presenter, string $value): string
    {
        return $presenter->renderCellFromMetadata(
            'general.cell',
            ['id' => 7, 'value' => $value],
            ['general.cell' => ['row_key' => 'value', 'display' => ['type' => 'text'], 'default_format' => 'auto']],
            [],
        );
    }

    /** @param array<string, mixed> $decoration */
    private function styled(string $key, string $value, array $decoration, string $operator = 'eq'): MediaRowPresenter
    {
        [$source, $field] = explode('.', $key, 2);
        $preset = new UiPreset(1, 'style', 'Cell', false, false, ['version' => 1, 'styles' => [[
            'id' => 'cell', 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]],
            'operator' => $operator, 'values' => [$value], 'decoration' => $decoration,
        ]]], '', '');

        return $this->presenter(new StyleEvaluator(
            [$preset],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        ), ['mkv' => 'fa-file-video']);
    }

    /** @param array<string, string> $fileIconMap */
    private function presenter(?StyleEvaluator $evaluator, array $fileIconMap, string $search = ''): MediaRowPresenter
    {
        return new MediaRowPresenter(
            $fileIconMap,
            new DateFormatter('absolute', 'UTC'),
            $evaluator,
            new LanguageUtils(),
            new ByteFormatter(),
            searchMatches: SearchMatchHighlighter::fromQuery($search),
        );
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
