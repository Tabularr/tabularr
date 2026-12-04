<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\MediaProcessing\Pipeline\Models\FileReplacement;

/**
 * The report line that names both names when an install shortened a file name through
 * {@see LongNamePolicy}, so the monitor shows the name asked for beside the one written.
 */
final class ShortenedNameReport
{
    public const string SUMMARY = 'Name shortened';

    private function __construct() {}

    /** The outcome with the shortened name added to its report, or unchanged when nothing was shortened. */
    public static function annotate(ProcessOutcome $outcome, ?FileReplacement $replacement): ProcessOutcome
    {
        if ($replacement?->requestedPath === null) {
            return $outcome;
        }
        return $outcome->withReport(self::withShortened(
            $outcome->report ?? FileReport::summary(self::SUMMARY),
            basename($replacement->requestedPath),
            basename($replacement->installedPath),
        ));
    }

    /**
     * The report with a line naming both names when `$writtenName` differs from
     * `$requestedName`, or unchanged when they are the same. A rename task whose own option
     * chose the mode passes it as `$override`.
     */
    public static function withShortened(FileReport $report, string $requestedName, string $writtenName, ?LongNameMode $override = null): FileReport
    {
        if ($requestedName === $writtenName) {
            return $report;
        }

        return $report->withDetail(FileReportDetail::text(sprintf(
            'Name shortened to fit %s: %s became %s',
            LongNamePolicy::reference($override),
            $requestedName,
            $writtenName,
        )));
    }
}
