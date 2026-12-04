<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Lifecycle\ContainerData;
use Override;

/**
 * Says that this container keeps its settings and databases nowhere, so they go with it.
 *
 * The row is an error and stays until a start finds a mount, because nothing else says it once
 * the log has scrolled away. It gives the commands that copy the data out first. It reads one
 * environment variable.
 */
final class ContainerDataHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'container.data_not_mounted';

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $data = ContainerData::current();
        if ($data === null || !$data->isLost()) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Error,
                title: match ($data) {
                    ContainerData::Memory => 'Data folder kept in memory',
                    ContainerData::Anonymous => 'Data folder on a volume without a name',
                    default => 'Data folder not mounted',
                },
                message: $data->problem() . ' ' . $data->remedy(),
                commands: $data->moveCommands(),
            ),
        ];
    }
}
