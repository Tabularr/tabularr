<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * The scheduled whole-library refresh passes in one Sonarr or Radarr command list, and the
 * newest command id in that list.
 *
 * A scheduled RefreshSeries or RefreshMovie loads every title when it starts and rescans a
 * title that is not due for an info refresh from that copy. A title moved after the pass
 * started is therefore rescanned at its old path, and every file record is dropped as missing.
 */
final readonly class ServarrScheduledRefreshes
{
    /** @param list<ServarrCommand> $passes */
    public function __construct(
        public int   $newestCommandId,
        public array $passes,
    ) {}

    /** @return list<ServarrCommand> */
    public function unfinished(): array
    {
        return array_values(array_filter($this->passes, static fn(ServarrCommand $pass): bool => !$pass->status->isFinished()));
    }

    /**
     * The passes Sonarr or Radarr queued after the command with id `$commandId`. Command ids
     * only grow, so these are the passes that began after that command was listed.
     *
     * @return list<ServarrCommand>
     */
    public function after(int $commandId): array
    {
        return array_values(array_filter($this->passes, static fn(ServarrCommand $pass): bool => $pass->id > $commandId));
    }
}
