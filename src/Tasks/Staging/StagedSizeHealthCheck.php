<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Config\Config;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;

/**
 * Warns when the files waiting in Staged Files pass `tasks.staged.size_warning_gb`.
 *
 * Staged output has no expiry, so it grows until someone decides. The threshold is a
 * number the user chose, and `0`, the default, turns the warning off. The check sums the
 * sizes recorded at staging and never walks the disk, because it runs on the request path
 * behind the top bar badge.
 */
final class StagedSizeHealthCheck implements HealthCheck
{
    private const string KEY = 'staged.oversized';

    private const int BYTES_PER_GB = 1073741824;

    public function __construct(
        private readonly Config                 $config,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly ByteFormatter          $byteFormatter,
        private readonly ResultHandler          $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $thresholdGb = $this->config->settingInt('tasks.staged.size_warning_gb');
        if ($thresholdGb <= 0) {
            return [];
        }

        $total = $this->stagedOutputs->totalBytes()->log($this->resultHandler, __METHOD__);
        if ($total->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the size of the staged files', 'the size of the staged files', 'they are larger than your warning size')];
        }
        if ($total->getValue() <= $thresholdGb * self::BYTES_PER_GB) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'Staged files are larger than your warning size',
                message: sprintf(
                    NameMark::fromStars('Staged files use %s. Accept or reject some in *Staged Files*.'),
                    $this->byteFormatter->formatRounded($total->getValue()),
                ),
                actionUrl: '/staged',
                actionLabel: 'Open Staged Files',
            ),
        ];
    }
}
