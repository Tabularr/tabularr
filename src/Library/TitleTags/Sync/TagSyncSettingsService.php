<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagService;

/**
 * Reads and saves the tag sync settings of each Sonarr, Radarr, Lidarr and Plex connection.
 *
 * Every instance is its own connection with its own settings. A save validates each value
 * before anything is written, and a refusal names the field or filter at fault.
 */
final class TagSyncSettingsService
{
    private const string CATEGORY = self::class;

    /** The keys {@see save()} accepts, each naming one column of `tag_sync_connections`. */
    private const array INPUT_KEYS = [
        'mode', 'direction', 'schedule', 'interval_minutes', 'scope', 'filters',
        'clean_separators', 'smart_case', 'keep_short_upper', 'random_colors',
        'random_icons', 'link_same_names', 'remote_delete',
        'group_colors', 'group_icons', 'color_source', 'icon_source', 'color', 'icon', 'show_in_media_panel',
    ];

    /** The switch each boolean key sets, named as the sync settings dialog names it. */
    private const array SWITCH_NAMES = [
        'clean_separators' => 'Separators',
        'smart_case' => 'Smart Case',
        'keep_short_upper' => 'Uppercase abbreviations',
        'random_colors' => 'Random colors',
        'random_icons' => 'Random icons',
        'group_colors' => 'Follow group color',
        'group_icons' => 'Follow group icon',
        'show_in_media_panel' => 'Media Panel',
        'link_same_names' => 'Link same-named tags',
    ];

    public function __construct(
        private readonly TagSyncSettingsRepository $repository,
        private readonly Config $config,
        private readonly TagSyncScheduleStore $schedules,
        private readonly TitleTagIntegrationService $integrations,
    ) {}

    /**
     * Every enabled connection whose type syncs tags, in provider order, with its settings.
     *
     * @return Result<list<TagSyncConnection>>
     */
    public function connections(): Result
    {
        $listed = $this->repository->listConnections($this->connectionTypes());
        if ($listed->isFailure()) {
            return $listed;
        }
        $intervals = $this->schedules->intervals();
        if ($intervals->isFailure()) {
            return $intervals;
        }

        return Result::successWithArray(
            array_map(
                static fn(TagSyncConnection $connection): TagSyncConnection => self::withInterval($connection, $intervals->getValue()),
                $listed->getValue(),
            ),
            'Tag sync connections loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * One connection's settings, or the defaults when it has never been saved.
     *
     * @return Result<TagSyncSettings>
     */
    public function settingsFor(int $connectionId): Result
    {
        $connection = $this->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }

        return Result::successWithObject($connection->getValue()->settings, 'Tag sync settings loaded.', LogLevel::Debug);
    }

    /**
     * Applies `$input` over the connection's current settings and saves the result.
     *
     * A key left out keeps its current value, so a mode switch posts `mode` alone. A key
     * outside {@see INPUT_KEYS} is refused rather than ignored.
     *
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    public function save(int $connectionId, array $input): Result
    {
        $connection = $this->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }

        return $this->apply($connection->getValue(), $input);
    }

    /**
     * Saves settings a configuration import carries, validated as {@see save()} validates.
     *
     * The connection may be disabled, because a settings bundle brings its connections in
     * disabled until their API key is entered. A schedule of its own that the save adds starts
     * off when `$ownScheduleOff` is true.
     *
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    public function saveImported(int $connectionId, array $input, bool $ownScheduleOff = false): Result
    {
        $connection = $this->connection($connectionId, includeDisabled: true);
        if ($connection->isFailure()) {
            return $connection;
        }

        return $this->apply($connection->getValue(), $input, $ownScheduleOff);
    }

    /**
     * The settings a save of `$input` would store, validated the same way and written nowhere,
     * which a preview of unsaved settings plans with.
     *
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    public function candidate(int $connectionId, array $input): Result
    {
        $connection = $this->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }

        return $this->validated($connection->getValue(), $input);
    }

    /**
     * One connection a tag sync serves, with its settings, or a refusal naming the id. A
     * disabled connection is refused unless `$includeDisabled` asks for it.
     *
     * @return Result<TagSyncConnection>
     */
    public function connection(int $connectionId, bool $includeDisabled = false): Result
    {
        $found = $this->repository->findConnection($connectionId, $this->connectionTypes(), $includeDisabled);
        if ($found->isFailure()) {
            return $found;
        }
        $connection = $found->getValue();
        if ($connection === null) {
            return Result::invalidArgumentFailure(
                'Connection ' . $connectionId . ' is not an enabled Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $intervals = $this->schedules->intervals();
        if ($intervals->isFailure()) {
            return $intervals;
        }

        return Result::successWithObject(self::withInterval($connection, $intervals->getValue()));
    }

    /**
     * Records when a connection's sync last ran and what stopped it, null for a run that
     * finished.
     *
     * @return Result<null>
     */
    public function recordRun(int $connectionId, ?string $error): Result
    {
        return $this->repository->recordRun($connectionId, $error);
    }

    /**
     * The connection with the interval of its own schedule row, when it has one.
     *
     * @param array<int, int> $intervals connection id to minutes
     */
    private static function withInterval(TagSyncConnection $connection, array $intervals): TagSyncConnection
    {
        $minutes = $intervals[$connection->connectionId] ?? null;
        if ($minutes === null) {
            return $connection;
        }

        return $connection->withSettings($connection->settings->withIntervalMinutes($minutes));
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    private function apply(TagSyncConnection $connection, array $input, bool $ownScheduleOff = false): Result
    {
        $validated = $this->validated($connection, $input);
        if ($validated->isFailure()) {
            return $validated;
        }
        $settings = $validated->getValue();

        $saved = $this->repository->save($settings);
        if ($saved->isFailure()) {
            return $saved;
        }

        // An own schedule is a row on Settings, Schedules, which keeps the interval. The row
        // exists exactly while the connection is on its own schedule.
        $scheduled = $settings->schedule === TagSyncSchedule::Own
            ? $this->schedules->keep($settings->connectionId, $connection->name, $settings->intervalMinutes, $ownScheduleOff)
            : $this->schedules->remove($settings->connectionId);
        if ($scheduled->isFailure()) {
            return $scheduled;
        }

        $reloaded = $this->connection($settings->connectionId, includeDisabled: true);
        if ($reloaded->isFailure()) {
            return $reloaded;
        }

        return Result::successWithObject($reloaded->getValue()->settings, 'Tag sync settings saved.', LogLevel::Debug);
    }

    /**
     * The connection types a tag sync serves, in provider order.
     *
     * @return list<string>
     */
    private function connectionTypes(): array
    {
        return $this->integrations->providers();
    }

    /**
     * `$input` over the connection's current settings, each value and their combination
     * validated.
     *
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    private function validated(TagSyncConnection $connection, array $input): Result
    {
        $merged = $this->merge($connection->settings, $input);
        if ($merged->isFailure()) {
            return $merged;
        }

        $consistent = $this->validateTogether($merged->getValue());
        if ($consistent->isFailure()) {
            return $consistent;
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<TagSyncSettings>
     */
    private function merge(TagSyncSettings $current, array $input): Result
    {
        $unknown = array_diff(array_keys($input), self::INPUT_KEYS);
        if ($unknown !== []) {
            return self::refuse('Unknown tag sync setting: ' . implode(', ', $unknown) . '.');
        }

        $mode = $current->mode;
        if (array_key_exists('mode', $input)) {
            $mode = TagSyncMode::tryFrom(self::text($input['mode']));
            if ($mode === null) {
                return self::refuse(NameMark::fromStars('Choose *Off*, *Review*, or *Automatic* for the mode.'));
            }
        }
        $direction = $current->direction;
        if (array_key_exists('direction', $input)) {
            $direction = TagSyncDirection::tryFrom(self::text($input['direction']));
            if ($direction === null) {
                return self::refuse(NameMark::fromStars('Choose Pull or *Both Ways* for the direction.'));
            }
        }
        $schedule = $current->schedule;
        if (array_key_exists('schedule', $input)) {
            $schedule = TagSyncSchedule::tryFrom(self::text($input['schedule']));
            if ($schedule === null) {
                return self::refuse('Choose the sync of the connection or Own Schedule for the schedule.');
            }
        }
        $interval = $current->intervalMinutes;
        if (array_key_exists('interval_minutes', $input)) {
            $interval = self::positiveInt($input['interval_minutes']);
            if ($interval === null) {
                return self::refuse('The interval must be a whole number of minutes above 0.');
            }
        }
        $scope = $current->scope;
        if (array_key_exists('scope', $input)) {
            $scope = TagSyncScope::tryFrom(self::text($input['scope']));
            if ($scope === null) {
                return self::refuse(NameMark::fromStars('Choose *All*, All Except, or Only Matching for the tags.'));
            }
        }
        $filters = $current->filters;
        if (array_key_exists('filters', $input)) {
            if (!is_array($input['filters'])) {
                return self::refuse('Filters must be a list.');
            }
            $parsed = TagFilterSet::fromArray($input['filters']);
            if ($parsed->isFailure()) {
                return self::refuse(ReaderMessage::of($parsed));
            }
            $filters = $parsed->getValue();
        }
        $remoteDelete = $current->remoteDelete;
        if (array_key_exists('remote_delete', $input)) {
            $remoteDelete = TagRemoteDeleteAction::tryFrom(self::text($input['remote_delete']));
            if ($remoteDelete === null) {
                return self::refuse(NameMark::fromStars('Choose *Archive*, *Keep*, or *Delete* for a tag deleted in the linked connection.'));
            }
        }

        $switches = [
            'clean_separators' => $current->cleanSeparators,
            'smart_case' => $current->smartCase,
            'keep_short_upper' => $current->keepShortUpper,
            'random_colors' => $current->randomColors,
            'random_icons' => $current->randomIcons,
            'group_colors' => $current->groupColors,
            'group_icons' => $current->groupIcons,
            'show_in_media_panel' => $current->showInMediaPanel,
            'link_same_names' => $current->linkSameNames,
        ];
        foreach (self::SWITCH_NAMES as $key => $name) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = self::switchValue($input[$key]);
            if ($value === null) {
                return self::refuse($name . ' must be on or off.');
            }
            $switches[$key] = $value;
        }
        $appearance = ['color' => $current->color, 'icon' => $current->icon];
        foreach (['color' => ['random_colors', 'group_colors'], 'icon' => ['random_icons', 'group_icons']] as $kind => [$randomKey, $groupKey]) {
            if (array_key_exists($kind, $input)) {
                $value = self::text($input[$kind]);
                $appearance[$kind] = $value === '' ? null : $value;
            }
            $sourceKey = $kind . '_source';
            if (!array_key_exists($sourceKey, $input)) {
                continue;
            }
            $source = self::text($input[$sourceKey]);
            if (!in_array($source, ['none', 'random', 'group', 'custom'], true)) {
                return self::refuse(NameMark::fromStars('Choose *None*, *Random*, *Follow Group*, or ') . NameMark::of(ucfirst($kind)) . ' for ' . $kind . '.');
            }
            $switches[$randomKey] = $source === 'random';
            $switches[$groupKey] = $source === 'group';
            if ($source !== 'custom') {
                $appearance[$kind] = null;
            } elseif ($appearance[$kind] === null) {
                return self::refuse('Choose a specific ' . $kind . '.');
            }
        }
        if (($switches['random_colors'] && $switches['group_colors'])
            || ($switches['random_icons'] && $switches['group_icons'])) {
            return self::refuse(NameMark::fromStars('Choose either *Random* or *Follow Group* for each appearance setting.'));
        }
        if (($appearance['color'] !== null && ($switches['random_colors'] || $switches['group_colors']))
            || ($appearance['icon'] !== null && ($switches['random_icons'] || $switches['group_icons']))) {
            return self::refuse('Choose one source for each appearance setting.');
        }
        if ($appearance['color'] !== null && !TitleTagService::isValidColor($appearance['color'])) {
            return self::refuse('Choose a palette color, hex value, or CSS color name.');
        }
        $iconError = TitleTagService::iconValidationError($appearance['icon']);
        if ($iconError !== null) {
            return self::refuse($iconError);
        }

        return Result::successWithObject($current->withSettings(
            mode: $mode,
            direction: $direction,
            schedule: $schedule,
            intervalMinutes: $interval,
            scope: $scope,
            filters: $filters,
            cleanSeparators: $switches['clean_separators'],
            smartCase: $switches['smart_case'],
            keepShortUpper: $switches['keep_short_upper'],
            randomColors: $switches['random_colors'],
            randomIcons: $switches['random_icons'],
            linkSameNames: $switches['link_same_names'],
            remoteDelete: $remoteDelete,
            groupColors: $switches['group_colors'],
            groupIcons: $switches['group_icons'],
            color: $appearance['color'],
            icon: $appearance['icon'],
            showInMediaPanel: $switches['show_in_media_panel'],
        ));
    }

    /**
     * Checks the values that constrain each other once the input is merged.
     *
     * @return Result<null>
     */
    private function validateTogether(TagSyncSettings $settings): Result
    {
        if ($settings->scope === TagSyncScope::Only && $settings->filters->filters() === []) {
            return self::refuse('Only Matching needs at least one filter.', TagSyncSettingsRefusal::MissingFilters);
        }

        $minimum = $this->config->settingInt('schedules.minimum_interval_minutes');
        if ($settings->schedule === TagSyncSchedule::Own && $settings->intervalMinutes < $minimum) {
            return self::refuse(sprintf(
                'A schedule runs no more often than every %s. Raise the interval, or lower the minimum interval on'
                . ' ' . NameMark::of(SettingsPath::SystemSchedules->value) . '.',
                CountFormatter::withNoun($minimum, 'minute', 'minutes'),
            ));
        }

        return Result::success('Tag sync settings are consistent.', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function refuse(string $message, ?TagSyncSettingsRefusal $reason = null): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice, $reason)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || !ctype_digit($value)) {
                return null;
            }
        }
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $parsed === false ? null : $parsed;
    }

    /** Reads a switch posted as a bool, 0 or 1, or a form's on and off. */
    private static function switchValue(mixed $value): ?bool
    {
        if (!is_bool($value) && !is_int($value) && !is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }
}
