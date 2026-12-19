<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Utils\NameMark;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;

/**
 * Reports that something died during boot, before the app could reach its own logger.
 *
 * A line in `runtime/boot-error.log` means {@see BootError} acted as the floor of the
 * logging stack, because config.json or the log directory could not be resolved and the
 * normal targets were unavailable. It is written outside the configured log directory, which
 * is the one place Settings, Logs cannot enumerate.
 *
 * It is an error where a tool check is a warning. A missing binary is a feature that will
 * not run, and a boot error is the app reporting that it could not assemble itself, with the
 * reason in a file the operator would have to know about to find.
 *
 * It is clearable because the file is append-only and nothing rotates it, so a fault fixed
 * months ago would keep the badge red and teach an operator to ignore it. Settings, Status
 * shows the tail and offers to clear it, so acknowledging follows reading.
 */
final class BootErrorHealthCheck implements HealthCheck
{
    public function __construct(private readonly BootErrorLog $bootErrorLog) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if (!$this->bootErrorLog->hasEntries()) {
            return [];
        }

        return [
            new HealthIssue(
                key: 'boot.errors',
                severity: HealthSeverity::Error,
                title: 'Tabularr recorded an error while starting up',
                message: 'Something failed early enough in startup that it could not be written to the '
                    . 'normal logs. The details were saved to ' . $this->bootErrorLog->path()
                    . NameMark::fromStars('. Read them on the *Status* page, then clear the record.'),
                actionUrl: '/settings/status#health',
                actionLabel: 'Read the Details',
            ),
        ];
    }
}
