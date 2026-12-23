<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Naming\SubtitleDroppedProperty;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * Step 2 of Edit Subtitles as the view renders it: the selected subtitles grouped by file,
 * those no task processes with the reason, the line naming the tasks the Apply launches,
 * and the action's panel.
 *
 * The routing decides everything here, so step 2 never shows a change the Apply will not
 * make. A subtitle the user unchecked on the left stays in its group, unchecked,
 * and is in no route. Apply counts files: an external file each, and a video once
 * however many of its tracks change.
 *
 * @phpstan-type StepRow array{key: string, external: bool, name: string, number: string, included: bool, focused: bool, chips: list<array{text: string, kind: string}>, changed: bool|null, fingerprint: string}
 * @phpstan-type LabelFlag array{field: string, on: bool, changed: bool}
 * @phpstan-type NameRow array{key: string, videoName: string, external: bool, number: string, format: string, now: string, after: array{prefix: string, changed: string, suffix: string}, language: array{code: string, name: string, changed: bool}, flags: list<LabelFlag>, title: array{value: string, changed: bool}, note: string, modified: bool, taken: bool, conflict: string, keepBoth: string, selected: bool}
 * @phpstan-type NamePanel array{rows: list<NameRow>, languages: list<array{code: string, name: string, label: string}>, languageNames: array<string, string>, controls: array<string, string>, applies: string, hasExternal: bool, warnings: list<string>}
 * @phpstan-type StepView array{action: string, previewable: bool, status: string, groups: list<array{videoName: string, title: string, rows: list<StepRow>}>, refused: list<array{external: bool, label: string, reason: string}>, footerNote: string, footerWarnings: list<string>, stagedNoun: string, stagedReplaces: bool, stagedWaits: int, stagedAtOnce: int, applyCount: int, applyLabel: string, panel: NamePanel|null, actionPanel: array<string, mixed>|null}
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int, text?: string}|null}
 */
final readonly class SubtitleStepPresenter
{
    public function __construct(
        private LanguageUtils $languageUtils,
        private LanguageCatalog $languageCatalog,
    ) {}

    /**
     * @param list<string> $keys every subtitle step 2 lists, in the tree's order
     * @param list<string> $excluded the subtitles unchecked on the left
     * @param list<string> $selected the rows selected in the panel's table
     * @param array<string, SubtitleNameChange> $nameChanges each subtitle's name change
     * @param array<string, mixed>|null $panel the panel of an action other than Name and language
     * @param array<string, RowResult> $results what a preview found for a subtitle, shown on its row
     * @param string $focus the subtitle the panel previews
     * @param array<string, string> $previewRefused sources a preview found the task would refuse
     * @param string $stagedNoun what the Apply leaves in Staged Files, from `StagedOutputNote::noun()`
     * @param array{waits: int, atOnce: int} $stagedLabels how many videos of a Label change wait and
     *     how many are written at once, from `StagedOutputNote::labelCounts()`
     * @param bool $replacesStaged whether the Apply runs a task again for an output waiting in
     *     Staged Files, whose new output takes the old one's place there and replaces no original
     * @return StepView
     */
    public function present(
        SubtitleApplyAction  $action,
        SubtitleApplyRouting $routing,
        SubtitleInventory    $inventory,
        array                $keys,
        array                $excluded,
        array                $selected,
        array                $nameChanges,
        ?array               $panel = null,
        array                $results = [],
        string               $focus = '',
        array                $previewRefused = [],
        string               $stagedNoun = '',
        bool                 $replacesStaged = false,
        array                $stagedLabels = ['waits' => 0, 'atOnce' => 0],
    ): array {
        $videos = [];
        foreach ($inventory->videos as $video) {
            $videos[$video->videoId] = $video;
        }
        $refusedReasons = [];
        foreach ($routing->refused as $refusal) {
            $refusedReasons[$refusal['key']] = $refusal['reason'];
        }
        if ($action === SubtitleApplyAction::Fix) {
            foreach ($previewRefused as $key => $reason) {
                $refusedReasons[$key] = $reason;
            }
        }
        $excludedSet = array_fill_keys($excluded, true);

        $groups = [];
        $refused = [];
        $sourceCount = 0;
        $fileIds = [];
        $withoutCues = 0;
        foreach ($keys as $key) {
            $source = $inventory->find($key);
            $video = $source === null ? null : ($videos[$source->videoId] ?? null);
            if ($source === null || $video === null) {
                $refused[] = ['external' => str_starts_with($key, 'external:'), 'label' => self::keyLabel($key), 'reason' => $refusedReasons[$key] ?? 'This subtitle is no longer listed for its video.'];
                continue;
            }
            $sourceCount++;
            $fileIds[$source->videoId] = true;
            // A subtitle with no cue left is refused, and keeps its row, so the person can open it and bring a cue back.
            $emptied = ($refusedReasons[$key] ?? '') === SubtitleApplyRouter::REASON_NO_CUE_LEFT && isset($results[$key]);
            $withoutCues += $emptied ? 1 : 0;
            if (isset($refusedReasons[$key]) && !$emptied) {
                $refused[] = ['external' => $source->isExternal(), 'label' => LogText::name(self::codeOf($video)) . ', ' . $this->label($source), 'reason' => $refusedReasons[$key]];
                continue;
            }
            $groups[$source->videoId] ??= ['videoName' => self::codeOf($video), 'title' => self::titleOf($video), 'rows' => []];
            $outcome = $routing->outcomes[$key] ?? null;
            $result = $results[$key] ?? null;
            $groups[$source->videoId]['rows'][] = [
                'key' => $key,
                'external' => $source->isExternal(),
                'name' => $this->rowName($source),
                'number' => $source->isExternal() || $source->streamOrder === null ? '' : (string) $source->streamOrder,
                'included' => !isset($excludedSet[$key]),
                'focused' => $key === $focus,
                'chips' => match (true) {
                    $result !== null => $result['chips'],
                    $outcome !== null && $outcome->taken => [['text' => 'Name taken', 'kind' => 'warn']],
                    default => [],
                },
                'changed' => $result['changed'] ?? null,
                'fingerprint' => $result === null || $result['fingerprint'] === null ? '' : (string) Json::encodeValue($result['fingerprint']),
            ];
        }

        // Basic Sync with no offset and no speed, or with values out of range, changes nothing, and
        // so does Sync to Audio on one subtitle its check refused or found in sync. A panel names
        // its own footer note for that in `idleNote`.
        $syncIdle = $action === SubtitleApplyAction::Sync && ($panel['noChange'] ?? false) === true;
        $applyCount = $syncIdle ? 0 : array_sum(array_map(
            static fn(SubtitleApplyRoute $route): int => $action === SubtitleApplyAction::Fix && $previewRefused !== []
                ? self::eligibleTargetCount($route, $inventory, $refusedReasons)
                : $route->targetCount,
            $routing->routes,
        ));

        $namePanel = $action === SubtitleApplyAction::Name
            ? $this->namePanel($routing, $inventory, $videos, $keys, $excludedSet, $selected, $nameChanges)
            : null;

        return [
            'action' => $action->value,
            'previewable' => in_array($action, [SubtitleApplyAction::Clean, SubtitleApplyAction::Fix, SubtitleApplyAction::Sync, SubtitleApplyAction::Convert, SubtitleApplyAction::Cover], true),
            // Edit previews nothing, and its rows open each file's cues as a preview's rows do.
            'pickable' => in_array($action, [SubtitleApplyAction::Clean, SubtitleApplyAction::Fix, SubtitleApplyAction::Edit, SubtitleApplyAction::Sync, SubtitleApplyAction::Convert, SubtitleApplyAction::Cover], true),
            'status' => self::status($sourceCount, count($fileIds), count($refused)),
            'groups' => array_values($groups),
            'refused' => $refused,
            'footerNote' => match (true) {
                $syncIdle && $routing->routes !== [] => is_string($panel['idleNote'] ?? null) ? $panel['idleNote'] : 'Nothing changes. Set an offset or a speed.',
                $action === SubtitleApplyAction::Edit && $applyCount === 0 && $withoutCues > 0 => 'Nothing is saved.',
                $action === SubtitleApplyAction::Edit && $applyCount === 0 && $routing->unchanged !== [] => 'Nothing changes. Edit a cue first.',
                default => self::footerNote($action, $routing->routes, $inventory, $refusedReasons, $previewRefused !== [])
                    . ($applyCount === 0 || $replacesStaged ? '' : self::originalsNote($action, $routing->routes, $panel)),
            },
            'footerWarnings' => $withoutCues === 0 ? $namePanel['warnings'] ?? [] : [self::withoutCuesWarning($withoutCues)],
            'stagedNoun' => $applyCount === 0 ? '' : $stagedNoun,
            'stagedReplaces' => $replacesStaged,
            'stagedWaits' => $applyCount === 0 ? 0 : $stagedLabels['waits'],
            'stagedAtOnce' => $applyCount === 0 ? 0 : $stagedLabels['atOnce'],
            'applyCount' => $applyCount,
            'applyLabel' => self::applyLabel($action, $action === SubtitleApplyAction::Trash ? self::routedSources($routing) : $applyCount),
            'panel' => $namePanel,
            'actionPanel' => $action === SubtitleApplyAction::Name ? null : $panel,
        ];
    }

    /** Why a subtitle whose cues a person took away is not saved, and what the person can do. */
    private static function withoutCuesWarning(int $subtitles): string
    {
        return CountFormatter::withNoun($subtitles, 'subtitle has', 'subtitles have')
            . ' no cue with text left, so Tabularr does not save ' . ($subtitles === 1 ? 'it' : 'them')
            . '. Bring a cue back, or remove the whole subtitle with ' . NameMark::OPEN . 'Move to Trash' . NameMark::CLOSE . '.';
    }

    /**
     * The Label table and the values its bulk controls show.
     *
     * Each row shows the subtitle after the change, with every changed value marked, so a
     * row's own controls set that row. The warnings name what a change sets that a subtitle
     * cannot hold.
     *
     * @param array<int, VideoSubtitles> $videos
     * @param list<string> $keys
     * @param array<string, true> $excluded
     * @param list<string> $selected
     * @param array<string, SubtitleNameChange> $nameChanges
     * @return NamePanel
     */
    private function namePanel(
        SubtitleApplyRouting $routing,
        SubtitleInventory    $inventory,
        array                $videos,
        array                $keys,
        array                $excluded,
        array                $selected,
        array                $nameChanges,
    ): array {
        $selectedSet = array_fill_keys($selected, true);
        $rows = [];
        /** @var array<string, int> $dropped */
        $dropped = [];
        foreach ($keys as $key) {
            $outcome = $routing->outcomes[$key] ?? null;
            $source = $inventory->find($key);
            if ($outcome === null || $source === null || isset($excluded[$key])) {
                continue;
            }
            $video = $videos[$source->videoId] ?? null;
            $now = $outcome->now;
            $after = $outcome->after;
            $rows[] = [
                'key' => $key,
                'videoName' => $video === null ? '' : self::codeOf($video),
                'external' => $outcome->isExternal(),
                'number' => $source->isExternal() || $source->streamOrder === null ? '' : (string) $source->streamOrder,
                'format' => $source->format->label(),
                'now' => $outcome->nameNow,
                'after' => self::highlight($outcome->nameNow, $outcome->nameAfter),
                'language' => [
                    'code' => $after->languageCode,
                    'name' => $after->languageCode === '' ? '' : $this->languageUtils->displayName($after->languageCode),
                    'changed' => $after->languageCode !== $now->languageCode,
                ],
                'flags' => [
                    ['field' => 'forced', 'on' => $after->forced, 'changed' => $after->forced !== $now->forced],
                    ['field' => 'default', 'on' => $after->default, 'changed' => $after->default !== $now->default],
                    ['field' => 'sdh', 'on' => $after->hearingImpairedFlag, 'changed' => $after->hearingImpairedFlag !== $now->hearingImpairedFlag],
                    ['field' => 'commentary', 'on' => $after->commentary, 'changed' => $after->commentary !== $now->commentary],
                    ['field' => 'ad', 'on' => $after->visualImpaired, 'changed' => $after->visualImpaired !== $now->visualImpaired],
                    ['field' => 'original', 'on' => $after->original, 'changed' => $after->original !== $now->original],
                ],
                'title' => ['value' => $after->title, 'changed' => $after->title !== $now->title],
                'note' => $this->trackNote($source, $outcome),
                'modified' => $outcome->modified,
                'taken' => $outcome->taken,
                'conflict' => $outcome->change->onConflict->value,
                'keepBoth' => $outcome->keepBothName === '' ? '' : self::highlight($outcome->nameAfter, $outcome->keepBothName)['changed'],
                'selected' => isset($selectedSet[$key]),
            ];
            foreach ($outcome->dropped as $property) {
                $group = ($outcome->isExternal() ? 'file' : 'mp4') . ':' . $property->value;
                $dropped[$group] = ($dropped[$group] ?? 0) + 1;
            }
        }

        $targets = array_values(array_filter($rows, static fn(array $row): bool => $row['selected']));
        $targets = $targets === [] ? $rows : $targets;
        $changes = array_map(static fn(array $row): SubtitleNameChange => $nameChanges[$row['key']] ?? new SubtitleNameChange(), $targets);
        $values = array_map(static fn(SubtitleNameChange $change): array => $change->toArray(), $changes);
        $controls = [];
        foreach (['language', 'role', ...SubtitleNameChange::FLAGS, 'file_name'] as $field) {
            $controls[$field] = self::common(array_map(static fn(array $value): string => (string) $value[$field], $values));
        }
        $languages = $this->languages();

        return [
            'rows' => $rows,
            'languages' => $languages,
            'languageNames' => array_column($languages, 'name', 'code'),
            'controls' => $controls,
            'applies' => count($targets) === count($rows)
                ? 'Applies to all ' . count($rows)
                : 'Applies to ' . count($targets) . ' selected',
            'hasExternal' => array_filter($rows, static fn(array $row): bool => $row['external']) !== [],
            'warnings' => self::droppedWarnings($dropped),
        ];
    }

    /**
     * One sentence per kind of subtitle that cannot hold what a change sets, with how many
     * subtitles each property affects, as "File names can't hold AD (2) or original (1), so
     * they are left out."
     *
     * @param array<string, int> $dropped counts keyed by `file:<property>` or `mp4:<property>`
     * @return list<string>
     */
    private static function droppedWarnings(array $dropped): array
    {
        $byKind = [];
        foreach ($dropped as $group => $count) {
            [$kind, $value] = explode(':', $group, 2);
            $byKind[$kind][] = SubtitleDroppedProperty::from($value)->label() . ' (' . $count . ')';
        }
        $warnings = [];
        foreach (['file' => 'File names', 'mp4' => 'MP4 tracks'] as $kind => $holder) {
            $parts = $byKind[$kind] ?? [];
            if ($parts !== []) {
                $warnings[] = $holder . ' can\'t hold ' . ListWords::joined($parts, 'or') . ', so ' . (count($parts) === 1 ? 'it is' : 'they are') . ' left out.';
            }
        }

        return $warnings;
    }

    /** What happens to the video when an embedded track changes, or why nothing does. */
    private function trackNote(SubtitleSource $source, SubtitleNameOutcome $outcome): string
    {
        if ($outcome->isExternal() || !$outcome->modified) {
            return '';
        }
        $flagOnly = $outcome->now->hearingImpaired === $outcome->after->hearingImpaired
            && $outcome->now->hearingImpairedFlag !== $outcome->after->hearingImpairedFlag;
        $lead = strtolower(FileExtension::of($source->path)) === 'mkv'
            ? 'Written into the video\'s header. The video is not re-encoded.'
            : 'The video is copied with the new properties, and the old video moves to the trash. It is not re-encoded.';

        return $flagOnly ? 'Sets the SDH flag its title already names. ' . $lead : $lead;
    }

    /**
     * The base languages by name, because a subtitle file name carries an ISO 639-1 code, each with
     * the label the language list writes, as the Edit Tracks picker writes it.
     *
     * @return list<array{code: string, name: string, label: string}>
     */
    private function languages(): array
    {
        return array_map(
            static fn(CatalogEntry $entry): array => ['code' => $entry->value, 'name' => $entry->label, 'label' => LanguageCatalog::pickerLabel($entry->value, $entry->label)],
            $this->languageCatalog->baseLanguagesByName(),
        );
    }

    /** The name a row shows: an external file's name after its video's stem, or a track's title. */
    private function rowName(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->nameSuffix !== '' ? $source->nameSuffix : $source->fileName;
        }
        if ($source->title !== '') {
            return $source->title;
        }

        return $source->languageName($this->languageUtils) ?: 'No title';
    }

    /** What a list of every subtitle calls this one, a track with its number. */
    public function label(SubtitleSource $source): string
    {
        return $source->isExternal() ? $this->rowName($source) : $this->rowName($source) . ' #' . ($source->streamOrder ?? '?');
    }

    /**
     * The name after a rename, split around the part that changed, so the view can mark it.
     *
     * @return array{prefix: string, changed: string, suffix: string}
     */
    public static function highlight(string $before, string $after): array
    {
        $beforeLength = strlen($before);
        $afterLength = strlen($after);
        $limit = min($beforeLength, $afterLength);
        $suffix = 0;
        while ($suffix < $limit && $before[$beforeLength - 1 - $suffix] === $after[$afterLength - 1 - $suffix]) {
            $suffix++;
        }
        $prefix = 0;
        while ($prefix < $limit - $suffix && $before[$prefix] === $after[$prefix]) {
            $prefix++;
        }
        if ($prefix === $afterLength - $suffix) {
            return ['prefix' => $after, 'changed' => '', 'suffix' => ''];
        }

        // The marked part starts and ends on a dot, so a new `.sdh` is marked whole rather
        // than as the letters that happen to differ.
        if ($prefix < $afterLength && $after[$prefix] !== '.') {
            $dot = strrpos(substr($after, 0, $prefix), '.');
            $prefix = $dot === false ? 0 : $dot;
        }
        if ($suffix > 0 && $after[$afterLength - $suffix] !== '.') {
            $dot = strpos($after, '.', $afterLength - $suffix);
            $suffix = $dot === false ? 0 : $afterLength - $dot;
        }
        $suffix = min($suffix, $afterLength - $prefix);

        return [
            'prefix' => substr($after, 0, $prefix),
            'changed' => substr($after, $prefix, strlen($after) - $prefix - $suffix),
            'suffix' => substr($after, strlen($after) - $suffix),
        ];
    }

    /**
     * The Apply button's name. Name and language applies several changes, and every other
     * action names itself, as in "Clean 3 files". Each counts files, except Move
     * to Trash, which names the subtitles it destroys, as "Trash 3 subtitles".
     */
    private static function applyLabel(SubtitleApplyAction $action, int $count): string
    {
        [$verb, $lead, $one, $many] = match ($action) {
            SubtitleApplyAction::Clean => ['Clean', 'Clean ', 'file', 'files'],
            SubtitleApplyAction::Fix => ['Fix', 'Fix ', 'file', 'files'],
            SubtitleApplyAction::Edit => ['Save', 'Save ', 'file', 'files'],
            SubtitleApplyAction::Sync => ['Sync', 'Sync ', 'file', 'files'],
            SubtitleApplyAction::Convert => ['Convert', 'Convert ', 'file', 'files'],
            SubtitleApplyAction::Cover => ['Cover', 'Cover ', 'file', 'files'],
            SubtitleApplyAction::Extract => ['Extract', 'Extract from ', 'file', 'files'],
            SubtitleApplyAction::Embed => ['Embed', 'Embed in ', 'file', 'files'],
            SubtitleApplyAction::Trash => ['Move to Trash', 'Trash ', 'subtitle', 'subtitles'],
            default => ['Apply', 'Apply to ', 'file', 'files'],
        };

        return $count === 0 ? $verb : $lead . CountFormatter::withNoun($count, $one, $many);
    }

    /** How many subtitles the routes carry. */
    private static function routedSources(SubtitleApplyRouting $routing): int
    {
        return array_sum(array_map(static fn(SubtitleApplyRoute $route): int => count($route->sourceKeys), $routing->routes));
    }

    /**
     * @param list<SubtitleApplyRoute> $routes
     * @param array<string, string> $refusedReasons
     */
    private static function footerNote(SubtitleApplyAction $action, array $routes, SubtitleInventory $inventory, array $refusedReasons, bool $countPreviewRefusals): string
    {
        $parts = [];
        foreach ($routes as $route) {
            $count = $action === SubtitleApplyAction::Fix && $countPreviewRefusals
                ? self::eligibleTargetCount($route, $inventory, $refusedReasons)
                : $route->targetCount;
            if ($count > 0) {
                $parts[] = $route->taskLabel . ' on ' . ($route->targetsVideos()
                    ? CountFormatter::withNoun($count, 'video', 'videos')
                    : CountFormatter::withNoun($count, 'file', 'files'));
            }
        }
        if ($parts === []) {
            return $action === SubtitleApplyAction::Name
                ? 'Nothing changes. Change a language, a flag, a title, or the file name.'
                : 'Nothing can be ' . $action->pastParticiple() . '. Check a subtitle on the left.';
        }

        $many = match (count($parts)) {
            1       => '',
            2       => 'two tasks: ',
            3       => 'three tasks: ',
            default => CountFormatter::format(count($parts)) . ' tasks: ',
        };

        return 'Runs ' . $many . ListWords::joined($parts) . '.';
    }

    /**
     * Where the files the Apply rewrites end up, led by a space, or an empty string. Label,
     * Extract, Embed, and Move to Trash say it beside each subtitle instead.
     *
     * @param list<SubtitleApplyRoute> $routes
     * @param array<string, mixed>|null $panel
     */
    private static function originalsNote(SubtitleApplyAction $action, array $routes, ?array $panel): string
    {
        if (!in_array($action, [SubtitleApplyAction::Clean, SubtitleApplyAction::Fix, SubtitleApplyAction::Edit, SubtitleApplyAction::Sync, SubtitleApplyAction::Convert, SubtitleApplyAction::Cover], true)) {
            return '';
        }
        // An edit of a track of a copy that waits in Staged Files writes a new copy in its place and keeps nothing in the trash.
        if ($routes !== [] && array_all($routes, static fn(SubtitleApplyRoute $route): bool => $route->sourceKeys !== []
            && array_all($route->sourceKeys, static fn(string $key): bool => str_starts_with($key, WaitingVideoTrack::KEY_PREFIX)))) {
            return ' The edited copy takes the place of the copy that waits to be accepted, and the video in the library stays as it is.';
        }
        $values = [];
        $options = is_array($panel['options'] ?? null) ? $panel['options'] : [];
        foreach (is_array($options['values'] ?? null) ? $options['values'] : [] as $key => $value) {
            $values[(string) $key] = $value;
        }
        $keepsFiles = match ($action) {
            SubtitleApplyAction::Convert => Cast::toBool($values['keep_original'] ?? ConvertSubtitles::DEFAULT_KEEP_ORIGINAL, ConvertSubtitles::DEFAULT_KEEP_ORIGINAL),
            SubtitleApplyAction::Cover => CoverTaskOptions::keepOriginal($values),
            default => false,
        } && array_any($routes, static fn(SubtitleApplyRoute $route): bool => !$route->targetsVideos());
        $videos = array_any($routes, static fn(SubtitleApplyRoute $route): bool => $route->targetsVideos());

        return match (true) {
            $keepsFiles && !$videos => ' Each original stays beside the new file.',
            $keepsFiles => ' Each original subtitle file stays, and each original video is kept in the trash once it is replaced.',
            default => ' Each original is kept in the trash once it is replaced.',
        };
    }

    /** @param array<string, string> $refusedReasons */
    private static function eligibleTargetCount(SubtitleApplyRoute $route, SubtitleInventory $inventory, array $refusedReasons): int
    {
        $targets = [];
        foreach ($route->sourceKeys as $key) {
            if (isset($refusedReasons[$key])) {
                continue;
            }
            $source = $inventory->find($key);
            if ($source !== null) {
                $targets[$route->kind->value === 'external' ? $key : (string) $source->videoId] = true;
            }
        }

        return count($targets);
    }

    private static function status(int $subtitles, int $files, int $refused): string
    {
        $lead = CountFormatter::withNoun($subtitles, 'subtitle', 'subtitles') . ' in ' . CountFormatter::withNoun($files, 'file', 'files');

        return $refused === 0 ? $lead : $lead . ', and ' . $refused . ' can\'t be processed';
    }

    /**
     * The one value every item holds, or `mixed` when they differ.
     *
     * @param list<string> $values
     */
    private static function common(array $values): string
    {
        $unique = array_values(array_unique($values));

        return count($unique) === 1 ? $unique[0] : 'mixed';
    }

    /** The short name a row gives its video: the episode code, else the title's name, else the file's stem. */
    public static function codeOf(VideoSubtitles $video): string
    {
        return match (true) {
            $video->episodeCode() !== '' => $video->episodeCode(),
            $video->titleName !== '' => $video->titleName,
            default => pathinfo($video->fileName(), PATHINFO_FILENAME),
        };
    }

    public static function titleOf(VideoSubtitles $video): string
    {
        return $video->episodeCode() === '' ? '' : $video->entryTitle;
    }

    /** What a sentence calls a subtitle no video lists anymore. */
    public static function nameOfKey(string $key): string
    {
        return str_starts_with($key, 'external:') ? self::keyLabel($key) : 'The subtitle track';
    }

    private static function keyLabel(string $key): string
    {
        $parts = explode(':', $key, 3);

        return $parts[0] === 'external' ? basename($parts[2] ?? $key) : 'Track';
    }

}
