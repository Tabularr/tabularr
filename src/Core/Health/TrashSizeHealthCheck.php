<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Config\Config;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Warns when the trash directory has grown past `tasks.trash.size_warning_gb`.
 *
 * Trash is the one directory this app fills and never empties on its own unless the user
 * turns on {@see \App\Tasks\Housekeeping\TrashRetentionSweeper}, which is off by default. The
 * threshold is a number the user chose, because a large trash on a 2 TB scratch disk and a
 * large trash on a 240 GB SSD are different numbers and the app cannot guess which it is on.
 *
 * The warning is off by default, where `0` means no warning, like the retention setting it
 * complements. A threshold nobody set is not a fault.
 *
 * The check reads a measurement and never takes one. {@see HealthCheck} may stat a file and
 * may not do real work, because it runs on the request path behind the topbar badge, and the
 * trash tree is on the media filesystem and can be enormous. The walk belongs to
 * {@see \App\Tasks\Housekeeping\DirectorySizeMeter} inside the scheduled cleanup task, and this
 * reads the number it left behind at the cost of one `file_get_contents` of a few hundred
 * bytes.
 *
 * The warning is as fresh as the last saved measurement, and the message says when the
 * measurement was taken rather than implying it is live. A user who has never run the task
 * sees nothing, because a missing measurement reads as unknown rather than as zero bytes.
 */
final class TrashSizeHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'trash.oversized';

    /** The report key that {@see \App\Tasks\Housekeeping\DirectorySizeMeter} writes trash under. */
    private const string REPORT_KEY = 'trash';

    private const int BYTES_PER_GB = 1073741824;

    public function __construct(
        private readonly Config              $config,
        private readonly DirectorySizeReport $report,
        private readonly ByteFormatter       $byteFormatter,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $thresholdGb = $this->config->settingInt('tasks.trash.size_warning_gb');
        if ($thresholdGb <= 0) {
            return [];
        }

        $measurement = $this->report->forKey(self::REPORT_KEY, $problem);
        if ($measurement === null) {
            // A report that is there but does not read is no measurement, so its problem is a
            // warning, which the Events page lists as the row below says, and one that was never
            // written is a measurement still to come, which the trash survey writes.
            if ($problem === null) {
                return [];
            }
            Result::success($problem, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return [HealthIssue::notChecked(self::KEY, 'Could not check the size of the Trash folder', 'its last measurement of the Trash folder', 'the Trash folder is larger than your warning size')];
        }

        $thresholdBytes = $thresholdGb * self::BYTES_PER_GB;
        if ($measurement['bytes'] <= $thresholdBytes) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'Trash folder is larger than your warning size',
                message: $this->message($measurement, $thresholdGb),
                actionUrl: '/settings/trash',
                actionLabel: 'Open Trash Settings',
            ),
        ];
    }

    /**
     * @param array{bytes: int, files: int, complete: bool, measured_at: int} $measurement
     */
    private function message(array $measurement, int $thresholdGb): string
    {
        $size = $this->byteFormatter->format($measurement['bytes']);
        // The figure reads as "at least" when the walk hit its entry budget, because the
        // number is a lower bound.
        $prefix = $measurement['complete'] ? '' : 'at least ';

        // No date here, because DateFormatter is the one authority for how a timestamp is
        // shown and it is a display-layer service this check does not hold. Settings, Status
        // renders the same measurement with its own stamp, formatted for the user's
        // preference.
        return sprintf(
            'The trash folder held %s%s across %s at its last measurement, '
            . 'over your %d GB warning size. Empty it, or set a trash retention '
            . 'period so old files expire on their own.',
            $prefix,
            $size,
            CountFormatter::withNoun($measurement['files'], 'file', 'files'),
            $thresholdGb,
        );
    }
}
