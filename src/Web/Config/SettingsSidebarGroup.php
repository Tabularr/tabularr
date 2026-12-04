<?php

declare(strict_types=1);

namespace App\Web\Config;

/** The settings sidebar groups in display order. */
enum SettingsSidebarGroup: string
{
    case MediaAndLibrary = 'media-and-library';
    case Tasks = 'tasks';
    case System = 'system';
    case Status = 'status';

    /** The group heading shown above its links. */
    public function label(): string
    {
        return match ($this) {
            self::MediaAndLibrary => 'Media & Library',
            self::Tasks => 'Tasks & Automation',
            self::System => 'System',
            self::Status => 'Status & Logs',
        };
    }

    /** Whether a browser that has stored no choice shows the group open. */
    public function opensByDefault(): bool
    {
        return $this === self::Status;
    }

    /** The disclosure icon beside the group heading. */
    public function icon(): Icon
    {
        return Icon::SubmenuArrow;
    }

    /** @return list<SettingsDestination> Pages in catalog order, including conditional links. */
    public function pages(): array
    {
        return array_values(array_filter(
            SettingsDestination::cases(),
            fn(SettingsDestination $page): bool => $page->sidebarGroup() === $this,
        ));
    }
}
