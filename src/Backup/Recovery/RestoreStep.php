<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/**
 * The steps of a restore that runs in the background, in their order, which the progress page
 * lists. The last one runs after the restore, when the next start brings the restored backup up
 * to this version's schema behind the Updating the Database page.
 */
enum RestoreStep: string
{
    case Copy = 'copy';

    case Check = 'check';

    case SetAside = 'set-aside';

    case Update = 'update';

    /** The step's line on the progress page, which names the database it sets aside for each kind of restore. */
    public function label(BackgroundRestoreKind $kind): string
    {
        return match ($this) {
            self::Copy     => 'Copying the backup',
            self::Check    => 'Checking the copy',
            self::SetAside => $kind === BackgroundRestoreKind::Offer
                ? 'Setting the newer database aside'
                : 'Setting the database that does not open aside',
            self::Update   => 'Bringing the backup up to date',
        };
    }

    /** Whether this step comes before `$other`. */
    public function before(self $other): bool
    {
        $order = array_flip(array_map(static fn(self $step): string => $step->value, self::cases()));

        return $order[$this->value] < $order[$other->value];
    }
}
