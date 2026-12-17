<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Platform\HostPlatform;

/**
 * Names each tool this app installed whose version is older than the one this build pins.
 *
 * The pins move when a tool's own project fixes a fault, and a newer build of the app brings the
 * new pin, but the copy it installed earlier stays until Update is pressed. On Windows that is every
 * package, and elsewhere dovi_tool alone, because the other tools of every other system come from
 * its package manager, which updates them. A package whose own copy no task runs is left out.
 */
final class OutdatedToolHealthCheck implements HealthCheck
{
    private readonly HostPlatform $platform;

    public function __construct(private readonly ToolInventory $inventory, ?HostPlatform $platform = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $issues = [];
        foreach ($this->inventory->statuses() as $status) {
            if (!$this->platform->isWindows() && $status->package->isMediaTool()) {
                continue;
            }
            if (!$status->usesManagedCopy || !$status->isOlderThanThePin()) {
                continue;
            }
            $label = $status->package->label();
            $issues[] = new HealthIssue(
                key: 'tools.' . $status->package->value . '.outdated',
                severity: HealthSeverity::Warning,
                title: $label . ' is out of date',
                message: sprintf(
                    'Tabularr installed %1$s %2$s, and this version of Tabularr installs %1$s %3$s. A newer version can fix security '
                    . 'problems in how it reads media files. Nothing is downloaded until you update it.',
                    $label,
                    (string) $status->installedVersion,
                    $status->availableVersion,
                ),
                actionUrl: ExternalToolHealthCheck::TOOLS_PAGE,
                actionLabel: 'Update ' . $label,
            );
        }

        return $issues;
    }
}
