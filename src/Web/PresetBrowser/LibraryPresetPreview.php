<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Database\MainConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\ViewEscape;
use App\Web\PresetPreview\PresetPreview;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\PreviewTable;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\StyleEvaluator;
use Override;

/**
 * A preset drawn over the person's own library, the Preview tab of its details: how many files a
 * filter finds or a style marks, and the first hundred of them as the table draws them, under a
 * column preset's own columns and widths, or a style preset's own styles. A column or filter
 * preset is drawn with the style presets the person's Media page has on.
 *
 * A style's count stops past {@see self::MARKED_CAP} files, because a style with hundreds of
 * conditions costs milliseconds a file and most files meet one of them, so a count of the whole
 * library took 20 s and more. Past the cap the drawing is of the library's first files with the
 * style on them, which costs what the Media page's first page costs. A style that marks fewer
 * files draws the files it marks.
 *
 * The library's total, which every drawing shows, is stored once for every process, and the
 * process that changed the files counts it again, as the counts of the top bar are, because
 * counting every file took 120 ms warm on a library of more than 500,000 files.
 *
 * It reads the library through the table's own query and cell classes, writes nothing, and sends
 * nothing anywhere. A filter with a rule this version cannot apply is refused, as an import is. One
 * drawing runs at a time, {@see LibraryDrawTurn}, and a drawing its page dropped stops before its next
 * step.
 *
 * @phpstan-type Yours array{found: int, total: int, table_html: string, milliseconds: int, more: bool}
 */
final readonly class LibraryPresetPreview implements SharedCountSource
{
    /** The files drawn, about a screen of the table, enough to judge a preset by. */
    public const int ROWS = 100;

    /** How many files a style's count reads before it says "more than" this many. */
    public const int MARKED_CAP = 1_000;

    /** The columns a style's drawing shows beside the file name. */
    private const int STYLE_COLUMNS = 6;

    private PresetPreview $preview;

    public function __construct(
        MainConnection $main,
        SqliteRunnerFactory $runners,
        LoggerInterface $logger,
        MediaRowEnrichmentRepository $enrichment,
        MediaRowColumnResolver $columnResolver,
        MediaFilterRuleResolver $ruleResolver,
        private ResultHandler $resultHandler,
        private LibraryDrawTurn $turn,
        CalculatedRollupMaterializer $rollups,
        MediaTableRepository $table,
        private SharedCounts $kept,
    ) {
        $this->preview = PresetPreviewFactory::overLibrary(
            $runners->createStatementRunner($main->getDb(), $logger, SqliteRetryPolicy::defaultWrite()),
            $enrichment,
            $columnResolver,
            $ruleResolver,
            $resultHandler,
            $rollups,
            $table->inFolderRequest(...),
        );
    }

    /**
     * @param array<int|string, mixed> $config A checked config, as a save stores it.
     * @param string $drawId The page's ID of this drawing, which {@see LibraryDrawTurn::drop()} names to drop it.
     * @param StyleEvaluator|null $pageStyles The style presets the person's Media page has on, which a
     *                                        column or filter preset is drawn with.
     * @return Result<Yours>
     */
    public function draw(string $kind, array $config, string $drawId = '', ?StyleEvaluator $pageStyles = null): Result
    {
        return $this->turn->hold(fn(): Result => $this->drawn($kind, $config, $drawId, $pageStyles), $drawId);
    }

    /**
     * How many files the library holds as the Media table shows it, the files of work folders left
     * out, stored for every process.
     *
     * @return Result<int>
     */
    public function total(): Result
    {
        return $this->kept->remember('preview-library-total', fn(): Result => $this->preview->count([]));
    }

    /** Counts the library's total again when a write left it stale. */
    #[Override]
    public function refreshSharedCounts(): void
    {
        $this->total()->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<int|string, mixed> $config
     * @param string $drawId The drawing's ID, whose drop {@see LibraryDrawTurn::isDropped()} answers before each step.
     * @return Result<Yours>
     */
    private function drawn(string $kind, array $config, string $drawId, ?StyleEvaluator $pageStyles): Result
    {
        $started = hrtime(true);
        $total = $this->total();
        if ($total->isFailure() || $this->turn->isDropped($drawId)) {
            return $total->isFailure() ? $total : LibraryDrawTurn::droppedAnswer();
        }
        [$rules, $columns, $style] = match ($kind) {
            'filter' => [self::filterRules($config), self::filterColumns($config), $pageStyles],
            'style'  => [StyleMatchRules::of($config), self::styleColumns($config), $config],
            default  => [[], $config, $pageStyles],
        };
        $isStyle = $kind === 'style';
        // A style's count names the files it marks, so a style under its cap draws those files.
        $marked = $isStyle && $rules !== [] ? $this->preview->idsUpTo($rules, self::MARKED_CAP, true) : null;
        $found = match (true) {
            $marked !== null => $marked->isFailure() ? $marked : Result::successWithInt(count($marked->getValue())),
            $rules === []    => $total,
            default          => $this->preview->count($rules),
        };
        if ($found->isFailure() || $this->turn->isDropped($drawId)) {
            return $found->isFailure() ? $found : LibraryDrawTurn::droppedAnswer();
        }
        $more = $isStyle && $found->getValue() > self::MARKED_CAP;
        $page = $marked !== null && $marked->isSuccess() && !$more
            ? $this->preview->pageOf($columns, $style, $marked->getValue(), self::ROWS)
            : $this->preview->page($columns, $style, $more ? [] : $rules, self::ROWS, $isStyle);
        if ($page->isFailure()) {
            return $page;
        }

        return Result::successWithArray([
            'found'        => $more ? self::MARKED_CAP : $found->getValue(),
            'more'         => $more,
            'total'        => $total->getValue(),
            'table_html'   => self::tableHtml($page->getValue(), $kind === 'filter'),
            'milliseconds' => (int) ((hrtime(true) - $started) / 1_000_000),
        ], 'Drew a ' . $kind . ' preset over the library.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int|string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private static function filterRules(array $config): array
    {
        return array_values(array_map(Cast::toStringKeyedArray(...), Cast::toList($config[UiPreset::FILTER_RULES_KEY] ?? null)));
    }

    /**
     * The file name and each field the rules read.
     *
     * @param array<int|string, mixed> $config
     * @return list<array{key: string}>
     */
    private static function filterColumns(array $config): array
    {
        $keys = ['file.filename' => true];
        foreach (self::filterRules($config) as $rule) {
            if (isset($rule['source'], $rule['field'])) {
                $keys[Cast::toString($rule['source']) . '.' . Cast::toString($rule['field'])] = true;
            }
        }

        return array_map(static fn(string $key): array => ['key' => $key], array_keys($keys));
    }

    /**
     * The file name and the columns the most styles mark.
     *
     * @param array<int|string, mixed> $config
     * @return list<array{key: string}>
     */
    private static function styleColumns(array $config): array
    {
        $counts = [];
        foreach (Cast::toList($config['styles'] ?? null) as $style) {
            foreach (Cast::toList(Cast::toStringKeyedArray($style)['columns'] ?? null) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $key = Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        unset($counts['file.filename']);
        arsort($counts);

        return array_map(static fn(string $key): array => ['key' => $key], ['file.filename', ...array_slice(array_keys($counts), 0, self::STYLE_COLUMNS)]);
    }

    /** The drawing as the table's own markup, with each cell as its presenter drew it. */
    private static function tableHtml(PreviewTable $table, bool $isFilter): string
    {
        $html = '<table class="media-table media-table--col-widths"><colgroup>';
        foreach ($table->columns as $column) {
            $html .= '<col style="--col:' . ViewEscape::escape($column['width']) . '">';
        }
        $html .= '</colgroup><thead><tr>';
        foreach ($table->columns as $column) {
            $html .= '<th data-column-key="' . ViewEscape::escape($column['key']) . '">' . ViewEscape::escape($column['label']) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($table->rows as $row) {
            $html .= '<tr class="media-row"' . ($isFilter ? ' data-filter-match="1"' : '') . '>';
            foreach ($table->columns as $position => $column) {
                $align = $column['align'] === '' ? '' : ' data-align="' . ViewEscape::escape($column['align']) . '"';
                $html .= '<td data-column-key="' . ViewEscape::escape($column['key']) . '"' . $align . '><div class="vc' . ($column['key'] === 'file.filename' ? ' vc-filename' : '') . '">' . $row['cells'][$position] . '</div></td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }
}
