<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\System\ViewExport\MediaViewRows;
use App\Tasks\System\ViewExport\ViewExportCounts;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\HeaderLabelResolver;
use App\Web\Presenters\MediaGridRows;

/**
 * Answers Export Table View as CSV with the media table's own rows: the same query, the same cells read
 * as text, and the same header labels the table draws.
 *
 * It reads one list of the view's files and then their rows, {@see BLOCK_ROWS} at a time, so a
 * row is written once whatever changes during the run, and a run holds one block in memory
 * however large the view is. The tree view lists folders rather than files, so it exports as the
 * flat view of its scope.
 */
final class MediaViewCsvRows implements MediaViewRows
{
    /** The rows each read takes, which is the most a run holds at once. */
    public const int BLOCK_ROWS = 1000;

    /**
     * The mark a cell with no value shows, which {@see \App\Web\Presenters\MediaRowPresenter}
     * also reads as no value. The file leaves such a cell empty, so a spreadsheet sees a blank.
     */
    private const string BLANK_CELL = '-';

    /** Query parameters that page or pin the grid rather than name the view. */
    private const array PAGING_PARAMS = ['page', 'known_total_rows'];

    public function __construct(
        private readonly MediaTableService $mediaTableService,
        private readonly MediaGridRows $gridRows,
        private readonly FileIconService $fileIconService,
        private readonly DateFormatterFactory $dateFormatterFactory,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<ViewExportCounts> */
    #[\Override]
    public function write(string $viewQuery, CsvWriter $csv, \Closure $progress): Result
    {
        $iconMap = $this->fileIconService->buildExtensionMap();
        $dateFormatter = $this->dateFormatterFactory->create();
        $written = 0;
        $started = false;
        $stopped = false;

        $read = $this->mediaTableService->streamRows(
            self::state(self::viewParams($viewQuery)),
            self::BLOCK_ROWS,
            function (array $payload, int $total) use ($csv, $progress, $iconMap, $dateFormatter, &$written, &$started, &$stopped): bool {
                if (!$started) {
                    $started = true;
                    $csv->writeRow($this->headerRow($payload));
                }
                foreach ($this->gridRows->textCells($payload, $iconMap, $dateFormatter) as $cells) {
                    $csv->writeRow(array_map(static fn(string $cell): string => $cell === self::BLANK_CELL ? '' : $cell, $cells));
                    $written++;
                }
                $stopped = !$progress($written, $total);

                return !$stopped;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::runtimeFailure('The view could not be read: ' . ReaderMessage::of($read))->withCause($read)->withCategory(LogCategory::forClass(self::class));
        }
        if ($stopped) {
            return Result::runtimeFailure('The export stopped after ' . CountFormatter::withNoun($written, 'row', 'rows') . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new ViewExportCounts($written, $read->getValue()), 'The view was written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The view's query parameters with paging removed and the tree view read as flat.
     *
     * @return array<string, mixed>
     */
    public static function viewParams(string $viewQuery): array
    {
        parse_str(ltrim(trim($viewQuery), '?'), $parsed);
        $query = [];
        foreach ($parsed as $key => $value) {
            if (!in_array((string) $key, self::PAGING_PARAMS, true)) {
                $query[(string) $key] = $value;
            }
        }
        if (($query['view'] ?? '') === 'tree') {
            $query['view'] = 'flat';
        }

        return $query;
    }

    /** @param array<string, mixed> $query */
    private static function state(array $query): MediaQueryState
    {
        $request = Request::fromInputs(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ui/media/rows'], $query, [], [], static fn(): string => '');
        $state = MediaQueryState::fromRequest($request);
        $state->sortExplicit = trim(Cast::toString($query['sort'] ?? '')) !== '';

        return $state;
    }

    /**
     * The visible columns' header labels, qualified where two would read alike, as the table
     * heads them.
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function headerRow(array $payload): array
    {
        $columns = $this->gridRows->columns($payload);
        $labels = (new HeaderLabelResolver())->resolve($columns['keys'], $columns['configs'], $columns['metadata']);
        $row = [];
        foreach ($columns['keys'] as $key) {
            $row[] = $labels[$key]['label'] ?? $key;
        }

        return $row;
    }
}
