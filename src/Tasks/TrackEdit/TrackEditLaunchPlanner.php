<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\FileSearch;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\FastReadFacts;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPresetSkip;
use App\Tasks\Plans\TrackEditRepeatCheck;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;

/**
 * Launch-time compiler for preset-only Edit Tracks jobs. It is the only service allowed to
 * turn stored recipes into an executable plan.
 *
 * A file a preset skips, because no track of a kind matches Tracks to Keep while If None Match is
 * Skip the File or because the edit would leave an MP4 without a Default track, stays in the plan
 * with the reason under `preset_skip`, so the run lists it as skipped and writes nothing to it, and
 * it is returned beside the plan with its reason too. A file Tracks to Keep leaves as it is,
 * because its title has no original language on record, is returned beside the plan as well.
 *
 * Each file is planned from its MediaInfo as the index holds it, which is read again first when the
 * file's size or modification time differs from the stored row, because another app can replace a
 * file just before it calls a trigger, as Sonarr does at an upgrade. A named file in a library that
 * no scan has found yet is added to the index first through {@see LiveFileRegistrar}, as the run's
 * own file scan adds it, because Sonarr and Radarr name a file the moment they import it, often at
 * a new path when the quality in its name changes at an upgrade.
 *
 * A stored row that is a fast read can hide a value a recipe reads, as a DTS-HD Master Audio track a
 * fast read stores as plain DTS, which {@see TrackEditMediaInfoNeed} names. A launch whose run would
 * read such a file's Detailed MediaInfo itself, as a trigger's does, reads it here first, so the
 * plan is made from it. Any other plan made from such a row carries `fast_read`, and the run never
 * applies it, because it can name the wrong track.
 *
 * A launch of a schedule or a trigger runs again over the same files, so {@see TrackEditRepeatGuard}
 * looks one run ahead at each file it would change. A later launch of the same presets that finds a
 * file whose tracks they left while a second run would change them again keeps the file in the plan
 * with the names of its presets under `unsettled_presets`, and Edit Tracks skips it with a reason
 * that names them. A file such presets change once carries their key under `repeat_check`, so the
 * worker asks the guard again just before it edits the file, because a second launch a moment
 * after the first is planned before the first run leaves the file.
 */
final class TrackEditLaunchPlanner
{
    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly MediaInfoService $mediainfoService,
        private readonly LiveFileRegistrar $liveFileRegistrar,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly FileSearch $fileSearch,
        private readonly TrackSnapshotService $snapshotService,
        private readonly TrackRecipeV2Parser $recipeParser,
        private readonly TrackRecipeV2Compiler $recipeCompiler,
        private readonly LanguageUtils $languageUtils,
        private readonly TrackEditRepeatGuard $repeatGuard,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly TrackEditConversion $conversion,
    ) {}

    /**
     * @param list<TaskPreset> $presets
     * @param list<int> $mediaFileIds
     * @param list<string> $targetPaths
     * @param bool $repeats Whether a schedule or a trigger starts the launch, which runs again over
     *     the same files, so a file whose presets never settle is changed once and skipped after.
     * @param bool $walksFolders Whether the launch reads its named folders from the disk, as File List
     *     Source decides for a run, so a video in them that no scan has found is added and planned.
     * @param bool $readsDetailedFirst Whether the run reads a waiting file's Detailed MediaInfo
     *     itself, as {@see \App\Tasks\Batch\DetailedMediaInfoCheck::readsTheFileItself()} says,
     *     so the launch reads it before it plans the file.
     * @param array<array-key, mixed> $runOptions The run's options, which {@see TrackEditConversion}
     *     reads the conversion to MKV from. A video the run converts is planned as the MKV it becomes.
     * @return Result<TrackEditLaunchCompilation>
     */
    public function compile(array $presets, array $mediaFileIds, array $targetPaths = [], bool $repeats = false, bool $walksFolders = false, bool $readsDetailedFirst = false, array $runOptions = []): Result
    {
        $recipes = $this->parseRecipes($presets);
        if ($recipes->isFailure()) {
            return $recipes;
        }
        $recipes->log($this->resultHandler, __METHOD__);
        $sources = [];
        $seen = [];
        foreach ($mediaFileIds as $mediaFileId) {
            // A file the database did not answer about stops the launch, because skipping it
            // would say it is no longer live.
            $read = $this->mediaFileRepository->findFileById($mediaFileId);
            if ($read->isFailure()) {
                return $read;
            }
            $file = $read->getValue();
            if ($file === null || $file->deletedAt !== null) {
                $this->skip(sprintf('Media file %d is no longer live.', $mediaFileId));
                continue;
            }
            $source = $this->source($file->id, $file->filePath, $file->originalLanguage, $readsDetailedFirst)
                ->log($this->resultHandler, __METHOD__);
            if ($source->isFailure()) {
                $this->skip($source->getMessage());
                continue;
            }
            $sources[] = $source->getValue();
            $seen[PathNormalizer::onDiskKey($file->filePath)] = true;
        }
        // A named path is read at the spelling a scan stores, with `.`, `..`, and doubled slashes
        // read out of it and a space at the end of its last name kept, so it finds the row a scan made and a path that leaves every library
        // through `..` is outside them, as the launch's own library check reads it.
        $namedPaths = [];
        foreach ($targetPaths as $path) {
            $spelled = PathNormalizer::collapseTraversal(PathNormalizer::asGiven($path));
            if ($spelled !== '') {
                $namedPaths[] = $spelled;
            }
        }
        $directoryTargets = array_values(array_unique(array_filter($namedPaths, static fn(string $path): bool => is_dir($path))));
        if ($directoryTargets !== []) {
            $withinCeiling = $this->refuseOversizedDirectoryScope($directoryTargets);
            if ($withinCeiling->isFailure()) {
                return $withinCeiling;
            }
            $withinCeiling->log($this->resultHandler, __METHOD__);
            if ($walksFolders) {
                $added = $this->addUnindexedVideos($directoryTargets, $withinCeiling->getValue());
                if ($added->isFailure()) {
                    return $added;
                }
                $added->log($this->resultHandler, __METHOD__);
            }
        }
        $directoryFiles = $directoryTargets === [] ? [] : $this->mediainfoRepository->getLiveMediaFiles($directoryTargets);
        foreach ($directoryFiles as $fileRow) {
            $path = $fileRow['file_path'];
            $normalized = PathNormalizer::onDiskKey($path);
            if (isset($seen[$normalized])) {
                continue;
            }
            $source = $this->source($fileRow['id'], $path, $fileRow['original_language'] ?? null, $readsDetailedFirst)
                ->log($this->resultHandler, __METHOD__);
            if ($source->isFailure()) {
                $this->skip($source->getMessage());
                continue;
            }
            $sources[] = $source->getValue();
            $seen[$normalized] = true;
        }
        $outside = [];
        foreach ($namedPaths as $trimmedPath) {
            if (is_dir($trimmedPath)) {
                continue;
            }
            $normalized = PathNormalizer::onDiskKey($trimmedPath);
            if (isset($seen[$normalized])) {
                continue;
            }
            $file = $this->mediainfoRepository->findLiveMediaFileByPath($trimmedPath) ?? $this->registered($trimmedPath);
            if ($file === null) {
                $this->skip(sprintf('Target path is no longer a live media file: %s', $trimmedPath));
                if ($this->titlePathResolver->getTitlePath($trimmedPath) === '') {
                    $outside[] = $trimmedPath;
                }
                continue;
            }
            $source = $this->source($file['id'], $file['file_path'], $file['original_language'] ?? null, $readsDetailedFirst)
                ->log($this->resultHandler, __METHOD__);
            if ($source->isFailure()) {
                $this->skip($source->getMessage());
                continue;
            }
            $sources[] = $source->getValue();
            $seen[$normalized] = true;
        }
        // A launch whose only files lie outside every library says so as the launch's own check of
        // the library says it, which it never reaches, because the plan holds no file to check.
        if ($sources === [] && $outside !== []) {
            return Result::invalidArgumentFailure(LibraryPathGuard::outsideLibraryRefusal($outside[0]), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($sources === []) {
            return Result::invalidArgumentFailure('Preset-only Edit Tracks launch has no file targets.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $entries = [];
        $presetSkips = 0;
        $skipped = [];
        $left = [];
        $presetKey = self::presetKey($presets);
        $presetNames = array_map(static fn(TaskPreset $preset): string => $preset->presetName, $presets);
        $removedTracks = 0;
        $filesLosingTracks = 0;
        $convertedFiles = 0;
        foreach ($sources as $source) {
            $snapshot = $this->snapshotService->fromMediaInfo(
                $source['record'],
                $source['media_file_id'],
                $source['path'],
                $source['container'],
                $source['original_language'],
            )->log($this->resultHandler, __METHOD__);
            if ($snapshot->isFailure()) {
                $this->skip($snapshot->getMessage());
                continue;
            }
            $takesConversion = $this->conversion->takes($runOptions, $source['path']);
            $converts = $takesConversion && TrackEditConversion::isUnsupportedVideo($source['path']);
            $file = $converts ? $snapshot->getValue()->asMkv() : $snapshot->getValue();
            $preview = $this->recipeCompiler->compile($file, $recipes->getValue(), $this->languageUtils->trackTitleNameMap());
            // An MP4 that cannot hold the edit is planned again as the MKV it becomes, and one the
            // presets would leave as it is stays an MP4.
            if ($takesConversion && !$converts && self::presetSkip($preview)?->code === TrackCompilationNoteCode::Mp4WithoutDefault) {
                $asMkv = $file->inContainer('mkv')->asMkv();
                $inMkv = $this->recipeCompiler->compile($asMkv, $recipes->getValue(), $this->languageUtils->trackTitleNameMap());
                if (TrackEditSecondRun::changesFile($inMkv)) {
                    [$file, $preview, $converts] = [$asMkv, $inMkv, true];
                }
            }
            $converts = $converts && TrackEditSecondRun::changesFile($preview);
            if ($preview->skipped) {
                $this->logger->info(sprintf('Skipped file %s: %s', LogText::path($source['path']), $preview->skipReason), LogCategory::forClass(self::class));
                $skipped[] = ['media_file_id' => $source['media_file_id'], 'path' => $source['path'], 'reason' => $preview->skipReason];
                $presetSkip = self::presetSkip($preview);
                if ($presetSkip !== null) {
                    $entries[] = $this->entryToArray($preview->toEntry()) + ['preset_skip' => $presetSkip->toArray()] + self::fastReadMark($source);
                    $presetSkips++;
                }
                continue;
            }
            $look = $repeats ? $this->repeatGuard->look($presetKey, $recipes->getValue(), $file, $preview, time(), $converts) : TrackEditRepeatLook::Settles;
            if ($look === TrackEditRepeatLook::Left) {
                $this->logger->info(sprintf('Skipped file %s: its presets left its tracks as they are and would change them again at every run.', LogText::path($source['path'])), LogCategory::forClass(self::class));
                $entries[] = $this->entryToArray($preview->toEntry()) + ['unsettled_presets' => $presetNames] + self::fastReadMark($source);
                continue;
            }
            foreach ($preview->notes as $note) {
                if ($note->code === TrackCompilationNoteCode::OriginalLanguageUnknown && $note->kind !== null) {
                    $this->logger->info(sprintf('%s: %s', LogText::path($source['path']), $note->message), LogCategory::forClass(self::class));
                    $left[] = ['media_file_id' => $source['media_file_id'], 'path' => $source['path'], 'reason' => $note->message];
                }
            }
            $removed = count($preview->tracks) - count($preview->keptTracks());
            $removedTracks += $removed;
            $filesLosingTracks += $removed > 0 ? 1 : 0;
            $entry = $this->entryToArray($preview->toEntry()) + self::fastReadMark($source);
            if ($converts) {
                $entry['converts'] = true;
                $convertedFiles++;
            }
            if ($look === TrackEditRepeatLook::ChangesOnce) {
                $entry['repeat_check'] = (new TrackEditRepeatCheck($presetKey, $presetNames, $source['original_language']))->toArray();
            }
            $entries[] = $entry;
        }
        if ($removedTracks > 0) {
            $this->logger->info(sprintf(
                'The presets remove %s of %s.',
                CountFormatter::withNoun($removedTracks, 'track', 'tracks'),
                CountFormatter::withNoun($filesLosingTracks, 'file', 'files'),
            ), LogCategory::forClass(self::class));
        }
        // A person who starts a launch whose presets skip every file is told why at once. A launch
        // that runs again over the same files, a schedule's, a trigger's, or an API call's, runs
        // instead and the task monitor lists each file as skipped with the reason, because nobody
        // waits for its answer and Sonarr or Radarr reads a refused call as a failed one.
        if (!$repeats && count($entries) === $presetSkips && $skipped !== []) {
            return Result::invalidArgumentFailure(
                'Every selected file is skipped. ' . $skipped[0]['reason'],
                LogLevel::Info,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($entries === []) {
            return Result::invalidMetadataFailure('No selected file could be compiled safely.')->withCategory(LogCategory::forClass(self::class));
        }
        return Result::successWithObject(
            new TrackEditLaunchCompilation(['version' => 2, 'entries' => $entries], $skipped, $left, $removedTracks, $filesLosingTracks, $convertedFiles),
            sprintf('Preset plan compiled for %s file(s), %s skipped.', CountFormatter::format(count($entries)), CountFormatter::format(count($skipped))),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A refusal for presets whose recipes do not parse, which needs no file, so a delayed launch
     * that plans its files when its run starts is still refused at the call for it. A success
     * holds nothing.
     *
     * @param list<TaskPreset> $presets
     * @return Result<null>
     */
    public function refusedPresets(array $presets): Result
    {
        $recipes = $this->parseRecipes($presets);

        return $recipes->isFailure() ? $recipes : Result::success('The presets parse.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The reason a skipped preview gives for the skip, or null for a preview that names none.
     */
    private static function presetSkip(TrackCompilationPreview $preview): ?TrackEditPresetSkip
    {
        foreach ($preview->notes as $note) {
            if (in_array($note->code, [TrackCompilationNoteCode::FileSkipped, TrackCompilationNoteCode::Mp4WithoutDefault], true) && $note->kind !== null) {
                return new TrackEditPresetSkip($note->code, $note->kind);
            }
        }

        return null;
    }

    /**
     * The key of a chain of presets, made from their recipes in order, so a preset that is renamed
     * keeps its key and one whose recipe is edited gets a new one.
     *
     * @param list<TaskPreset> $presets
     */
    private static function presetKey(array $presets): string
    {
        $recipes = array_map(static fn(TaskPreset $preset): mixed => $preset->options['track_recipe'] ?? null, $presets);

        return hash('sha256', Json::encodeValue($recipes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?? '');
    }

    /**
     * @param list<TaskPreset> $presets
     * @return Result<list<TrackRecipeV2>>
     */
    private function parseRecipes(array $presets): Result
    {
        $recipes = [];
        foreach ($presets as $preset) {
            $raw = $preset->options['track_recipe'] ?? null;
            if (!is_array($raw)) {
                return Result::invalidArgumentFailure(sprintf('Preset %d has no valid track recipe.', $preset->id), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            $parsed = $this->recipeParser->parse(Cast::toStringKeyedArray($raw));
            if ($parsed->isFailure()) {
                // A save shows this refusal to whoever made it. Here it may stop a schedule.
                return Result::invalidArgumentFailure($parsed->getMessage(), LogLevel::Warning)->withCause($parsed)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            // Name the recipe after its preset, so a compiler warning can name the preset.
            $recipes[] = TrackRecipeV2Factory::labeled($parsed->getValue(), $preset->presetName);
        }
        return Result::successWithArray($recipes, 'Presets parsed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Count the directory scope before expanding it, and refuse a launch that would
     * materialize more than {@see SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES}
     * files.
     *
     * It counts first rather than expanding and then checking, because the expansion is the
     * cost. The expansion runs in whatever process launched the job, either the web request
     * or the always-on background runner for a schedule, so a task's `memory_limit_mb`
     * never applies to it, and each file retains a MediaInfoRecord of about 9 KB. A
     * directory target the user typed can name a whole library: /Music on a large library is
     * about 2.75 GB of records, so the folder name alone set the size of the launch.
     * It is the same count-then-decide shape
     * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} uses before its identity
     * prefetch.
     *
     * The count sums across targets, because the expansion does too, and a launch within the
     * ceiling returns it.
     *
     * @param list<string> $directoryTargets
     * @return Result<int>
     */
    private function refuseOversizedDirectoryScope(array $directoryTargets): Result
    {
        $total = 0;
        foreach ($directoryTargets as $directory) {
            $count = $this->mediaFileScopeRepository->countLiveFilesByPathPrefix($directory)
                ->log($this->resultHandler, __METHOD__);
            if ($count->isFailure()) {
                // Refuse rather than guess. An uncounted scope is the case this guard
                // exists for, and expanding it anyway would restore the bug.
                return Result::databaseFailure(
                    'Could not size the folder scope for this Edit Tracks launch: ' . ReaderMessage::of($count),
                )->withFailureReason(MessageAudience::Reader)->withCause($count)->withCategory(LogCategory::forClass(self::class));
            }
            $total += $count->getValue();
            if ($total > SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES) {
                return Result::invalidArgumentFailure(sprintf(
                    'This Edit Tracks launch covers more than %d files '
                    . '(%s holds %d on its own). Target a title or season folder instead of a whole library.',
                    SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES,
                    $directory,
                    $count->getValue(),
                ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithInt(
            $total,
            sprintf('Folder scope holds %s file(s); within the launch ceiling.', CountFormatter::format($total)),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds to the index each video in the named folders that no scan has found yet, as a named file
     * is added, because Bazarr and a script name a folder while Sonarr's or Radarr's newest file in
     * it may wait for the next scan. The folders are walked as a scan walks them, through
     * {@see FileSearch}, so a folder or a file the library's exclusion rules leave out is left out
     * here too. A launch whose folders hold more files than
     * {@see SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES} with these added is refused before any
     * of them is added, as {@see refuseOversizedDirectoryScope()} refuses one by its stored files.
     *
     * @param list<string> $directoryTargets
     * @param int $indexed How many files of the folders the index holds.
     * @return Result<int> How many videos it added.
     */
    private function addUnindexedVideos(array $directoryTargets, int $indexed): Result
    {
        $this->fileSearch->searchScope($directoryTargets, []);
        $found = $this->fileSearch->getFiles();
        $this->fileSearch->clear();
        $unindexed = [];
        foreach ($found as $path) {
            if (SidecarFiles::isVideo(basename($path)) && $this->mediainfoRepository->findLiveMediaFileByPath($path) === null) {
                $unindexed[] = $path;
            }
        }
        if ($indexed + count($unindexed) > SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES) {
            return Result::invalidArgumentFailure(sprintf(
                'This Edit Tracks launch covers more than %d files, because the folders it names hold %d videos that no library scan has found yet besides the %d files the library holds. Scan the library first, or target a title or season folder.',
                SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES,
                count($unindexed),
                $indexed,
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $added = 0;
        foreach ($unindexed as $path) {
            $added += $this->registered($path) === null ? 0 : 1;
        }

        return Result::successWithInt(
            $added,
            sprintf('Added %s that no scan had found to the library before planning them.', CountFormatter::withNoun($added, 'video', 'videos')),
            $added > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The index row of a named file in a library that no scan has found yet, which this adds to the
     * index first, or null for a path that is no file, lies outside every library, or could not be
     * added. Its MediaInfo is read afterwards by {@see source()}, because the new row has none.
     *
     * @return array{id:int,file_path:string,file_size:int,file_mtime:int,original_language:string|null}|null
     */
    private function registered(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        if ($this->liveFileRegistrar->register($path, $this->titlePathResolver->getTitlePath($path)) === null) {
            return null;
        }

        return $this->mediainfoRepository->findLiveMediaFileByPath($path);
    }

    /** @return Result<array{record:MediaInfoRecord,media_file_id:int,path:string,container:string,original_language:string|null}> */
    private function source(int $mediaFileId, string $path, ?string $originalLanguage, bool $readsDetailedFirst): Result
    {
        if (!is_file($path) || !is_readable($path)) {
            return Result::fileNotFoundFailure(
                sprintf('File is not accessible: %s', LogText::path($path)),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        // A refresh that fails leaves the stored row, and the worker then fails a file whose tracks
        // are not the ones the plan was made from, as it did before the launch read files again.
        $this->mediainfoService->bringStoredUpToDate($mediaFileId, $path)->log($this->resultHandler, __METHOD__);
        $fastRead = $this->canHideARecipeValue($mediaFileId);
        if ($fastRead && $readsDetailedFirst) {
            // A read that fails or is not stored leaves the fast row, and the plan made from it is marked.
            $this->mediainfoService->readDetailed($mediaFileId, $path)->log($this->resultHandler, __METHOD__);
            $fastRead = $this->canHideARecipeValue($mediaFileId);
        }
        $record = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($record->isFailure() || !$record->getValue() instanceof MediaInfoRecord) {
            return Result::invalidMetadataFailure('MediaInfo is unavailable for a selected file.')->withCategory(LogCategory::forClass(self::class));
        }
        return Result::successWithArray([
            'record' => $record->getValue(),
            'media_file_id' => $mediaFileId,
            'path' => $path,
            'container' => strtolower((string) pathinfo($path, PATHINFO_EXTENSION)),
            'original_language' => $originalLanguage,
            'fast_read' => $fastRead,
        ]);
    }

    /**
     * Whether the stored row is a fast read that can hide a value a recipe reads. A row whose
     * read fails counts as one, because the plan is then never applied by a value nobody checked.
     */
    private function canHideARecipeValue(int $mediaFileId): bool
    {
        $fast = $this->mediainfoRepository->fastReadTracks($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($fast->isFailure()) {
            return true;
        }
        $tracks = $fast->getValue();

        return is_array($tracks) && FastReadFacts::canHideAny(TrackEditMediaInfoNeed::fields(), $tracks['audio'], $tracks['video']);
    }

    /**
     * The mark of an entry planned from a fast read, or nothing.
     *
     * @param array<string, mixed> $source
     * @return array{fast_read?: true}
     */
    private static function fastReadMark(array $source): array
    {
        return ($source['fast_read'] ?? false) === true ? ['fast_read' => true] : [];
    }

    private function skip(string $reason): void
    {
        $this->logger->warning('Skipped file: ' . $reason, LogCategory::forClass(self::class));
    }

    /** @return array<string,mixed> */
    private function entryToArray(TrackEditEntry $entry): array
    {
        $tracks = [];
        foreach ($entry->tracks as $spec) {
            $flags = [];
            foreach ($spec->flags as $name => $edit) {
                $flags[$name] = $edit->value;
            }
            $tracks[] = [
                'source_stream_order' => $spec->sourceStreamOrder,
                'uid' => $spec->uid,
                'stream_kind' => $spec->streamKind->value,
                'language_edit' => $spec->languageEdit,
                'title_edit' => ['operation' => $spec->titleEdit->operation, 'value' => $spec->titleEdit->value, 'pattern' => $spec->titleEdit->pattern, 'replacement' => $spec->titleEdit->replacement, 'flags' => $spec->titleEdit->flags],
                'flags' => $flags,
            ];
        }
        return ['media_file_id' => $entry->mediaFileId, 'path' => $entry->path, 'container' => $entry->container, 'tracks' => $tracks, 'source' => array_map(static fn(TrackSourceRef $track): array => $track->toArray(), $entry->source)];
    }
}
