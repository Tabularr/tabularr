<?php

declare(strict_types=1);

namespace App\Library\Health;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Services\LibrariesKeptAside;
use Override;

/**
 * Names the update that kept the libraries the database held, because importing the libraries of
 * config.json would have taken more files out of the Media Table than the bulk deletion guard
 * allows. The update cannot wait for a person, so this row is how the person learns of it, and it
 * says where config.json as it was is kept.
 *
 * It reads the record {@see LibrariesKeptAside} wrote and measures nothing, so the topbar pays one
 * settings read for it. A person dismisses it, because nothing about the libraries is wrong once
 * they have read it.
 */
final class LibrariesKeptAsideHealthCheck implements HealthCheck
{
    public const string KEY = 'library.kept_aside_at_update';

    public function __construct(private readonly LibrariesKeptAside $keptAside) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $read = $this->keptAside->read();
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check how the update moved the libraries', 'its record of the libraries the update kept', 'the update kept the libraries')];
        }
        $record = $read->getValue();
        if ($record === []) {
            return [];
        }
        $share = $record['live_total'] > 0
            ? sprintf(' of %s (%.1f%%)', CountFormatter::format($record['live_total']), $record['affected'] * 100 / $record['live_total'])
            : '';

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'The update kept the libraries the database held',
                message    : sprintf(
                    NameMark::fromStars('The libraries in config.json would have taken %s indexed files%s out of the *Media Table*, so Tabularr kept the libraries its database held. ')
                    . 'Check them on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page. config.json as it was before the update is kept in %s.',
                    CountFormatter::format($record['affected']),
                    $share,
                    $record['file'],
                ),
                actionUrl  : '/settings/libraries',
                actionLabel: 'Open Libraries',
                dismissable: true,
                fingerprint: $record['at'],
            ),
        ];
    }
}
