<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;
use App\Config\Model\SonarrSeriesType;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\RenameEditList;
use App\Library\Rename\RenameRules;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\TemplateContext;
use App\MediaManager\FileRecords\RenamedFilePlace;

/**
 * Plan for the Rename Files task, in four modes:
 *
 *  - `explicit`, where each entry carries a `new_name` as a bare basename, and a single
 *    rename is one entry.
 *  - `rules`, where the plan carries a {@see RenameRules} set and the worker recomputes each
 *    name authoritatively through RenameRuleEngine against the current on-disk name. The JS
 *    preview is advisory. Each entry's `number_index` drives sequential numbering, and an
 *    entry without one takes its position in plan order.
 *  - `template`, where the plan carries a filename template string rendered through
 *    FilenameTemplateEngine against a TemplateContextLoader batch. Optional rules are the
 *    Then-row cleanup applied after the stem is built. A plan of the Naming Formats carries
 *    `naming_formats` in place of the one template: a template and its format's name for each
 *    {@see NamingFormat} that names a file, keyed by its value. Each entry then carries the
 *    `series_type` Sonarr gives the file's series, which decides an episode's format, and a file
 *    that is neither an episode nor a movie keeps its name.
 *
 *  - `edit`, where a required non-empty {@see RenameEditList} replays on the current name.
 *    Rules, templates and per-entry names do not apply in this mode.
 *
 * An explicit plan with `undo_of` set renames a job's files back, one entry per recorded
 * move. Its entries name the paths the rename gave the files, and a file found anywhere
 * else is skipped. An undo entry's `sidecars` list names the sidecars that go back with it, and
 * its `new_folder` the folder the file goes back to. An undo's `made_folders` names the folders the
 * undone run made, and the undo removes a folder a file leaves empty only when it is one of them, or
 * any such folder when the plan names none. An undo with `keeps_episodes` set undoes names that were
 * made from the episode Sonarr has each file on. An undo with `renumbers` set gives files
 * other episode numbers, and `put_watch_history_back` has their watch history follow them.
 *
 * With `rename_sidecars` set, the worker renames each video's sidecars with it, except the
 * files the plan's entries and `held_paths` name, which keep their own names.
 */
final readonly class RenamePlan implements PlanInterface
{
    public const string MODE_EXPLICIT = 'explicit';
    public const string MODE_RULES = 'rules';
    public const string MODE_TEMPLATE = 'template';
    public const string MODE_EDIT = 'edit';

    /** @param list<RenameEntry> $entries */
    private function __construct(
        public string       $mode,
        public bool         $askConnections,
        private array       $entries,
        public RenameEditList $edits,
        public ?RenameRules $rules = null,
        public string       $template = '',
        public bool         $numberConflicts = false,
        public bool         $preserveSubtitleTags = true,
        public int          $undoOf = 0,
        public bool         $renameSidecars = false,
        /** @var list<string> */
        public array        $heldPaths = [],
        public bool         $renumbers = false,
        public bool         $putWatchHistoryBack = false,
        /** @var array<string, array{template: string, label: string}> The template of each Naming Format that names a file, by its value. */
        public array        $namingFormats = [],
        /** @var list<string>|null The folders the undone run made, which alone the undo removes when it leaves them empty, or null when the run did not say, whose undo removes any folder it leaves empty. */
        public ?array       $madeFolders = null,
        public bool         $keepsEpisodes = false,
    ) {}

    /**
     * Which episode Sonarr has a file on once it has its new name: the one it had, for a name that a template
     * made from it and for the undo of such a name, and the one the name numbers for any other.
     */
    public function placeOfRenamedFiles(): RenamedFilePlace
    {
        return $this->mode === self::MODE_TEMPLATE || $this->keepsEpisodes ? RenamedFilePlace::Held : RenamedFilePlace::Named;
    }

    /**
     * The template the entry's file is named with and the name of the Naming Format it came from,
     * or null when no Naming Format names the kind of file its context says it is. An episode takes
     * the format of its series' type, by Sonarr's own rule for a special and for an anime episode
     * without an absolute number. A plan of one template names every file with it, and its label
     * is ''.
     *
     * @return array{template: string, label: string}|null
     */
    public function templateFor(RenameEntry $entry, TemplateContext $context): ?array
    {
        if ($this->namingFormats === []) {
            return ['template' => $this->template, 'label' => ''];
        }
        $format = match ($context->scope) {
            MediaKind::Series => $entry->seriesType->episodeFormat($context->intOrNull('season'), $context->hasValue(FilenameTemplateEngine::ABSOLUTE_NUMBERS_KEY)),
            MediaKind::Movie  => NamingFormat::StandardMovie,
            default           => null,
        };

        return $format === null ? null : ($this->namingFormats[$format->value] ?? null);
    }

    /**
     * Every template of the plan as one text, whose parts are the parts of them all, so the
     * fields a run reads and the MediaInfo it waits for cover each.
     */
    public function templatesText(): string
    {
        return $this->namingFormats === []
            ? $this->template
            : implode(' ', array_column($this->namingFormats, 'template'));
    }

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $mode = trim(Cast::toString($raw['mode'] ?? ''));
        if (!in_array($mode, [self::MODE_EXPLICIT, self::MODE_RULES, self::MODE_TEMPLATE, self::MODE_EDIT], true)) {
            return Result::invalidArgumentFailure('mode must be "explicit", "rules", "template", or "edit".', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        if ($mode !== self::MODE_EDIT && array_key_exists('edits', $raw)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Direct edits apply only in *Edit* mode.'), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($mode === self::MODE_EDIT && (array_key_exists('rules', $raw) || array_key_exists('template', $raw))) {
            return Result::invalidArgumentFailure('Edit mode does not accept rules or a template.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $versionResult = PlanValidation::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return Result::invalidArgumentFailure($versionResult->getMessage(), LogLevel::Notice);
        }

        $entriesResult = PlanValidation::requireEntries($raw);
        if ($entriesResult->isFailure()) {
            return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
        }

        $rules = null;
        $template = '';
        if ($mode === self::MODE_RULES) {
            $rulesRaw = $raw['rules'] ?? null;
            if (!is_array($rulesRaw)) {
                return Result::invalidArgumentFailure('rules mode requires a "rules" object.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<string, mixed> $rulesRaw */
            $rules = RenameRules::fromArray($rulesRaw);
        }
        $namingFormats = [];
        if ($mode === self::MODE_TEMPLATE) {
            $template = trim(Cast::toString($raw['template'] ?? ''));
            $namingFormats = self::parseNamingFormats($raw['naming_formats'] ?? null);
            if ($template === '' && $namingFormats === []) {
                return Result::invalidArgumentFailure('template mode requires a template string.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $rulesRaw = $raw['rules'] ?? null;
            if (is_array($rulesRaw)) {
                /** @var array<string, mixed> $rulesRaw */
                $rules = RenameRules::fromArray($rulesRaw);
            }
        }

        $editsRaw = $raw['edits'] ?? null;
        if ($editsRaw !== null && !is_array($editsRaw)) {
            return Result::invalidArgumentFailure('edits must be an object.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $editsResult = $editsRaw === null
            ? Result::successWithObject(RenameEditList::empty(), 'No edits.', LogLevel::Debug)
            : RenameEditList::fromArray($editsRaw);
        if ($editsResult->isFailure()) {
            return Result::invalidArgumentFailure($editsResult->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        if ($mode === self::MODE_EDIT && $editsResult->getValue()->isEmpty()) {
            return Result::invalidArgumentFailure('Edit mode requires at least one direct edit.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $undoes = $mode === self::MODE_EXPLICIT && Cast::toInt($raw['undo_of'] ?? 0) > 0;
        $entries = [];
        foreach ($entriesResult->getValue() as $index => $rawEntry) {
            $baseResult = PlanValidation::parseBaseEntry($rawEntry);
            if ($baseResult->isFailure()) {
                return Result::invalidArgumentFailure($baseResult->getMessage(), LogLevel::Notice);
            }
            $base = $baseResult->getValue();

            if ($mode === self::MODE_EDIT && array_key_exists('new_name', $rawEntry)) {
                return Result::invalidArgumentFailure('Edit mode does not accept per-entry new_name.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $newName = null;
            if ($mode === self::MODE_EXPLICIT) {
                $newName = trim(Cast::toString($rawEntry['new_name'] ?? ''));
                if ($newName === '') {
                    return Result::invalidArgumentFailure('Every file needs a new name.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
                if (PathNormalizer::holdsASeparator($newName) || $newName === '.' || $newName === '..') {
                    return Result::invalidArgumentFailure('A new name cannot contain a folder separator.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
            }

            $sidecars = null;
            if ($mode === self::MODE_EXPLICIT && array_key_exists('sidecars', $rawEntry)) {
                $sidecarsResult = self::parseSidecars($rawEntry['sidecars'], $base->path);
                if ($sidecarsResult->isFailure()) {
                    return Result::invalidArgumentFailure($sidecarsResult->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
                $sidecars = $sidecarsResult->getValue();
            }

            $numberIndex = max(0, Cast::toInt($rawEntry['number_index'] ?? $index));
            $newFolder = $undoes ? trim(Cast::toString($rawEntry['new_folder'] ?? '')) : '';
            if ($newFolder !== '' && !self::sharesTitleFolder($newFolder, $base->path)) {
                return Result::invalidArgumentFailure('A file goes back to a folder of its own title only.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $entries[] = new RenameEntry($base->mediaFileId, $base->path, $newName, $numberIndex, $sidecars, $newFolder, $undoes ? array_map(static fn(mixed $place): string => Cast::toString($place), Cast::toStringKeyedArray($rawEntry['plexmatch'] ?? null)) : [], SonarrSeriesType::of($rawEntry['series_type'] ?? null) ?? SonarrSeriesType::Standard);
        }

        $heldRaw = $raw['held_paths'] ?? [];
        if (!is_array($heldRaw)) {
            return Result::invalidArgumentFailure('held_paths must be a list of paths.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $heldPaths = [];
        foreach ($heldRaw as $heldPath) {
            $heldPath = Cast::toString($heldPath);
            if (!PathNormalizer::isBlank($heldPath)) {
                $heldPaths[] = $heldPath;
            }
        }

        return Result::successWithObject(
            new self(
                $mode,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                $entries,
                $editsResult->getValue(),
                $rules,
                $template,
                $mode === self::MODE_EXPLICIT && Cast::toBool($raw['number_conflicts'] ?? false),
                Cast::toBool($raw['preserve_subtitle_tags'] ?? true),
                $mode === self::MODE_EXPLICIT ? max(0, Cast::toInt($raw['undo_of'] ?? 0)) : 0,
                Cast::toBool($raw['rename_sidecars'] ?? false),
                $heldPaths,
                $undoes && Cast::toBool($raw['renumbers'] ?? false),
                $undoes && Cast::toBool($raw['put_watch_history_back'] ?? false),
                $namingFormats,
                $undoes && is_array($raw['made_folders'] ?? null)
                    ? array_values(array_filter(array_map(static fn(mixed $folder): string => Cast::toString($folder), $raw['made_folders']), static fn(string $folder): bool => $folder !== ''))
                    : null,
                $undoes && Cast::toBool($raw['keeps_episodes'] ?? false),
            ),
            'Plan validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The Naming Formats a template plan carries, each a non-empty template and the format's name
     * by a {@see NamingFormat} value, leaving out any other entry.
     *
     * @return array<string, array{template: string, label: string}>
     */
    private static function parseNamingFormats(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $formats = [];
        foreach ($raw as $name => $format) {
            $template = is_array($format) ? trim(Cast::toString($format['template'] ?? '')) : '';
            if ($template !== '' && NamingFormat::tryFrom(Cast::toString($name)) !== null) {
                $formats[Cast::toString($name)] = ['template' => $template, 'label' => is_array($format) ? Cast::toString($format['label'] ?? '') : ''];
            }
        }

        return $formats;
    }

    /** Whether a folder is a plain path beside the file's own or above it, as a season folder and its title's are. */
    private static function sharesTitleFolder(string $folder, string $path): bool
    {
        $folder = PathNormalizer::normalize($folder);
        $own = dirname(PathNormalizer::normalize($path));

        return !str_contains('/' . $folder . '/', '/../') && !str_contains('/' . $folder . '/', '/./')
            && (dirname($folder) === dirname($own) || dirname($folder) === $own || $folder === dirname($own));
    }

    /**
     * An undo entry's sidecars, each a path in the entry's own folder, or in its `Subs`, and a bare new name.
     *
     * @return Result<list<array{path: string, new_name: string, subfolder: string}>>
     */
    private static function parseSidecars(mixed $raw, string $entryPath): Result
    {
        if (!is_array($raw)) {
            return Result::invalidArgumentFailure('sidecars must be a list.', LogLevel::Notice);
        }
        $sidecars = [];
        foreach ($raw as $item) {
            $path = is_array($item) ? Cast::toString($item['path'] ?? '') : '';
            $newName = is_array($item) ? trim(Cast::toString($item['new_name'] ?? '')) : '';
            $subfolder = is_array($item) ? trim(Cast::toString($item['subfolder'] ?? '')) : '';
            $folder = dirname($path);
            $inSubs = strtolower(basename($folder)) === SidecarFiles::SUBS && dirname($folder) === dirname($entryPath);
            if ($subfolder !== '' && strtolower($subfolder) !== SidecarFiles::SUBS) {
                return Result::invalidArgumentFailure('A sidecar goes back to its file\'s folder, or to the subtitle folder in it.', LogLevel::Notice);
            }
            if (PathNormalizer::isBlank($path) || ($folder !== dirname($entryPath) && !$inSubs)) {
                return Result::invalidArgumentFailure('Each sidecar must be a path in its file\'s folder.', LogLevel::Notice);
            }
            if ($newName === '' || PathNormalizer::holdsASeparator($newName) || $newName === '.' || $newName === '..') {
                return Result::invalidArgumentFailure('A sidecar\'s new name cannot contain a folder separator.', LogLevel::Notice);
            }
            $sidecars[] = ['path' => $path, 'new_name' => $newName, 'subfolder' => $subfolder];
        }

        return Result::successWithArray($sidecars, 'Sidecars parsed.', LogLevel::Debug);
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(RenameEntry $e): string => $e->path, $this->entries);
    }

    /** @return list<RenameEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
