<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\TitleCase;

/**
 * Settings destinations own page identity, navigation metadata and sidebar order.
 */
enum SettingsDestination: string
{
    case Index = '';
    case MediaTable = 'media-table';
    case Libraries = 'libraries';
    case Scanning = 'scanning';
    case Connections = 'connections';
    case Metadata = 'metadata';
    case Tags = 'tags';
    case FileNaming = 'file-naming';
    case Trash = 'trash';
    case Tasks = 'tasks';
    case Subtitles = 'subtitles';
    case TaskPresets = 'task-presets';
    case ScriptTasks = 'script-tasks';
    case Schedules = 'schedules';
    case Triggers = 'triggers';
    case General = 'general';
    case Keyboard = 'keyboard';
    case Desktop = 'desktop';
    case Security = 'security';
    case Notifications = 'notifications';
    case Tools = 'tools';
    case Database = 'database';
    case Backups = 'backups';
    case SystemSchedules = 'system-schedules';
    case Status = 'status';
    case Events = 'events';
    case Logs = 'logs';
    case Developer = 'developer';
    case About = 'about';

    /** The controller's activeNav value, written as body data-page. Index has no page. */
    public function pageId(): string
    {
        return match ($this) {
            self::Index => '',
            self::MediaTable => 'media-table-settings',
            self::Tags => 'title-tags',
            self::Tasks => 'task-config',
            default => $this->value,
        };
    }

    /** The page icon shared by the sidebar and settings search. */
    public function icon(): Icon
    {
        return match ($this) {
            self::Index, self::General => Icon::SettingsGeneral,
            self::MediaTable => Icon::MediaTablePage,
            self::Libraries => Icon::LibrariesPage,
            self::Scanning => Icon::ScanningPage,
            self::Connections => Icon::ConnectionsPage,
            self::Metadata => Icon::MetadataPage,
            self::Tags => Icon::TitleTags,
            self::Tasks => Icon::Tasks,
            self::Subtitles => Icon::TaskCategorySubtitles,
            self::TaskPresets => Icon::TaskPresetsPage,
            self::ScriptTasks => Icon::ScriptTasksPage,
            self::FileNaming => Icon::FileNamingPage,
            self::Schedules => Icon::SchedulesPage,
            self::SystemSchedules => Icon::SystemSchedulesPage,
            self::Triggers => Icon::TriggersPage,
            self::Notifications => Icon::NotificationsPage,
            self::Tools => Icon::MediaToolsPage,
            self::Database => Icon::DatabasePage,
            self::Backups => Icon::BackupsPage,
            self::Security => Icon::SecurityPage,
            self::Desktop => Icon::DesktopPage,
            self::About => Icon::AboutPage,
            self::Keyboard => Icon::KeyboardPage,
            self::Status => Icon::StatusPage,
            self::Events => Icon::EventsPage,
            self::Logs => Icon::LogsPage,
            self::Trash => Icon::DeleteItem,
            self::Developer => Icon::DeveloperSettings,
        };
    }

    /** The sidebar group containing this page. Index has no link, and About stands alone after the groups. */
    public function sidebarGroup(): ?SettingsSidebarGroup
    {
        return match ($this) {
            self::Index, self::About => null,
            self::MediaTable, self::Libraries, self::Scanning, self::Connections, self::Metadata, self::Tags, self::FileNaming, self::Trash => SettingsSidebarGroup::MediaAndLibrary,
            self::Tasks, self::Subtitles, self::TaskPresets, self::ScriptTasks, self::Schedules, self::Triggers => SettingsSidebarGroup::Tasks,
            self::General, self::Keyboard, self::Desktop, self::Security, self::Notifications, self::Tools, self::Database, self::Backups, self::SystemSchedules => SettingsSidebarGroup::System,
            self::Status, self::Events, self::Logs, self::Developer => SettingsSidebarGroup::Status,
        };
    }

    /** Sidebar visibility reads development mode from the current view. Desktop remains rendered for CSS. */
    public function showsInSidebar(bool $developmentMode): bool
    {
        return match ($this) {
            self::Index => false,
            self::Developer => $developmentMode,
            default => true,
        };
    }

    /** @return list<self> Settings pages in sidebar order, independent of request visibility. */
    public static function pages(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $page): bool => $page !== self::Index));
    }

    /** @return list<self> Pages the sidebar lists on their own, after the groups. */
    public static function pagesOutsideGroups(): array
    {
        return array_values(array_filter(self::pages(), static fn(self $page): bool => $page->sidebarGroup() === null));
    }

    /** @return list<string> Page ids registered by the browser's settings initializers. */
    public static function pageIds(): array
    {
        return array_map(static fn(self $page): string => $page->pageId(), self::pages());
    }

    /** The page name used in navigation and inline references. */
    public function label(): string
    {
        return match ($this) {
            self::Index => 'Settings',
            self::Tags => 'Title Tags',
            self::Tools => 'Media Tools',
            default => TitleCase::apply(str_replace('-', ' ', $this->value)),
        };
    }
}
