<?php

declare(strict_types=1);

namespace App\Scheduling\Models;

use App\Core\Utils\NameMark;
use App\Scheduling\TitleTagSyncSchedules;

/**
 * How the seeded system schedules are grouped on Settings, System Schedules.
 *
 * Ungrouped, the System list is a flat run of rows: three scans of increasing depth, a tag
 * reconcile, two housekeeping sweeps split by what they can damage, a weekly database
 * vacuum, a backup and an update check. Grouping them is a display concern, and nothing
 * here changes what runs, when, or in what order.
 *
 * The grouping is keyed on `system_key` rather than on the task or the task category.
 * Every system task carries `category: 'system'`, which answers who owns the task rather
 * than what kind of chore it is, and widening it would change the Run Task picker's sidebar
 * for a change that belongs on one settings page. The `system_key` is the one stable
 * identifier {@see \App\Scheduling\ScheduleSeeder} guarantees: it is what the seeder keys
 * inserts on, and `deleteSystemSchedulesNotIn()` retires any row whose key it no longer
 * defines. A key reaching {@see forSystemKey()} is therefore either one of the defined ones
 * or on its way out.
 *
 * {@see Other} is the landing place for a key this enum has not been taught, and for a user
 * schedule, which has no key at all. A seeded schedule showing up under Other means someone
 * added a definition and not a mapping, which is visible rather than filed under whichever
 * group happened to be the fallback.
 */
enum SystemScheduleGroup: string
{
    case Scans = 'scans';
    case Maintenance = 'maintenance';
    case Backups = 'backups';
    case Other = 'other';

    /**
     * Maps a `system_key` onto its group. It is the one place the mapping lives. The seeder
     * declares the keys and this decides where each one is shown.
     */
    private const array KEY_GROUPS = [
        'library-scan'         => self::Scans,
        'scan-and-update'      => self::Scans,
        'deep-scan-and-update' => self::Scans,
        'title-tag-reconcile'  => self::Scans,
        'metadata-provider-refresh' => self::Scans,
        'recent-changes'       => self::Scans,
        'read-detailed-mediainfo' => self::Scans,
        'maintenance'          => self::Maintenance,
        'file-cleanup'         => self::Maintenance,
        'database-optimize'    => self::Maintenance,
        'database-backup'      => self::Backups,
        'update-check'         => self::Backups,
    ];

    public static function forSystemKey(?string $systemKey): self
    {
        if ($systemKey === null) {
            return self::Other;
        }
        // A connection's own tag sync schedule sits beside Sync Title Tags.
        if (TitleTagSyncSchedules::owns($systemKey)) {
            return self::Scans;
        }

        return self::KEY_GROUPS[$systemKey] ?? self::Other;
    }

    /**
     * The order the groups are rendered in, cheapest and most often asked about first.
     * {@see Other} is last because it appears only when something is unmapped.
     *
     * @return list<self>
     */
    public static function displayOrder(): array
    {
        return [self::Scans, self::Maintenance, self::Backups, self::Other];
    }

    public function label(): string
    {
        return match ($this) {
            self::Scans       => 'Scans & Syncs',
            self::Maintenance => 'Maintenance',
            self::Backups     => 'Backups & Updates',
            self::Other       => 'Other',
        };
    }

    /** Font Awesome classes for the group heading. */
    public function icon(): string
    {
        return match ($this) {
            self::Scans       => 'fa-solid fa-binoculars',
            self::Maintenance => 'fa-solid fa-broom',
            self::Backups     => 'fa-solid fa-box-archive',
            self::Other       => 'fa-solid fa-circle-question',
        };
    }

    /** One line under the heading saying what the group is for. */
    public function hint(): string
    {
        return match ($this) {
            self::Scans       => 'Reconcile the filesystem against the library and refresh metadata. Get Recent Changes from Managers and Servers reads what each connection changed between scans. Sync Title Tags brings tag mappings and Auto Tagging rules back in line with what those scans and syncs wrote, and a row of its own for a connection runs that connection\'s tag sync on its own schedule.',
            self::Maintenance => NameMark::fromStars('Routine housekeeping. Maintenance prunes database rows and log archives; *Clean Up Tabularr Data* deletes files; *Optimize Databases* vacuums every SQLite file once a week.'),
            self::Backups     => 'Recurring database backups, and the daily check for a newer version of Tabularr.',
            self::Other       => 'Seeded schedules this page has no group for.',
        };
    }
}
