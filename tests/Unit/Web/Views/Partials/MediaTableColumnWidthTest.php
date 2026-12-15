<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\MediaTable\Fields\HeaderLabelWidth;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\TaskResultColumns;
use PHPUnit\Framework\TestCase;

final class MediaTableColumnWidthTest extends TestCase
{
    public function testAdaptiveAndFixedWidthModesRenderTheirDistinctContracts(): void
    {
        $html = $this->renderTable();

        self::assertStringContainsString(
            '<col data-default-width="90px" data-column-key="audio.codec_id" style="width:90px;" data-width-mode="auto" data-auto-max-width="220px">',
            $html,
        );
        self::assertStringContainsString(
            '<col data-default-width="460px" data-column-key="file.filename" style="width:460px;" data-width-mode="fit-content">',
            $html,
        );
        self::assertStringContainsString(
            '<col data-default-width="90px" data-column-key="file.file_size" style="width:90px;">',
            $html,
        );
        self::assertStringContainsString(
            'data-tooltip="Drag to resize; double-click to fit loaded rows"',
            $html,
        );
    }

    /**
     * The partial is wired to {@see \App\Web\Presenters\HeaderLabelResolver}: two columns
     * that would both read "Format" are qualified, an unambiguous one is left alone, and
     * every header carries its identity tooltip.
     *
     * The resolver's own rules are covered by its unit test; what this asserts is that
     * the view actually calls it and emits the result.
     */
    public function testHeadersAreQualifiedOnCollisionAndAlwaysCarryAnIdentityTooltip(): void
    {
        $html = $this->renderCatalogTable(['video.format', 'audio.format', 'file.filename']);

        self::assertStringContainsString('<span class="media-table-header-label" data-tooltip="Video: Format">V:Format</span>', $html);
        self::assertStringContainsString('<span class="media-table-header-label" data-tooltip="Audio: Format">A:Format</span>', $html);
        self::assertStringContainsString('<span class="media-table-header-label" data-tooltip="File: Filename">Filename</span>', $html);
        self::assertDoesNotMatchRegularExpression(
            '/<th\b[^>]*\stitle=/',
            $html,
            'The resize handle inside the cell carries its own tooltip, so the full name sits on the label.',
        );
    }

    /**
     * An Auto provider column is as wide as the header it shows and says how narrow a narrow window
     * may draw it. Its "TMDB:" tag widens it only while TheTVDB's column of the same name shows.
     */
    public function testAProviderColumnIsAsWideAsTheHeaderItShows(): void
    {
        $alone = $this->renderCatalogTable(['themoviedb_title.certification', 'file.filename']);
        self::assertStringContainsString('<col data-default-width="120px" data-column-key="themoviedb_title.certification" style="width:120px;" data-width-mode="auto" data-auto-max-width="300px" data-header-width="120">', $alone);
        self::assertStringNotContainsString('data-column-key="file.filename" style="width:460px;" data-width-mode="auto" data-auto-max-width="840px" data-header-width', $alone, 'A column that is no provider\'s has no header width.');

        $both = $this->renderCatalogTable(['themoviedb_title.certification', 'thetvdb_title.certification']);
        self::assertStringContainsString('>TMDB:Certification</span>', $both);
        self::assertStringContainsString('<col data-default-width="220px" data-column-key="themoviedb_title.certification" style="width:220px;" data-width-mode="auto" data-auto-max-width="460px" data-header-width="164">', $both);
        self::assertStringContainsString('<col data-default-width="220px" data-column-key="thetvdb_title.certification" style="width:220px;" data-width-mode="auto" data-auto-max-width="460px" data-header-width="161">', $both);
    }

    /**
     * An Auto File Size column opens at 110 pixels, which hold its widest size, and its col says that
     * a size bar under its numbers takes the 120 pixels of its width level, so a fit to the numbers
     * never narrows the column and the bar. Overall Bit Rate fits its numbers, and a File Size column
     * a person set to a fixed width carries no such width.
     */
    public function testAnAutoFileSizeColumnGivesItsSizeBarItsWidthLevel(): void
    {
        $html = $this->renderCatalogTable(['file.file_size', 'general.overall_bit_rate', 'file.filename']);

        self::assertStringContainsString('<col data-default-width="110px" data-column-key="file.file_size" style="width:110px;" data-width-mode="auto" data-auto-max-width="300px" data-auto-bar-width="120px">', $html);
        self::assertStringContainsString('<col data-default-width="100px" data-column-key="general.overall_bit_rate" style="width:100px;" data-width-mode="auto" data-auto-max-width="380px">', $html);
        self::assertStringNotContainsString('data-auto-bar-width', $this->renderTable(), 'A File Size column set to 90 pixels keeps its width and its shorter bar.');
    }

    /** A preset that writes Modified as the time since it opens the column narrower than one that shows the time. */
    public function testARelativeDateOpensNarrowerThanOneWithItsTime(): void
    {
        $catalog = MediaColumnReferenceCatalog::columns();
        foreach (['datetime' => '160px', 'relative' => '140px'] as $format => $width) {
            $html = $this->renderTable(
                ['file.file_mtime'],
                [['key' => 'file.file_mtime', 'width' => 'auto', 'format' => $format, 'label' => 'Modified']],
                [$catalog['file.file_mtime']],
            );

            self::assertStringContainsString('<col data-default-width="' . $width . '" data-column-key="file.file_mtime" style="width:' . $width . ';" data-width-mode="auto" data-auto-max-width="380px">', $html);
        }
    }

    /** A label the user typed reaches the header verbatim, tooltip still truthful. */
    public function testACustomLabelSurvivesTheRenderUnchanged(): void
    {
        $html = $this->renderCatalogTable(['video.format', 'audio.format'], ['audio.format' => 'Sound Format']);

        self::assertStringContainsString('<span class="media-table-header-label" data-tooltip="Audio: Format">Sound Format</span>', $html);
        self::assertStringNotContainsString('A:Format', $html);
        self::assertStringContainsString(
            '<span class="media-table-header-label" data-tooltip="Video: Format">Format</span>',
            $html,
            'With the clash renamed away, the remaining Format column has nothing to disambiguate against.',
        );
    }

    /**
     * The results view injects a task's result columns as synthetic configs with no
     * catalog metadata row (built here by the real {@see TaskResultColumns} so this
     * cannot drift from the injected shape). Their headers must show the declared
     * label, never the raw `task_result.*` key.
     */
    public function testATaskResultHeaderShowsItsDeclaredLabelNotItsRawKey(): void
    {
        $catalog = MediaColumnReferenceCatalog::columns();
        $taskConfigs = (new TaskResultColumns(new TaskRegistry()))->toPresetColumnsFor([
            ['key' => 'fixed_count', 'label' => 'Fixed', 'type' => 'integer', 'scope' => 'file'],
        ]);

        $html = $this->renderTable(
            ['file.filename', 'task_result.fixed_count'],
            array_merge(
                [['key' => 'file.filename', 'width' => 'auto', 'label' => $catalog['file.filename']['label']]],
                $taskConfigs,
            ),
            [$catalog['file.filename']],
        );

        self::assertStringContainsString('<span class="media-table-header-label" data-tooltip="Task run values: Fixed">Fixed</span>', $html);
        self::assertStringNotContainsString(
            '>task_result.fixed_count<',
            $html,
            'The raw column key must never surface as a header label or tooltip.',
        );
    }

    /**
     * A task chooses its result columns' names and types, so no catalog row gives them a width.
     * An Auto result column is as wide as its values' kind needs, a number 90 pixels, a finder's
     * Result 120, and a text 160, or as wide as its header where the header is wider, and a narrow
     * window never draws it narrower than that header.
     */
    public function testATaskResultColumnIsWideEnoughForItsHeaderAndItsValues(): void
    {
        $catalog = MediaColumnReferenceCatalog::columns();
        $taskConfigs = (new TaskResultColumns(new TaskRegistry()))->toPresetColumnsFor([
            ['key' => 'fixed_count', 'label' => 'Fixed', 'type' => 'integer', 'scope' => 'file'],
            ['key' => 'deviation_pct', 'label' => 'Bitrate Deviation %', 'type' => 'decimal', 'scope' => 'file'],
            ['key' => 'match', 'label' => 'Result', 'type' => 'text', 'scope' => 'match'],
            ['key' => 'reason', 'label' => 'Reason', 'type' => 'text', 'scope' => 'file'],
        ]);

        $html = $this->renderTable(
            ['file.filename', 'task_result.fixed_count', 'task_result.deviation_pct', 'task_result.match', 'task_result.reason'],
            array_merge(
                [['key' => 'file.filename', 'width' => 'auto', 'label' => $catalog['file.filename']['label']]],
                $taskConfigs,
            ),
            [$catalog['file.filename']],
        );

        $expected = [
            'fixed_count'   => ['90px', '220px', 'Fixed'],
            'deviation_pct' => ['220px', '460px', 'Bitrate Deviation %'],
            'match'         => ['120px', '300px', 'Result'],
            'reason'        => ['160px', '380px', 'Reason'],
        ];
        foreach ($expected as $field => [$width, $maximum, $label]) {
            self::assertStringContainsString(
                '<col data-default-width="' . $width . '" data-column-key="task_result.' . $field . '" style="width:' . $width . ';" data-width-mode="auto" data-auto-max-width="' . $maximum . '" data-header-width="' . HeaderLabelWidth::header($label) . '">',
                $html,
                "The result column {$field} is as wide as its values and its header.",
            );
        }
    }

    /**
     * Renders the partial with real catalog metadata for the given columns.
     *
     * @param list<string>          $columnKeys
     * @param array<string, string> $customLabels
     */
    private function renderCatalogTable(array $columnKeys, array $customLabels = []): string
    {
        $catalog = MediaColumnReferenceCatalog::columns();

        $columnMetadata = [];
        $visibleColumnConfigs = [];
        foreach ($columnKeys as $key) {
            self::assertArrayHasKey($key, $catalog, "Fixture references an unknown column: {$key}");
            $columnMetadata[] = $catalog[$key];
            // The column builder writes the catalog default into every saved config.
            $visibleColumnConfigs[] = [
                'key'   => $key,
                'width' => 'auto',
                'label' => $customLabels[$key] ?? $catalog[$key]['label'],
            ];
        }

        return $this->renderTable($columnKeys, $visibleColumnConfigs, $columnMetadata);
    }

    /**
     * @param list<string>|null                     $columnKeys           defaults to the width fixture
     * @param list<array<string, mixed>>|null       $visibleColumnConfigs
     * @param list<array<string, mixed>>|null       $columnMetadata
     */
    private function renderTable(
        ?array $columnKeys = null,
        ?array $visibleColumnConfigs = null,
        ?array $columnMetadata = null,
    ): string {
        $rows = [];
        $state = ['view' => 'flat'];
        $meta = [
            'page' => 1,
            'per_page' => 100,
            'total_rows' => 0,
            'returned_rows' => 0,
            'total_pages' => 1,
            'mode' => 'paged',
        ];
        $visibleColumnKeys = $columnKeys ?? ['audio.codec_id', 'file.filename', 'file.file_size'];
        $visibleColumnConfigs ??= [
            ['key' => 'audio.codec_id', 'width' => 'auto'],
            ['key' => 'file.filename', 'width' => 'max-content'],
            ['key' => 'file.file_size', 'width' => '90px'],
        ];
        $columnMetadata ??= [
            [
                'key' => 'audio.codec_id',
                'label' => 'Codec ID',
                'sort_key' => '',
                'default_width' => '90px',
                'auto_max_width' => '220px',
            ],
            [
                'key' => 'file.filename',
                'label' => 'Filename',
                'sort_key' => 'filename',
                'default_width' => '460px',
                'auto_max_width' => '840px',
            ],
            [
                'key' => 'file.file_size',
                'label' => 'File Size',
                'sort_key' => '',
                'default_width' => '90px',
                'auto_max_width' => '220px',
            ],
        ];

        ob_start();
        try {
            include dirname(__DIR__, 5) . '/src/Web/Views/partials/media-table.php';

            $html = ob_get_contents();

            return is_string($html) ? $html : '';
        } finally {
            ob_end_clean();
        }
    }
}
