<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\OwedRefreshes\OwedRefreshReader;
use Override;

/**
 * Reports that an upgrade of the app or of a connected service left refreshes owed that the
 * user has neither run nor dismissed.
 *
 * It is one sticky row for every owed refresh. Settings → Libraries holds the Run and Dismiss
 * buttons, so the user dismisses each refresh there once and never this row. When nothing is
 * owed it costs one read of the small `notices` table.
 */
final class OwedRefreshHealthCheck implements HealthCheck
{
    public const string KEY = 'library.refreshes_owed';

    public function __construct(
        private readonly OwedRefreshReader $reader,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $openResult = $this->reader->open()->log($this->resultHandler, __METHOD__);
        if ($openResult->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check for refreshes after an upgrade', 'the list of refreshes an upgrade suggests', 'an upgrade left data for a scan to fill in')];
        }
        if ($openResult->getValue()->isEmpty()) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Refreshes are suggested after an upgrade',
                message    : 'An upgrade of Tabularr or of a connected service left data that a scan fills in.'
                    . ' The ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page says what each refresh is for, with a *Run* button that starts it')
                    . NameMark::fromStars(' and a *Dismiss* button for a refresh whose data you do not need.'),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Open Libraries Settings',
            ),
        ];
    }
}
