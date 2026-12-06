<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;

/**
 * v253 to v254: the names the app stored follow the renamed tasks, and Add Locking Tags becomes
 * Add Release Group Tags and Add Streaming Service Tags.
 *
 * A system schedule named after its task, a preset the app named `Default - <label>` or
 * `Schedule - <label> - <stamp>`, and a trigger named `<source>: <label>` take the new label. A
 * name someone gave is kept. A preset, schedule, or trigger of Add Locking Tags keeps the key,
 * which is Add Release Group Tags now, and one that tagged streaming services as well gets a
 * twin under Add Streaming Service Tags. A twin trigger starts off, because its URL is new. No
 * row is deleted, and past runs keep what they ran. See docs/TASK_ENGINE.md "Task identity".
 *
 * A run refuses a preset of another task, so each schedule and trigger ends linked only to
 * presets of its own task. Where one half's row was linked to a preset that now belongs to the
 * other task, it is linked instead to a preset of its own task that holds the options both
 * halves read, such as the opt-out tag, or to none when that preset set no such option.
 *
 * A run reads the options of its first preset under its own options, and Add Locking Tags with
 * its Add Release Group Tags switch off only removed duplicate tags. Add Release Group Tags has no
 * such switch and always adds the tags, so a schedule or trigger that stays under it while its
 * own options or its first preset switched that off is turned off, and `off_reason` holds the
 * sentence its row shows. V262TagRowsThatAddNoGroups does the same for a database that ran this
 * step before it turned such rows off.
 */
final class V254TaskCatalogNames implements MigrationStep
{
    /** @var array<string, array{0: string, 1: string}> Each renamed task's key to its label before and after this version. */
    public const array LABELS = [
        '5eb1adbc' => ['Fix ASS Subtitle Playback', 'Fix ASS Black Screen'],
        '44b898bb' => ['Fix Incompatible AAC', 'Fix AAC 5.1 Channel Layout'],
        '0714303e' => ['Repair Unreadable Containers', 'Repair Files Missing Audio or Video'],
        'a5f62764' => ['Convert Subtitles', 'Convert Subtitle Files'],
        'cdcdeb71' => ['Title Folder Report', 'Find Renamed Title Folders'],
        '79c42c09' => ['Sync Title Folder Name', 'Rename Title Folders to Match Media Manager'],
        'b3fc5052' => ['Sync Embedded Subtitles', 'Retime Embedded Subtitles'],
        'e4fe9391' => ['Sync Subtitle Files', 'Retime Subtitle Files'],
        'e2c0a608' => ['Sync Plex Metadata', 'Get Latest from All Plex Libraries'],
        '506e6fc9' => ['Sync Jellyfin Metadata', 'Get Latest from All Jellyfin Libraries'],
        '17fdcb5c' => ['Sync Emby Metadata', 'Get Latest from All Emby Libraries'],
        'a3596770' => ['Sync MediaInfo', 'Read Missing MediaInfo'],
        '8f33f57a' => ['Sync Recent Changes', 'Get Recent Changes from Managers and Servers'],
        'dd26fdf5' => ['Refresh Metadata Providers', 'Get Recent Changes from Metadata Providers'],
        '1d5e6e3f' => ['Update Media Manager File Languages', 'Set Audio Languages in Media Manager'],
        '3bb18fdb' => ['Remove Non-English Audio', 'Remove Audio in Other Languages'],
        '5cf91dee' => ['Remove Non-English Subtitles', 'Remove Subtitles in Other Languages'],
        '5ae46524' => ['Convert ASS to SRT', 'Convert Embedded ASS to SRT'],
        '4f522198' => ['Convert VTT to SRT', 'Convert Embedded VTT to SRT'],
        'bc92b037' => ['Trim Subtitles to Video Duration', 'Trim Embedded Subtitles to Video Duration'],
        '247a092a' => ['Clean Track Titles', 'Remove Words from Track Titles'],
        'd40f1014' => ['Strip Special Characters', 'Replace Special Characters in Filenames'],
        '5184af5c' => ['Add Locking Tags', 'Add Release Group Tags'],
        '3fc27da9' => ['Add to Media Manager', 'Add Titles Back to Media Manager'],
        '20c92dd9' => ['Lock Metadata in Plex', 'Lock Episode Titles and Summaries in Plex'],
        'f716a4f8' => ['Unlock Metadata in Plex', 'Unlock Episode Titles and Summaries in Plex'],
        '79e7bc1a' => ['Set Episode Order', 'Set Episode Order in Plex'],
        '6f3d725e' => ['Put Watch History Back', 'Restore Watch History After Renames'],
        '397a792f' => ['Restore File', 'Restore File Version'],
        'a7825133' => ['Create Support Export', 'Export Support Database'],
        '09d9afa7' => ['Export as CSV', 'Export Table as CSV'],
        'aa11a5b7' => ['File Cleanup', 'Clean Up Tabularr Data'],
        'f40cb90c' => ['List Library Files', 'List Library File History'],
        'bb911f39' => ['Export Artwork', 'Write Artwork Files'],
        '07c478db' => ['Find Trash Folders', 'Record Trash Drives'],
        '82dce7a0' => ['Clean Up After Upgrades', 'Clean Up After Media Manager Upgrades'],
        '0dd0c39e' => ['Split Multi-Episode File', 'Split Multi-Episode Files'],
        '007417ad' => ['Rename Subtitles', 'Rename Subtitle Files'],
        '180674e4' => ['Shorten Filenames', 'Shorten Long Filenames'],
    ];

    /** Add Locking Tags, which keeps its key as Add Release Group Tags. */
    public const string RELEASE_GROUPS = '5184af5c';

    /** Add Streaming Service Tags, which takes the streaming half of a stored row. */
    public const string STREAMING_SERVICES = 'ae01d58d';

    public const string SERVICES_LABEL = 'Add Streaming Service Tags';

    /**
     * Marks the twin a settings file's trigger gets at import, which no program calls yet, so
     * Import Complete does not list its URL as one that changed.
     */
    public const string FILE_TWIN = 'split_twin';

    /** The words a twin schedule or trigger whose name someone gave adds to that name. */
    public const string TWIN_SUFFIX = ' (Streaming Services)';

    /** The options of Add Locking Tags that only one half reads, each with the half. */
    private const array HALF_OPTIONS = [
        'release_groups'                      => 'groups',
        'remove_duplicate_release_group_tags' => 'groups',
        'streaming_platforms'                 => 'services',
        'add_release_group_tags'              => 'none',
        'add_platform_tags'                   => 'none',
    ];

    public function targetVersion(): int
    {
        return 254;
    }

    public function describe(): string
    {
        return 'Naming the stored schedules, presets, and triggers after the renamed tasks, and splitting Add Locking Tags in two';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (['schedules', 'triggers'] as $table) {
            if ($ddl->columnExists($table, 'task_key') && !$ddl->addColumnIfMissing($table, 'off_reason', CurrentSchema::OFF_REASON)) {
                return Result::databaseFailure('Could not add ' . $table . '.off_reason: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $twins = 0;
        foreach ([
            fn(): Result => $this->renameStoredNames($db, $ddl),
            function () use ($db, $ddl, &$twins): Result {
                $split = $this->splitLockingTags($db, $ddl);
                $twins = $split->isSuccess() ? Cast::toInt($split->getValue()) : 0;

                return $split;
            },
        ] as $part) {
            $done = $part();
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not follow the renamed tasks: ' . $done->getMessage())->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if ($twins > 0) {
            $logger->info(sprintf('%s schedule(s) and trigger(s) of Add Locking Tags tagged streaming services too, and each has a twin under Add Streaming Service Tags. A twin trigger starts off, with a new URL.', CountFormatter::format($twins)), $category);
        }

        return Result::success('Stored names follow the renamed tasks.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The sentence on the row of a schedule or trigger of Add Release Group Tags that stays off,
     * because what it ran with as Add Locking Tags switched Add Release Group Tags off.
     *
     * @param string $source what switched it off, such as `its preset "Mine"` or `its own options`
     * @param bool $wasOn whether the row was on, so Tabularr is the one that turned it off
     * @param string $when when Tabularr turned it off, after "Tabularr turned this off"
     */
    public static function offReason(string $source, bool $wasOn, string $when = 'when it was updated'): string
    {
        $because = $source . ' had the Add Release Group Tags switch off when this task was Add Locking Tags, and the task Add Release Group Tags always adds release group tags in Sonarr and Radarr.';

        return $wasOn
            ? 'Tabularr turned this off ' . $when . ', because ' . $because . ' Turn it on again only if it should add them.'
            : 'This stays off, because ' . $because . ' Turn it on only if it should add them.';
    }

    /**
     * What switched Add Release Group Tags off for a run of a stored row of Add Locking Tags, or
     * null when it was on. The row's own options come first, then its first preset, because a
     * run reads only the first preset's options beneath its own.
     *
     * @param array<string, mixed> $options the row's own options
     * @param array<string, mixed>|null $firstPreset the stored row of its first preset, or null
     */
    public static function groupsSwitchedOffBy(array $options, ?array $firstPreset): ?string
    {
        if (array_key_exists('add_release_group_tags', $options)) {
            return Cast::toBool($options['add_release_group_tags'], true) ? null : 'its own options';
        }
        $presetOptions = $firstPreset === null ? [] : Json::decodeObjectOrEmpty(RowCast::string($firstPreset['options_json'] ?? null));
        if (!array_key_exists('add_release_group_tags', $presetOptions) || Cast::toBool($presetOptions['add_release_group_tags'], true)) {
            return null;
        }

        return 'its preset "' . RowCast::string($firstPreset['preset_name'] ?? null) . '"';
    }

    /**
     * The task preset rows of a settings file written before the split, split the way this step
     * splits the stored ones, with a line for Import Complete about each preset that changes and
     * an index the file's schedules and triggers read their presets in.
     *
     * A preset of Add Locking Tags that added only streaming service tags becomes a preset of Add
     * Streaming Service Tags, one that added both kinds comes in as two presets of the same name,
     * and the rest become presets of Add Release Group Tags. One of those that had the Add Release
     * Group Tags switch off is marked `off`, because the schedules and triggers that use it would
     * now add the tags it never added. A file written after the split holds none of the switches,
     * so its rows are left as they are.
     *
     * @param list<mixed> $rows
     * @return array{rows: list<mixed>, notes: list<string>, index: array<string, array{fate: string, name: string, twin: string, off: bool, halves: array{groups: bool, services: bool}}>}
     */
    public static function splitFilePresets(array $rows): array
    {
        $split = [];
        $notes = [];
        $index = [];
        foreach ($rows as $row) {
            if (!is_array($row) || Cast::toString($row['task_key'] ?? '') !== self::RELEASE_GROUPS) {
                $split[] = $row;
                continue;
            }
            $name = trim(Cast::toString($row['preset_name'] ?? ''));
            $uid = trim(Cast::toString($row['uid'] ?? ''));
            $options = self::fileOptions($row);
            if ($options === null) {
                // A preset of Add Release Group Tags stays one, and a twin row of the file leaves it out.
                $index['name:' . mb_strtolower($name)] = ['fate' => 'stays', 'name' => $name, 'twin' => $name, 'off' => false, 'halves' => ['groups' => true, 'services' => false]];
                if ($uid !== '') {
                    $index['uid:' . $uid] = $index['name:' . mb_strtolower($name)];
                }
                $split[] = $row;
                continue;
            }
            $halves = self::halves($options);
            $fate = match (true) {
                $halves['services'] && !$halves['groups'] => 'moves',
                $halves['services']                       => 'twin',
                default                                   => 'stays',
            };
            $preset = [
                'fate'   => $fate,
                'name'   => $fate === 'moves' ? self::servicesName($name, false) : (self::presetName(self::RELEASE_GROUPS, $name) ?? $name),
                'twin'   => self::servicesName($name, false),
                'off'    => $fate === 'stays' && self::groupsSwitchedOffBy($options, null) !== null,
                'halves' => $halves,
            ];
            if ($uid !== '') {
                $index['uid:' . $uid] = $preset;
            }
            $index['name:' . mb_strtolower($name)] = $preset;
            unset($row['config']);
            $row['preset_name'] = $preset['name'];
            $row['options'] = self::halfOptions($options, $fate === 'moves');
            if ($fate === 'moves') {
                $row['task_key'] = self::STREAMING_SERVICES;
                $notes[] = sprintf('The task preset "%s" of Add Locking Tags came in as a preset of %s, because it added only streaming service tags.', $name, self::SERVICES_LABEL);
            }
            $split[] = $row;
            if ($fate === 'twin') {
                $twin = $row;
                $twin['preset_name'] = $preset['twin'];
                $twin['task_key'] = self::STREAMING_SERVICES;
                $twin['uid'] = '';
                $twin['options'] = self::halfOptions($options, true);
                $split[] = $twin;
                $notes[] = sprintf('The task preset "%s" of Add Locking Tags came in as two presets, one of %s and one of %s, because Add Locking Tags is now these two tasks.', $name, self::LABELS[self::RELEASE_GROUPS][1], self::SERVICES_LABEL);
            }
            if ($preset['off']) {
                $notes[] = sprintf('The task preset "%s" of Add Locking Tags had the Add Release Group Tags switch off, so it only removed duplicate tags. It came in as a preset of %s, which always adds release group tags in Sonarr and Radarr, so each schedule and trigger that uses it is off.', $name, self::LABELS[self::RELEASE_GROUPS][1]);
            }
        }

        return ['rows' => $split, 'notes' => $notes, 'index' => $index];
    }

    /**
     * The schedule or trigger rows of a settings file written before the split, split the way
     * this step splits the stored ones, with a line for Import Complete about each row that
     * changes and the names of the rows that would now add release group tags they never added.
     *
     * A row follows its own options and the file's presets it names, through the index of
     * {@see splitFilePresets()}. A row that tagged only streaming services moves to Add Streaming
     * Service Tags, and one that tagged both kinds gets a twin there, which a trigger makes with
     * a URL of its own. Each row then names only presets of its own task: a twin preset by its
     * name, because it has no id in the file, and a preset of the other task not at all.
     *
     * @param list<mixed> $rows
     * @param array<string, array{fate: string, name: string, twin: string, off: bool, halves: array{groups: bool, services: bool}}> $index
     * @param bool $portable whether the rows name their presets under `presets`, else under `preset_names`
     * @return array{rows: list<mixed>, notes: list<string>, off: array<string, string>} `off` maps a row's lowercased name to what switched it off
     */
    public static function splitFileRows(array $rows, string $nameKey, bool $portable, array $index, bool $triggers): array
    {
        $split = [];
        $notes = [];
        $off = [];
        $noun = $triggers ? 'trigger' : 'schedule';
        foreach ($rows as $row) {
            if (!is_array($row) || Cast::toString($row['task_key'] ?? '') !== self::RELEASE_GROUPS) {
                $split[] = $row;
                continue;
            }
            $own = self::fileOptions($row);
            $named = self::fileReferences($row, $portable);
            $presets = array_map(static fn(array $reference): ?array => $index['uid:' . $reference['uid']] ?? $index['name:' . mb_strtolower($reference['name'])] ?? null, $named);
            $changes = array_filter($presets, static fn(?array $preset): bool => in_array($preset['fate'] ?? null, ['moves', 'twin'], true) || ($preset['off'] ?? false));
            if ($own === null && $changes === []) {
                $split[] = $row;
                continue;
            }
            $halves = self::halves($own ?? []);
            foreach ($presets as $preset) {
                $halves['groups'] = $halves['groups'] || ($preset['halves']['groups'] ?? false);
                $halves['services'] = $halves['services'] || ($preset['halves']['services'] ?? false);
            }
            $moves = $halves['services'] && !$halves['groups'];
            $name = trim(Cast::toString($row[$nameKey] ?? ''));
            $mainName = match (true) {
                $moves                                                => self::servicesName($name, false),
                $triggers && str_ends_with($name, ': Add Locking Tags') => substr($name, 0, -strlen('Add Locking Tags')) . self::LABELS[self::RELEASE_GROUPS][1],
                default                                               => $name,
            };
            $switchedOffBy = match (true) {
                $moves                                                             => null,
                $own !== null && array_key_exists('add_release_group_tags', $own) => Cast::toBool($own['add_release_group_tags'], true) ? null : 'its own options',
                ($presets[0]['off'] ?? false) === true                             => 'its preset "' . ($named[0]['name'] ?? '') . '"',
                default                                                            => null,
            };
            if ($switchedOffBy !== null) {
                $off[mb_strtolower($mainName)] = $switchedOffBy;
            }
            $split[] = self::fileRowUnder($row, $own, $named, $presets, $portable, $moves, $nameKey, $mainName, $notes, $noun);
            if ($moves) {
                $notes[] = sprintf('The %s "%s" of Add Locking Tags came in as "%s" of %s, because it added only streaming service tags.', $noun, $name, $mainName, self::SERVICES_LABEL);
                continue;
            }
            if (!$halves['services']) {
                continue;
            }
            $twinName = self::servicesName($name, true);
            $twin = self::fileRowUnder($row, $own, $named, $presets, $portable, true, $nameKey, $twinName, $notes, $noun);
            if ($triggers) {
                unset($twin['uid'], $twin['id']);
                $twin[self::FILE_TWIN] = true;
            }
            $split[] = $twin;
            $notes[] = sprintf('The %s "%s" of Add Locking Tags came in as two, "%s" of %s and "%s" of %s, because Add Locking Tags is now these two tasks.', $noun, $name, $mainName, self::LABELS[self::RELEASE_GROUPS][1], $twinName, self::SERVICES_LABEL)
                . ($triggers ? sprintf(' The program that called "%s" does not call "%s" yet, so add the URL of "%s" there too, which %s shows, when it should add streaming service tags.', $name, $twinName, $twinName, SettingsPath::Triggers->value) : '');
        }

        return ['rows' => $split, 'notes' => $notes, 'off' => $off];
    }

    /**
     * One half of a file's schedule or trigger row: its task, name, own options, and the
     * presets of its own task that it names.
     *
     * @param array<int|string, mixed> $row
     * @param array<string, mixed>|null $own the row's own options before the split, or null when they hold no switch
     * @param list<array{builtin_key: string, uid: string, name: string}> $named
     * @param list<array{fate: string, name: string, twin: string, off: bool, halves: array{groups: bool, services: bool}}|null> $presets
     * @param list<string> $notes
     * @return array<int|string, mixed>
     */
    private static function fileRowUnder(array $row, ?array $own, array $named, array $presets, bool $portable, bool $services, string $nameKey, string $name, array &$notes, string $noun): array
    {
        $row['task_key'] = $services ? self::STREAMING_SERVICES : self::RELEASE_GROUPS;
        $row[$nameKey] = $name;
        if ($own !== null) {
            unset($row['config']);
            $row['options'] = self::halfOptions($own, $services);
        }
        $references = [];
        foreach ($named as $position => $reference) {
            $preset = $presets[$position] ?? null;
            $kept = match ($preset['fate'] ?? null) {
                null    => $reference,
                'moves' => $services ? $reference : null,
                'stays' => $services ? null : $reference,
                default => $services ? ['builtin_key' => '', 'uid' => '', 'name' => $preset['twin'] ?? ''] : $reference,
            };
            if ($kept === null) {
                $notes[] = sprintf('The %s "%s" does not use the preset "%s", because that preset belongs to %s now.', $noun, $name, $reference['name'], $services ? self::LABELS[self::RELEASE_GROUPS][1] : self::SERVICES_LABEL);
                continue;
            }
            $references[] = $kept;
        }
        if ($portable) {
            $row['presets'] = array_map(static fn(array $reference): array => array_filter($reference, static fn(string $value): bool => $value !== ''), $references);
        } else {
            $row['preset_names'] = array_map(static fn(array $reference): string => $reference['name'], $references);
        }

        return $row;
    }

    /**
     * The options of a file's row of Add Locking Tags when they hold a key only that task had,
     * else null, because a row written after the split needs no change.
     *
     * @param array<int|string, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function fileOptions(array $row): ?array
    {
        $options = $row['options'] ?? $row['config'] ?? null;
        if (!is_array($options)) {
            return null;
        }
        $options = Cast::toStringKeyedArray($options);
        foreach (['streaming_platforms', 'add_release_group_tags', 'add_platform_tags'] as $key) {
            if (array_key_exists($key, $options)) {
                return $options;
            }
        }

        return null;
    }

    /**
     * The presets a file's row names, as the settings import reads them.
     *
     * @param array<int|string, mixed> $row
     * @return list<array{builtin_key: string, uid: string, name: string}>
     */
    private static function fileReferences(array $row, bool $portable): array
    {
        $entries = $row[$portable ? 'presets' : 'preset_names'] ?? null;
        $references = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $entry = $portable ? (is_array($entry) ? $entry : []) : ['name' => $entry];
            $references[] = [
                'builtin_key' => trim(Cast::toString($entry['builtin_key'] ?? '')),
                'uid'         => trim(Cast::toString($entry['uid'] ?? '')),
                'name'        => trim(Cast::toString($entry['name'] ?? '')),
            ];
        }

        return $references;
    }

    /** The name a preset the app named takes, or null when the app did not name it. */
    public static function presetName(string $taskKey, string $name): ?string
    {
        [$old, $new] = self::LABELS[$taskKey] ?? ['', ''];
        if ($old === '') {
            return null;
        }
        if ($name === 'Default - ' . $old) {
            return 'Default - ' . $new;
        }
        if (preg_match('/^Schedule - ' . preg_quote($old, '/') . '( - \d{8}-\d{6})$/', $name, $match) === 1) {
            return 'Schedule - ' . $new . $match[1];
        }

        return null;
    }

    /**
     * Which halves a stored row of Add Locking Tags asked for, from its options. A half asks
     * when its switch, on by default, is on and its list holds an entry.
     *
     * @param array<string, mixed> $options
     * @return array{groups: bool, services: bool}
     */
    public static function halves(array $options): array
    {
        $listed = static fn(string $key): bool => array_filter(Cast::toStringList((array) ($options[$key] ?? [])), static fn(string $entry): bool => trim($entry) !== '') !== [];
        $on = static fn(string $key): bool => Cast::toBool($options[$key] ?? true, true);

        return [
            'groups'   => $on('add_release_group_tags') && $listed('release_groups'),
            'services' => $on('add_platform_tags') && $listed('streaming_platforms'),
        ];
    }

    /**
     * The options of one half, the shared ones kept, the other half's left out, and the
     * streaming list under its new key.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function halfOptions(array $options, bool $services): array
    {
        $half = [];
        foreach ($options as $key => $value) {
            $owner = self::HALF_OPTIONS[$key] ?? 'both';
            if ($owner === 'both' || $owner === ($services ? 'services' : 'groups')) {
                $half[$key === 'streaming_platforms' ? 'streaming_services' : $key] = $value;
            }
        }

        return $half;
    }

    /** @return Result<mixed> */
    private function renameStoredNames(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        foreach (self::LABELS as $key => [$old, $new]) {
            $bindings = [':key' => [$key, SQLITE3_TEXT], ':old' => [$old, SQLITE3_TEXT], ':new' => [$new, SQLITE3_TEXT]];
            if ($ddl->columnExists('schedules', 'system_key')) {
                $done = $this->write($db, "UPDATE schedules SET schedule_name = :new WHERE kind = 'system' AND task_key = :key AND schedule_name = :old", $bindings);
                if ($done->isFailure()) {
                    return $done;
                }
            }
            if ($ddl->columnExists('triggers', 'task_key')) {
                // A trigger Setup made is named `<source>: <label>`.
                $done = $this->write($db, "UPDATE triggers SET name = substr(name, 1, length(name) - length(:old)) || :new
                    WHERE task_key = :key AND length(name) > length(:old) + 2 AND substr(name, -length(:old) - 2) = ': ' || :old", $bindings);
                if ($done->isFailure()) {
                    return $done;
                }
            }
        }
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return self::nothingToDo();
        }
        $presets = $this->fetch($db, 'SELECT id, task_key, preset_name FROM task_presets ORDER BY id', [], 'Read the task presets');
        if ($presets->isFailure()) {
            return $presets;
        }
        $names = [];
        foreach ($presets->getValue() as $row) {
            $names[RowCast::string($row['task_key'] ?? null) . "\n" . mb_strtolower(RowCast::string($row['preset_name'] ?? null))] = true;
        }
        foreach ($presets->getValue() as $row) {
            $key = RowCast::string($row['task_key'] ?? null);
            $name = self::presetName($key, RowCast::string($row['preset_name'] ?? null));
            if ($name === null || isset($names[$key . "\n" . mb_strtolower($name)])) {
                continue;
            }
            $names[$key . "\n" . mb_strtolower($name)] = true;
            $done = $this->write($db, 'UPDATE task_presets SET preset_name = :name WHERE id = :id', [
                ':name' => [$name, SQLITE3_TEXT],
                ':id'   => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
            ]);
            if ($done->isFailure()) {
                return $done;
            }
        }

        return self::nothingToDo();
    }

    /** @return Result<int> How many schedules and triggers got a twin. */
    private function splitLockingTags(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $category = LogCategory::forClass(self::class);
        // A preset that asked for streaming services moves to the new task, or has a twin
        // there when it asked for release groups too.
        $presetHalves = [];
        // What the links of a schedule or trigger need to know of each preset: its row before the
        // split, the task it ends under, its twin, and the presets made for the other task.
        $known = ['rows' => [], 'keys' => [], 'twins' => [], 'made' => []];
        if ($ddl->columnExists('task_presets', 'task_key')) {
            $presets = $this->fetch($db, 'SELECT * FROM task_presets WHERE task_key = :key ORDER BY id', [':key' => [self::RELEASE_GROUPS, SQLITE3_TEXT]], 'Read the tag presets');
            if ($presets->isFailure()) {
                return $presets;
            }
            foreach ($presets->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                $options = Json::decodeObjectOrEmpty(RowCast::string($row['options_json'] ?? null));
                $halves = self::halves($options);
                $presetHalves[$id] = $halves;
                $known['rows'][$id] = $row;
                $known['keys'][$id] = $halves['services'] && !$halves['groups'] ? self::STREAMING_SERVICES : self::RELEASE_GROUPS;
                $groups = self::json(self::halfOptions($options, false));
                $services = self::json(self::halfOptions($options, true));
                if ($halves['services'] && !$halves['groups']) {
                    $done = $this->write($db, 'UPDATE task_presets SET task_key = :task, options_json = :options, preset_name = :name WHERE id = :id', [
                        ':task' => [self::STREAMING_SERVICES, SQLITE3_TEXT], ':options' => [$services, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER],
                        ':name' => [self::servicesName(RowCast::string($row['preset_name'] ?? null), false), SQLITE3_TEXT],
                    ]);
                } else {
                    $done = $this->write($db, 'UPDATE task_presets SET options_json = :options WHERE id = :id', [':options' => [$groups, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]]);
                }
                if ($done->isFailure()) {
                    return $done;
                }
                if ($halves['services'] && $halves['groups']) {
                    $twin = $this->write($db, 'INSERT INTO task_presets (preset_name, task_key, description, options_json, uid)
                        VALUES (:name, :task, :description, :options, lower(hex(randomblob(16))))', [
                        ':name'        => [self::servicesName(RowCast::string($row['preset_name'] ?? null), false), SQLITE3_TEXT],
                        ':task'        => [self::STREAMING_SERVICES, SQLITE3_TEXT],
                        ':description' => [RowCast::nullableString($row['description'] ?? null), SQLITE3_TEXT],
                        ':options'     => [$services, SQLITE3_TEXT],
                    ]);
                    if ($twin->isFailure()) {
                        return $twin;
                    }
                    $known['twins'][$id] = $db->lastInsertRowID();
                }
            }
        }

        $twins = 0;
        foreach ([
            ['schedules', 'schedule_task_presets', 'schedule_id', "kind = 'user'", 'schedule_name'],
            ['triggers', 'trigger_task_presets', 'trigger_id', '1 = 1', 'name'],
        ] as [$table, $links, $linkKey, $owned, $nameColumn]) {
            if (!$ddl->columnExists($table, 'task_key') || !$ddl->columnExists($links, 'preset_id')) {
                continue;
            }
            /* sql-identifier: every interpolated value comes from this method's own list */
            $rows = $this->fetch($db, "SELECT * FROM {$table} WHERE task_key = :key AND {$owned} ORDER BY id", [':key' => [self::RELEASE_GROUPS, SQLITE3_TEXT]], 'Read the tag ' . $table);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                /* sql-identifier: every interpolated value comes from this method's own list */
                $linked = $this->fetch($db, "SELECT position, preset_id FROM {$links} WHERE {$linkKey} = :id ORDER BY position", [':id' => [$id, SQLITE3_INTEGER]], 'Read the presets of a tag ' . $table);
                if ($linked->isFailure()) {
                    return $linked;
                }
                $options = array_key_exists('options_json', $row) ? Json::decodeObjectOrEmpty(RowCast::string($row['options_json'] ?? null)) : [];
                $halves = ['groups' => false, 'services' => false];
                foreach ([...array_map(static fn(array $link): array => $presetHalves[RowCast::int($link['preset_id'] ?? null)] ?? ['groups' => false, 'services' => false], $linked->getValue()), self::halves($options)] as $asked) {
                    $halves['groups'] = $halves['groups'] || $asked['groups'];
                    $halves['services'] = $halves['services'] || $asked['services'];
                }
                if (array_key_exists('options_json', $row)) {
                    /* sql-identifier: $table comes from this method's own list */
                    $done = $this->write($db, "UPDATE {$table} SET options_json = :options WHERE id = :id", [
                        ':options' => [self::json(self::halfOptions($options, $halves['services'] && !$halves['groups'])), SQLITE3_TEXT],
                        ':id'      => [$id, SQLITE3_INTEGER],
                    ]);
                    if ($done->isFailure()) {
                        return $done;
                    }
                }
                $linkedIds = array_map(static fn(array $link): int => RowCast::int($link['preset_id'] ?? null), $linked->getValue());
                $moves = $halves['services'] && !$halves['groups'];
                $switchedOffBy = $moves ? null : self::groupsSwitchedOffBy($options, $known['rows'][$linkedIds[0] ?? 0] ?? null);
                if ($moves) {
                    /* sql-identifier: $table and $nameColumn come from this method's own list */
                    $done = $this->write($db, "UPDATE {$table} SET task_key = :task, {$nameColumn} = :name WHERE id = :id", [
                        ':task' => [self::STREAMING_SERVICES, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER],
                        ':name' => [self::servicesName(RowCast::string($row[$nameColumn] ?? null), false), SQLITE3_TEXT],
                    ]);
                    if ($done->isFailure()) {
                        return $done;
                    }
                }
                // The row's own links follow the task it ends under.
                $done = $this->link($db, $links, $linkKey, $id, $linkedIds, $moves, $known);
                if ($done->isFailure()) {
                    return $done;
                }
                if ($switchedOffBy !== null) {
                    $done = self::turnOff($db, $table, $id, self::offReason($switchedOffBy, RowCast::bool($row[$table === 'triggers' ? 'is_enabled' : 'enabled'] ?? null)));
                    if ($done->isFailure()) {
                        return $done;
                    }
                }
                if ($moves || !$halves['services']) {
                    continue;
                }
                $twin = $this->twin($db, $table, $row, $nameColumn, $options);
                if ($twin->isFailure()) {
                    return $twin;
                }
                $done = $this->link($db, $links, $linkKey, Cast::toInt($twin->getValue()), $linkedIds, true, $known);
                if ($done->isFailure()) {
                    return $done;
                }
                $twins++;
            }
        }

        return Result::successWithInt($twins)->withCategory($category);
    }

    /**
     * Links a schedule or trigger to the presets of its own task that stand for the presets it
     * was linked to, in their order. Links that already name those presets are left as they are.
     *
     * @param list<int> $presetIds the presets the row was linked to before the split, in order
     * @param array{rows: array<int, array<string, mixed>>, keys: array<int, string>, twins: array<int, int>, made: array<string, int>} $presets
     * @return Result<mixed>
     */
    private function link(SqliteConnection $db, string $links, string $linkKey, int $ownerId, array $presetIds, bool $services, array &$presets): Result
    {
        $own = [];
        foreach ($presetIds as $presetId) {
            $under = $this->presetUnder($db, $presets, $presetId, $services);
            if ($under->isFailure()) {
                return $under;
            }
            $ownId = Cast::toInt($under->getValue());
            if ($ownId > 0 && !in_array($ownId, $own, true)) {
                $own[] = $ownId;
            }
        }
        /* sql-identifier: $links and $linkKey come from the caller's own list */
        $stored = $this->fetch($db, "SELECT preset_id FROM {$links} WHERE {$linkKey} = :id ORDER BY position", [':id' => [$ownerId, SQLITE3_INTEGER]], 'Read the presets of a tag row');
        if ($stored->isFailure()) {
            return $stored;
        }
        if (array_map(static fn(array $link): int => RowCast::int($link['preset_id'] ?? null), $stored->getValue()) === $own) {
            return self::nothingToDo();
        }
        /* sql-identifier: $links and $linkKey come from the caller's own list */
        $done = $this->write($db, "DELETE FROM {$links} WHERE {$linkKey} = :id", [':id' => [$ownerId, SQLITE3_INTEGER]]);
        if ($done->isFailure()) {
            return $done;
        }
        foreach ($own as $position => $presetId) {
            /* sql-identifier: $links and $linkKey come from the caller's own list */
            $done = $this->write($db, "INSERT INTO {$links} ({$linkKey}, position, preset_id) VALUES (:owner, :position, :preset)", [
                ':owner'    => [$ownerId, SQLITE3_INTEGER],
                ':position' => [$position, SQLITE3_INTEGER],
                ':preset'   => [$presetId, SQLITE3_INTEGER],
            ]);
            if ($done->isFailure()) {
                return $done;
            }
        }

        return self::nothingToDo();
    }

    /**
     * The preset that stands for a preset of Add Locking Tags under one of the two tasks, or 0
     * when none does. It is the preset itself when it ends under that task, its twin when it
     * has one there, and otherwise a new preset of that task with the options both halves read,
     * which is made once, or none when the preset set no such option. A preset of another task
     * than Add Locking Tags is returned as it is.
     *
     * @param array{rows: array<int, array<string, mixed>>, keys: array<int, string>, twins: array<int, int>, made: array<string, int>} $presets
     * @return Result<int>
     */
    private function presetUnder(SqliteConnection $db, array &$presets, int $presetId, bool $services): Result
    {
        $category = LogCategory::forClass(self::class);
        $task = $services ? self::STREAMING_SERVICES : self::RELEASE_GROUPS;
        if (!isset($presets['rows'][$presetId]) || $presets['keys'][$presetId] === $task) {
            return Result::successWithInt($presetId)->withCategory($category);
        }
        if ($services && isset($presets['twins'][$presetId])) {
            return Result::successWithInt($presets['twins'][$presetId])->withCategory($category);
        }
        $made = $task . ':' . $presetId;
        if (isset($presets['made'][$made])) {
            return Result::successWithInt($presets['made'][$made])->withCategory($category);
        }
        $row = $presets['rows'][$presetId];
        $shared = array_filter(
            Json::decodeObjectOrEmpty(RowCast::string($row['options_json'] ?? null)),
            static fn(string $key): bool => !isset(self::HALF_OPTIONS[$key]),
            ARRAY_FILTER_USE_KEY,
        );
        if ($shared === []) {
            $presets['made'][$made] = 0;

            return Result::successWithInt(0)->withCategory($category);
        }
        $name = RowCast::string($row['preset_name'] ?? null);
        $name = $services ? self::servicesName($name, false) : $name;
        // A preset's name is its own within its task, whatever its case.
        while (true) {
            $taken = $this->fetch($db, 'SELECT 1 FROM task_presets WHERE task_key = :task AND preset_name = :name COLLATE NOCASE', [':task' => [$task, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT]], 'Read whether a preset name is taken');
            if ($taken->isFailure()) {
                return $taken;
            }
            if ($taken->getValue() === []) {
                break;
            }
            $name .= $services ? self::TWIN_SUFFIX : ' (Release Groups)';
        }
        $insert = $this->write($db, 'INSERT INTO task_presets (preset_name, task_key, description, options_json, uid)
            VALUES (:name, :task, :description, :options, lower(hex(randomblob(16))))', [
            ':name'        => [$name, SQLITE3_TEXT],
            ':task'        => [$task, SQLITE3_TEXT],
            ':description' => [RowCast::nullableString($row['description'] ?? null), SQLITE3_TEXT],
            ':options'     => [self::json($shared), SQLITE3_TEXT],
        ]);
        if ($insert->isFailure()) {
            return $insert;
        }
        $presets['made'][$made] = $db->lastInsertRowID();

        return Result::successWithInt($presets['made'][$made])->withCategory($category);
    }

    /**
     * Turns a schedule or trigger off with the sentence its row shows, unless Tabularr turned it
     * off before, so a second run keeps the first sentence.
     *
     * @return Result<mixed>
     */
    public static function turnOff(SqliteConnection $db, string $table, int $id, string $reason): Result
    {
        $switch = $table === 'triggers' ? 'is_enabled' : 'enabled';
        /* sql-identifier: $table and $switch name one of the two tables this class writes */
        $statement = $db->prepare("UPDATE {$table} SET {$switch} = 0, off_reason = :reason WHERE id = :id AND off_reason IS NULL");
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare turning off a tag ' . $table . ' row: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':reason', $reason, SQLITE3_TEXT);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $done = $statement->execute();
        $statement->close();

        return $done === false
            ? Result::databaseFailure('Could not turn off a tag ' . $table . ' row: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class))
            : self::nothingToDo();
    }

    /**
     * A copy of a schedule or trigger under Add Streaming Service Tags. A trigger's copy
     * starts off with a new id in its URL, which no app calls yet.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $options
     * @return Result<int>
     */
    private function twin(SqliteConnection $db, string $table, array $row, string $nameColumn, array $options): Result
    {
        $values = $row;
        unset($values['id'], $values['created_at'], $values['updated_at']);
        $values['task_key'] = self::STREAMING_SERVICES;
        $values[$nameColumn] = self::servicesName(RowCast::string($row[$nameColumn] ?? null), true);
        if (array_key_exists('options_json', $values)) {
            $values['options_json'] = self::json(self::halfOptions($options, true));
        }
        if ($table === 'triggers') {
            $values['is_enabled'] = 0;
            $values['uid'] = bin2hex(random_bytes(16));
            $values['retired_hook_path'] = null;
        }
        if ($table === 'schedules') {
            $values['last_job_id'] = null;
            $values['last_run_at'] = null;
        }
        $columns = array_keys($values);
        $bindings = [];
        foreach ($values as $column => $value) {
            $bindings[':' . $column] = [$value, is_int($value) ? SQLITE3_INTEGER : ($value === null ? SQLITE3_NULL : SQLITE3_TEXT)];
        }
        /* sql-identifier: $table comes from the caller's list, and the columns are the row's own */
        $done = $this->write($db, 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_map(static fn(string $column): string => ':' . $column, $columns)) . ')', $bindings);
        if ($done->isFailure()) {
            return $done;
        }

        return Result::successWithInt($db->lastInsertRowID());
    }

    /**
     * The name a row takes under Add Streaming Service Tags. A name the app gave takes the new
     * label, and a twin schedule or trigger whose name someone gave adds the suffix, so the
     * two read apart in one list. A preset keeps its name, which is unique within its task.
     */
    private static function servicesName(string $name, bool $suffix): string
    {
        foreach (['Add Locking Tags', 'Add Release Group Tags'] as $label) {
            if (str_ends_with($name, $label)) {
                return substr($name, 0, -strlen($label)) . self::SERVICES_LABEL;
            }
        }

        return $suffix ? $name . self::TWIN_SUFFIX : $name;
    }

    /**
     * Options as the object the tables store, which an empty list of them is too.
     *
     * @param array<string, mixed> $options
     */
    private static function json(array $options): string
    {
        return $options === [] ? '{}' : (Json::encodeValue($options) ?? '{}');
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<mixed>
     */
    private function write(SqliteConnection $db, string $sql, array $bindings = []): Result
    {
        $statement = $this->bound($db, $sql, $bindings);
        if ($statement instanceof Result) {
            return $statement;
        }
        $done = $statement->execute();
        $statement->close();

        return $done === false
            ? Result::databaseFailure('Could not follow the renamed tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class))
            : self::nothingToDo();
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function fetch(SqliteConnection $db, string $sql, array $bindings, string $label = ''): Result
    {
        $statement = $this->bound($db, $sql, $bindings);
        if ($statement instanceof Result) {
            return Result::databaseFailure($statement->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $statement->execute();
        if ($rows === false) {
            $statement->close();

            return Result::databaseFailure('Could not read for the renamed tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $statement->close();
        $read = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            $read[] = Cast::toStringKeyedArray($row);
        }

        return Result::successWithArray($read, LogText::name($label), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A prepared statement with its values bound, or the failure to prepare it.
     *
     * @param array<string, array{mixed, int}> $bindings
     * @return SqliteStatement|Result<null>
     */
    private function bound(SqliteConnection $db, string $sql, array $bindings): SqliteStatement|Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a statement for the renamed tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }

        return $statement;
    }

    /** @return Result<null> */
    private static function nothingToDo(): Result
    {
        return Result::success('Done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
