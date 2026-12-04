<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\Core\Utils\CsvWriter;
use App\Tasks\System\ViewExport\MediaViewRows;
use App\Tasks\System\ViewExport\ViewExportCounts;

/**
 * A table view for Export Table View as CSV tests: the header row, then the rows in blocks, with the
 * progress reported after each block as the table's own source reports it.
 */
final class FakeMediaViewRows implements MediaViewRows
{
    /** The view query the last write was asked for. */
    public string $askedFor = '';

    /** The blocks written so far. */
    public int $blocksWritten = 0;

    /** The files the write reports as purged before their rows were read. */
    public int $purged = 0;

    /** A message the write fails with before writing anything, or "" to write. */
    public string $failure = '';

    /**
     * @param list<list<string>> $rows The header first.
     * @param positive-int $blockSize
     */
    public function __construct(private readonly array $rows, private readonly int $blockSize = 100) {}

    /** @return Result<ViewExportCounts> */
    #[\Override]
    public function write(string $viewQuery, CsvWriter $csv, \Closure $progress): Result
    {
        $this->askedFor = $viewQuery;
        if ($this->failure !== '') {
            return Result::runtimeFailure($this->failure);
        }
        $csv->writeRow($this->rows[0] ?? []);
        $body = array_slice($this->rows, 1);
        $written = 0;
        foreach (array_chunk($body, $this->blockSize) as $block) {
            foreach ($block as $row) {
                $csv->writeRow($row);
                $written++;
            }
            $this->blocksWritten++;
            if (!$progress($written, count($body))) {
                return Result::runtimeFailure('The export stopped.');
            }
        }

        return Result::successWithObject(new ViewExportCounts($written, $this->purged));
    }
}
