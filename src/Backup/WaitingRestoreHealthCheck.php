<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Health\HealthAction;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Names a restore that waits for the next start, with the button that cancels it.
 *
 * It lands whenever the app next starts, which can be days later, so the row says what is
 * replaced and offers the way back.
 */
final readonly class WaitingRestoreHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'backup.restore_waiting';

    /** Where the Cancel button posts. */
    public const string CANCEL_URL = '/settings/status/cancel-restore';

    public function __construct(private WaitingRestore $restore) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $parkedId = $this->restore->id();
        if ($parkedId === '') {
            return [];
        }
        $name = $this->restore->backupName();

        return [
            new HealthIssue(
                key     : self::KEY,
                severity: HealthSeverity::Warning,
                title   : 'A restore waits for the next start',
                message : ($name !== '' ? $name : 'A backup') . ' replaces the database the next time Tabularr starts. '
                    . ($this->restore->backsUpFirst()
                        ? 'Tabularr backs up the current database first, with everything done until then.'
                        : NameMark::fromStars('Everything done until then is lost, because *Backup Before Restore* is off.')),
                button  : new HealthAction(
                    self::CANCEL_URL,
                    'Cancel Restore',
                    ['restore' => $parkedId],
                    'Cancel the waiting restore?',
                    'The current database stays, and the backup stays in ' . NameMark::of(SettingsPath::Backups->value) . '.',
                    'Keep Waiting',
                ),
            ),
        ];
    }
}
