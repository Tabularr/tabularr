<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Web\Presenters\AppLink;

/**
 * The sections and settings that moved to another settings page, so an address that names the
 * old page still arrives. A bookmark, a search engine, or an older message holds such an address.
 *
 * The browser holds the part after `#` and never sends it, so the map goes to the page and
 * `app/settings-moves` follows it.
 */
final class SettingsMoves
{
    /** @var list<array{SettingsDestination, string, SettingsDestination, string}> the old page and section, and the new ones */
    private const array SECTIONS = [
        [SettingsDestination::Schedules, 'system-schedules', SettingsDestination::SystemSchedules, 'system-schedules'],
        [SettingsDestination::Schedules, 'system-backup', SettingsDestination::SystemSchedules, 'system-backup'],
        [SettingsDestination::Schedules, 'scheduler', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::SystemSchedules, 'scheduler', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::Tools, 'working-directory', SettingsDestination::Tasks, 'working-directory'],
        [SettingsDestination::Tasks, 'staged-files', SettingsDestination::Tasks, 'health-alerts'],
        [SettingsDestination::Notifications, 'wrong-episodes', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Connections, 'wrong-episodes', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Metadata, 'wrong-episodes', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Libraries, 'new-paths', SettingsDestination::Scanning, 'new-paths'],
        [SettingsDestination::Connections, 'metadata-priority', SettingsDestination::Metadata, 'metadata-priority'],
        [SettingsDestination::Connections, 'field-order', SettingsDestination::Metadata, 'field-order'],
        [SettingsDestination::Connections, 'metadata-providers', SettingsDestination::Metadata, 'metadata-providers'],
        [SettingsDestination::Connections, 'plex-provider', SettingsDestination::Metadata, 'plex-provider'],
    ];

    /** @var list<array{SettingsDestination, string, SettingsDestination, string}> the old page and setting, and the new page and section */
    private const array SETTINGS = [
        [SettingsDestination::Schedules, 'schedules.database_backup', SettingsDestination::SystemSchedules, 'system-schedules'],
        [SettingsDestination::Schedules, 'schedules.database_optimize', SettingsDestination::SystemSchedules, 'system-schedules'],
        [SettingsDestination::Schedules, 'schedules.minimum_interval_minutes', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::Schedules, 'schedules.run_missed_on_startup', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::SystemSchedules, 'schedules.minimum_interval_minutes', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::SystemSchedules, 'schedules.run_missed_on_startup', SettingsDestination::Tasks, 'scheduler'],
        [SettingsDestination::Tools, 'temp_placement', SettingsDestination::Tasks, 'working-directory'],
        [SettingsDestination::Tools, 'temp_dir', SettingsDestination::Tasks, 'working-directory'],
        [SettingsDestination::Tools, 'transfer.verify_full_hash', SettingsDestination::Tasks, 'working-directory'],
        [SettingsDestination::Trash, 'history.mediainfo_retention_days', SettingsDestination::Tasks, 'history'],
        [SettingsDestination::Tasks, 'mediainfo_workers', SettingsDestination::Scanning, 'performance'],
        [SettingsDestination::Notifications, 'episode_guard.another_episode', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Notifications, 'episode_guard.not_matched', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Connections, 'episode_guard.another_episode', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Connections, 'episode_guard.not_matched', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Libraries, 'library.new_paths_read_nfo', SettingsDestination::Scanning, 'new-paths'],
        [SettingsDestination::Status, 'updates.channel', SettingsDestination::General, 'install'],
        [SettingsDestination::Connections, 'metadata.source_precedence', SettingsDestination::Metadata, 'metadata-priority'],
        [SettingsDestination::Connections, 'metadata.field_precedence', SettingsDestination::Metadata, 'field-order'],
        [SettingsDestination::Connections, 'metadata.provider_language', SettingsDestination::Metadata, 'metadata-providers'],
        [SettingsDestination::Connections, 'metadata.certification_country', SettingsDestination::Metadata, 'metadata-providers'],
        [SettingsDestination::Connections, 'metadata.use_original_title', SettingsDestination::Metadata, 'metadata-providers'],
        [SettingsDestination::Connections, 'metadata.required_movie_providers', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Connections, 'metadata.required_series_providers', SettingsDestination::Metadata, 'title-matching'],
        [SettingsDestination::Connections, 'plex_provider.enabled', SettingsDestination::Metadata, 'plex-provider'],
    ];

    /** @return array<string, string> the old address as `/settings/page#section` or `/settings/page?setting=key`, to the new one */
    public static function map(): array
    {
        $map = [];
        foreach (self::SECTIONS as [$page, $section, $toPage, $toSection]) {
            $map[AppLink::url($page, section: $section)] = AppLink::url($toPage, section: $toSection);
        }
        foreach (self::SETTINGS as [$page, $setting, $toPage, $toSection]) {
            $map[AppLink::url($page, setting: $setting)] = AppLink::url($toPage, setting: $setting, section: $toSection);
        }

        return $map;
    }
}
