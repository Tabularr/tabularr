<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Names a database SQLite reported as damaged while the app was running, and what repairs it.
 *
 * It reads {@see DatabaseDamageMarker}, one small file, so it is cheap on the request path.
 * The advice follows the file. A backup holds tabularr.db, so a restore repairs it. runtime.db
 * holds only what Tabularr can build again or do without, and no backup holds it, so a start sets
 * a damaged one aside and builds a new one. A report that names both files comes from a failed
 * query on the connection they share, which does not say which file SQLite read, so the row asks
 * for Optimize Databases, which checks each file by itself. The row stays until that check finds
 * the files sound, a restore replaces tabularr.db and the report named no other file, or a start
 * sets runtime.db aside.
 */
final readonly class DatabaseDamageHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'database.damaged';

    /** What repairs runtime.db, for this row and for Optimize Databases' own refusal. */
    public const string RUNTIME_REPAIR = 'runtime.db holds only what Tabularr can build again or do without, such as the ' . NameMark::OPEN . 'Events' . NameMark::CLOSE . ' page, '
        . 'the logs of task runs, and caches, and a backup does not hold it, so restoring a backup does not repair it. '
        . 'Restart Tabularr: the start checks runtime.db again, sets a damaged one aside beside it, and starts a new one, '
        . 'which begins with an empty ' . NameMark::OPEN . 'Events' . NameMark::CLOSE . ' page and no task logs.';

    public function __construct(private DatabaseDamageMarker $marker) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $damage = $this->marker->read();
        if ($damage === null) {
            return [];
        }

        $names = array_values(array_unique(array_map(basename(...), $damage['databases'])));
        $detail = $damage['detail'] !== '' ? ' SQLite said: ' . rtrim($damage['detail'], '.') . '.' : '';
        // The main database may have a name of its own, and runtime.db never does.
        $mainNames = array_values(array_diff($names, [RuntimeDatabase::DB_FILE_NAME]));
        $main = $mainNames !== [];
        $runtime = in_array(RuntimeDatabase::DB_FILE_NAME, $names, true);

        if ($main && $runtime && !$damage['checked']) {
            return [$this->issue(
                implode(' or ', $mainNames) . ' or ' . RuntimeDatabase::DB_FILE_NAME . ' failed a read.' . $detail
                . ' The two files share one connection, so SQLite does not say which of them is damaged.'
                . NameMark::fromStars(' Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page, which checks each file by itself, names the damaged one,'
                . ' and says what repairs it.',
                '/settings/database',
                'Open Database Settings',
            )];
        }
        if ($runtime && !$main) {
            return [$this->issue(
                RuntimeDatabase::DB_FILE_NAME . ' failed ' . ($damage['checked'] ? 'an integrity check' : 'a read or an integrity check') . '.' . $detail
                . ' ' . self::RUNTIME_REPAIR,
                '/settings/database',
                'Open Database Settings',
            )];
        }

        $file = $names === [] ? 'A database' : implode(' and ', $names);

        return [$this->issue(
            $file . ' failed a read or an integrity check.' . $detail
            . NameMark::fromStars(' Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page to check it again.'
            . ' If that check fails, restore a recent backup on the ' . NameMark::of(SettingsPath::Backups->value) . ' page.'
            . ($runtime ? ' ' . self::RUNTIME_REPAIR : ''),
            '/settings/backups',
            'Open Backup Settings',
        )];
    }

    private function issue(string $message, string $actionUrl, string $actionLabel): HealthIssue
    {
        return new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Error,
            title      : 'The database reported damage',
            message    : $message,
            actionUrl  : $actionUrl,
            actionLabel: $actionLabel,
        );
    }
}
