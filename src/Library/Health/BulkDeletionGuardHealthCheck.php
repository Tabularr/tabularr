<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldConfigRemoval;
use Override;

/**
 * Reports a config sync that stopped rather than soft-delete most of the library.
 *
 * The refusal is the safety, and this is what makes it visible. A boot-time reconciliation
 * runs with nobody watching, so without this the install keeps refusing to apply its own
 * config.json and looks from the outside like an install where editing config.json does
 * nothing.
 *
 * The message names both ways out and the case each is for, because the app cannot tell which
 * config.json is right. One
 * that does not know this database is what a restore from another installation leaves, and one
 * that really did drop that many libraries is an edit the user is entitled to make. Settings,
 * Status shows the two answers on this row.
 *
 * It reads rather than re-assesses. A check runs on the request path behind the topbar badge,
 * and re-deriving the assessment would mean two `COUNT(*)`s over `media_files` on every page
 * render, which on a large library is the topbar paying for an answered question. The
 * sync wrote down what it refused and this reads two settings rows.
 *
 * A record a start left without its live total, because it stopped between the two writes, still
 * holds the libraries, so it is shown as a hold with the same two answers, and its message says
 * that the share of the library cannot be given.
 *
 * It is sticky rather than dismissable. {@see \App\Library\Services\LibraryConfigSyncService}
 * retires the rows when a person answers it, and when a sync completes, so correcting config.json
 * and restarting ends it too.
 */
final class BulkDeletionGuardHealthCheck implements HealthCheck
{
    public const string KEY = 'library.bulk_delete_blocked';

    public function __construct(private readonly HeldConfigRemoval $held) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $read = $this->held->record();
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check whether libraries are on hold', 'its record of a removal the Bulk Delete Guard holds', 'libraries are on hold')];
        }
        $record = $read->getValue();
        if ($record === null) {
            return [];
        }
        $assessment = $record->assessment();
        $answers = 'In the Health section of the ' . SettingsPath::Status->value . ' page, ' . lcfirst(HeldAnswer::choice());

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : $assessment === null
                    ? 'Libraries are on hold, because config.json would remove libraries'
                    : 'Libraries are on hold, because config.json would remove most of the library',
                message    : $assessment === null
                    ? sprintf(
                        'The libraries in config.json would take %s indexed files out of the Media Table, so nothing'
                        . ' was changed. Tabularr stopped while it wrote down this hold, so it does not know how many'
                        . ' files your libraries hold. %s Either answer ends the hold. Or correct the libraries in'
                        . ' config.json and restart Tabularr.',
                        CountFormatter::format($record->affected),
                        $answers,
                    )
                    : sprintf(
                        'The libraries in config.json would take %s of %s indexed files (%.1f%%) out of the'
                        . ' Media Table, so nothing was changed. This happens when config.json does not match'
                        . ' the database, as it can after a restore. %s Or correct the libraries in config.json'
                        . ' and restart Tabularr.',
                        CountFormatter::format($assessment->affected),
                        CountFormatter::format($assessment->liveTotal),
                        $assessment->percent(),
                        $answers,
                    ),
                actionUrl  : '/settings/status#health',
                actionLabel: 'Settle the Hold',
            ),
        ];
    }
}
