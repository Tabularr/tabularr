<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Utils\RowCast;

/** One connection's tag sync settings, read from `tag_sync_connections` or the defaults. */
final readonly class TagSyncSettings
{
    public function __construct(
        public int $connectionId,
        public TagSyncMode $mode,
        public TagSyncDirection $direction,
        public TagSyncSchedule $schedule,
        public int $intervalMinutes,
        public TagSyncScope $scope,
        public TagFilterSet $filters,
        public bool $cleanSeparators,
        public bool $smartCase,
        public bool $keepShortUpper,
        public bool $randomColors,
        public bool $randomIcons,
        public bool $linkSameNames,
        public TagRemoteDeleteAction $remoteDelete,
        public ?string $lastRunAt,
        public ?string $lastError,
        public bool $saved,
        public bool $groupColors = false,
        public bool $groupIcons = false,
        public bool $showInMediaPanel = SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SHOW_IN_MEDIA_PANEL,
        public ?string $color = null,
        public ?string $icon = null,
    ) {}

    /**
     * Decodes one `tag_sync_connections` row. The caller parses `filters_json`, because a
     * stored filter can fail validation and that failure is a `Result`.
     *
     * The interval is the default here. An own schedule's interval lives on its schedule row,
     * and {@see TagSyncSettingsService} sets it through {@see withIntervalMinutes()}.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, TagFilterSet $filters): self
    {
        return new self(
            connectionId: RowCast::int($row['connection_id'] ?? null),
            mode: TagSyncMode::from(RowCast::string($row['sync_kind'] ?? null)),
            direction: TagSyncDirection::from(RowCast::string($row['direction_kind'] ?? null)),
            schedule: TagSyncSchedule::from(RowCast::string($row['schedule_kind'] ?? null)),
            intervalMinutes: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES,
            scope: TagSyncScope::from(RowCast::string($row['scope_kind'] ?? null)),
            filters: $filters,
            cleanSeparators: RowCast::bool($row['clean_separators'] ?? null),
            smartCase: RowCast::bool($row['smart_case'] ?? null),
            keepShortUpper: RowCast::bool($row['keep_short_upper'] ?? null),
            randomColors: RowCast::bool($row['random_colors'] ?? null),
            randomIcons: RowCast::bool($row['random_icons'] ?? null),
            linkSameNames: RowCast::bool($row['link_same_names'] ?? null),
            remoteDelete: TagRemoteDeleteAction::from(RowCast::string($row['remote_delete_kind'] ?? null)),
            lastRunAt: RowCast::nullableString($row['last_run_at'] ?? null),
            lastError: RowCast::nullableString($row['last_error'] ?? null),
            saved: true,
            groupColors: RowCast::bool($row['group_colors'] ?? null),
            groupIcons: RowCast::bool($row['group_icons'] ?? null),
            showInMediaPanel: RowCast::bool($row['show_in_media_panel'] ?? (int) SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SHOW_IN_MEDIA_PANEL),
            color: RowCast::nullableString($row['color'] ?? null),
            icon: RowCast::nullableString($row['icon'] ?? null),
        );
    }

    /** A copy carrying new settings, which keeps the connection and its last run. */
    public function withSettings(
        TagSyncMode $mode,
        TagSyncDirection $direction,
        TagSyncSchedule $schedule,
        int $intervalMinutes,
        TagSyncScope $scope,
        TagFilterSet $filters,
        bool $cleanSeparators,
        bool $smartCase,
        bool $keepShortUpper,
        bool $randomColors,
        bool $randomIcons,
        bool $linkSameNames,
        TagRemoteDeleteAction $remoteDelete,
        bool $groupColors = false,
        bool $groupIcons = false,
        ?bool $showInMediaPanel = null,
        ?string $color = null,
        ?string $icon = null,
    ): self {
        return new self(
            connectionId: $this->connectionId,
            mode: $mode,
            direction: $direction,
            schedule: $schedule,
            intervalMinutes: $intervalMinutes,
            scope: $scope,
            filters: $filters,
            cleanSeparators: $cleanSeparators,
            smartCase: $smartCase,
            keepShortUpper: $keepShortUpper,
            randomColors: $randomColors,
            randomIcons: $randomIcons,
            linkSameNames: $linkSameNames,
            remoteDelete: $remoteDelete,
            lastRunAt: $this->lastRunAt,
            lastError: $this->lastError,
            saved: $this->saved,
            groupColors: $groupColors,
            groupIcons: $groupIcons,
            showInMediaPanel: $showInMediaPanel ?? $this->showInMediaPanel,
            color: $color,
            icon: $icon,
        );
    }

    /** A copy whose own schedule runs every `$intervalMinutes`, as its schedule row says. */
    public function withIntervalMinutes(int $intervalMinutes): self
    {
        return new self(
            connectionId: $this->connectionId,
            mode: $this->mode,
            direction: $this->direction,
            schedule: $this->schedule,
            intervalMinutes: $intervalMinutes,
            scope: $this->scope,
            filters: $this->filters,
            cleanSeparators: $this->cleanSeparators,
            smartCase: $this->smartCase,
            keepShortUpper: $this->keepShortUpper,
            randomColors: $this->randomColors,
            randomIcons: $this->randomIcons,
            linkSameNames: $this->linkSameNames,
            remoteDelete: $this->remoteDelete,
            lastRunAt: $this->lastRunAt,
            lastError: $this->lastError,
            saved: $this->saved,
            groupColors: $this->groupColors,
            groupIcons: $this->groupIcons,
            showInMediaPanel: $this->showInMediaPanel,
            color: $this->color,
            icon: $this->icon,
        );
    }

    /**
     * Whether every setting equals `$other`'s. The connection, the last run and whether the
     * settings were saved are not settings.
     */
    public function sameSettingsAs(self $other): bool
    {
        return $this->mode === $other->mode
            && $this->direction === $other->direction
            && $this->schedule === $other->schedule
            && $this->intervalMinutes === $other->intervalMinutes
            && $this->scope === $other->scope
            && $this->filters->toArray() === $other->filters->toArray()
            && $this->cleanSeparators === $other->cleanSeparators
            && $this->smartCase === $other->smartCase
            && $this->keepShortUpper === $other->keepShortUpper
            && $this->randomColors === $other->randomColors
            && $this->randomIcons === $other->randomIcons
            && $this->groupColors === $other->groupColors
            && $this->groupIcons === $other->groupIcons
            && $this->color === $other->color
            && $this->icon === $other->icon
            && $this->showInMediaPanel === $other->showInMediaPanel
            && $this->linkSameNames === $other->linkSameNames
            && $this->remoteDelete === $other->remoteDelete;
    }

    /** The settings of a connection with no saved row, from the registry defaults. */
    public static function defaults(int $connectionId): self
    {
        return new self(
            connectionId: $connectionId,
            mode: TagSyncMode::from(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_MODE),
            direction: TagSyncDirection::from(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_DIRECTION),
            schedule: TagSyncSchedule::from(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SCHEDULE),
            intervalMinutes: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES,
            scope: TagSyncScope::from(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SCOPE),
            filters: TagFilterSet::empty(),
            cleanSeparators: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_CLEAN_SEPARATORS,
            smartCase: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SMART_CASE,
            keepShortUpper: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_KEEP_SHORT_UPPER,
            randomColors: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_RANDOM_COLORS,
            randomIcons: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_RANDOM_ICONS,
            linkSameNames: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_LINK_SAME_NAMES,
            remoteDelete: TagRemoteDeleteAction::from(SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_REMOTE_DELETE),
            lastRunAt: null,
            lastError: null,
            saved: false,
            groupColors: false,
            groupIcons: false,
            showInMediaPanel: SettingsRegistry::TITLE_TAG_SYNC_DEFAULT_SHOW_IN_MEDIA_PANEL,
        );
    }
}
