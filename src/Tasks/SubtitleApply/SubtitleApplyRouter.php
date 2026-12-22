<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Config\Cli\FinishedOutput;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Naming\NameAndLanguagePreview;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;
use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Plans\StagedTrackEditPlan;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;

/**
 * Turns a step 2 Apply into the tasks of its file kinds.
 *
 * {@see route()} authorizes every source against the inventory, asks each task's gates with
 * the run's options, and builds a `SubtitleFilePlan` for external files and a
 * `VideoSubtitlePlan` for embedded tracks. Name and language builds an Edit Tracks plan for
 * embedded tracks instead, and leaves out every source it would not change. Move to Trash
 * gives Move to Trash the external files as targets and Edit Tracks a plan that leaves the
 * embedded tracks out, and Embed builds a `SubtitleEmbedPlan` by video.
 * {@see apply()} launches the task of each route and reports every job it started. A source
 * the inventory does not list is refused, so a posted key can never name a file that is not
 * a subtitle of its video.
 */
readonly class SubtitleApplyRouter
{
    /**
     * The step option that Edit Subtitles sends with Convert Video to MKV when the person agreed to
     * convert the videos that need it, so an MP4 beside them stays an MP4. It is no option of the
     * task, and changing Convert Video to MKV by hand clears it.
     */
    public const string CONVERT_ONLY_NEEDED = 'convert_only_needed';

    public const string REASON_NOT_LISTED = 'This subtitle is no longer listed for its video.';

    public const string REASON_VIDEO_CHANGED = 'The video changed after its preview.';

    public const string REASON_UNREADABLE = 'This subtitle could not be read.';

    public const string REASON_LINE_CHOICES = 'Cue choices apply only to Clean, and kept lines only to ' . NameMark::OPEN . 'Sync to Audio' . NameMark::CLOSE . '.';
    public const string REASON_CUE_EDITS = 'Cues edited by hand apply only to Clean and Fix.';
    public const string REASON_UNDONE_CHANGES = 'Changes left out apply only to Fix.';
    public const string REASON_EDITED_CUES = 'A whole list of cues applies only to ' . NameMark::OPEN . 'Edit' . NameMark::CLOSE . '.';

    /** A person deleted every cue of the subtitle in the Edit step, or took the text out of each. */
    public const string REASON_NO_CUE_LEFT = 'No cue of this subtitle has text anymore, so Tabularr does not save the edit. Bring a cue back, or remove the whole subtitle with ' . NameMark::OPEN . 'Move to Trash' . NameMark::CLOSE . '.';

    public const string REASON_UNKNOWN_LANGUAGE = 'This language is not one Tabularr knows.';

    public const string REASON_TRACKS_UNREADABLE = 'The tracks of its video could not be read.';

    public const string REASON_MIXED_VIDEO_FORMATS = 'Convert ASS and WebVTT tracks of this video in separate Applies.';

    public const string REASON_SAME_TARGET = 'Another subtitle of this ' . NameMark::OPEN . 'Apply' . NameMark::CLOSE . ' converts to the same name.';

    public function __construct(
        private SubtitleInventoryService $inventory,
        private ExternalSubtitleReader   $reader,
        private SubtitleApplyGates       $gates,
        private NameAndLanguagePreview   $namePreview,
        private SubtitleTrackEditPlanner $trackEditPlanner,
        private LanguageUtils            $languages,
        private TaskRegistry             $taskRegistry,
        private TaskHandler              $taskHandler,
        private ResultHandler            $resultHandler,
        private LoggerInterface          $logger,
    ) {}

    /**
     * How the Apply splits, without launching anything or reading a subtitle file.
     *
     * `$inventory` is a listing the caller already read, which must cover every video the
     * request names. Step 2 passes the one it lists its subtitles from.
     *
     * @return Result<SubtitleApplyRouting>
     */
    public function route(SubtitleApplyAction $action, SubtitleApplyRequest $request, ?SubtitleInventory $inventory = null): Result
    {
        return $this->build($action, $request, false, $inventory);
    }

    /**
     * Routes the Apply and launches the task of every route. A route whose launch fails
     * carries the error, and the other routes still launch.
     *
     * `$inventory` is a listing the caller already read, as {@see route()} takes it.
     *
     * @return Result<SubtitleApplyRouting>
     */
    public function apply(SubtitleApplyAction $action, SubtitleApplyRequest $request, ?SubtitleInventory $inventory = null): Result
    {
        $routing = $this->build($action, $request, true, $inventory);
        if ($routing->isFailure()) {
            return $routing;
        }

        $routes = [];
        foreach ($routing->getValue()->routes as $route) {
            $routes[] = $this->launch($route, $request);
        }

        return Result::successWithObject(
            $routing->getValue()->withRoutes($routes),
            'Apply launched.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /**
     * Splits the Apply into routes. `$forLaunch` reads the fingerprint of each external file
     * the user never previewed, one stat per file, so the plan dates it at the moment of
     * the Apply.
     *
     * @return Result<SubtitleApplyRouting>
     */
    private function build(SubtitleApplyAction $action, SubtitleApplyRequest $request, bool $forLaunch, ?SubtitleInventory $given = null): Result
    {
        if ($given === null) {
            $inventory = $this->inventory->forVideos($request->videoIds())->log($this->resultHandler, __METHOD__);
            if ($inventory->isFailure()) {
                return $inventory;
            }
            $given = $inventory->getValue();
        }
        $listed = $given;
        $videos = [];
        foreach ($listed->videos as $video) {
            $videos[$video->videoId] = $video;
        }

        // One task definition is read for each task the selection actually needs.
        $definitions = [];
        $accepted = [];
        $refused = [];
        $videoTasks = [];
        $targets = [];
        foreach ($request->selections as $selection) {
            $source = $listed->find($selection->key);
            $taskKey = $source === null ? '' : $this->taskRegistry->keyFor($action->taskClassFor($source));
            if ($taskKey !== '' && !array_key_exists($taskKey, $definitions)) {
                $definitions[$taskKey] = $this->taskRegistry->get($taskKey);
            }
            $definition = $taskKey === '' ? null : $definitions[$taskKey];
            $reason = $source === null
                ? self::REASON_NOT_LISTED
                : $this->refusal($action, $source, $selection, $definition, $request->options, $videos[$source->videoId]->path ?? '');
            if ($reason !== null || $source === null) {
                $refused[] = ['key' => $selection->key, 'reason' => (string) $reason];
                continue;
            }
            if ($action === SubtitleApplyAction::Convert && !$source->isExternal()
                && isset($videoTasks[$source->videoId]) && $videoTasks[$source->videoId] !== $taskKey) {
                $refused[] = ['key' => $selection->key, 'reason' => self::REASON_MIXED_VIDEO_FORMATS];
                continue;
            }
            // Convert Subtitle Files skips a file whose target exists, so of two sources that
            // convert to one name only the first would be converted.
            $target = $action === SubtitleApplyAction::Convert && $source->isExternal()
                ? self::convertedPath($source->path, $request->options)
                : '';
            if ($target !== '' && isset($targets[$target])) {
                $refused[] = ['key' => $selection->key, 'reason' => self::REASON_SAME_TARGET];
                continue;
            }

            $fingerprint = $this->fingerprint($source, $selection, $forLaunch);
            if ($fingerprint === null && $forLaunch) {
                $refused[] = ['key' => $selection->key, 'reason' => self::REASON_UNREADABLE];
                continue;
            }
            $accepted[] = [$source, $selection, $fingerprint, $taskKey];
            if ($target !== '') {
                $targets[$target] = true;
            }
            if ($action === SubtitleApplyAction::Convert && !$source->isExternal()) {
                $videoTasks[$source->videoId] = $taskKey;
            }
        }

        $outcomes = [];
        $unchanged = [];
        if ($action->changesNames()) {
            $outcomes = $this->namePreview->preview(array_map(
                static fn(array $entry): array => [$entry[0], $entry[1]->nameChange ?? new SubtitleNameChange()],
                $accepted,
            ), $listed);
            $writing = [];
            foreach ($accepted as $entry) {
                if ($outcomes[$entry[1]->key]->writes()) {
                    $writing[] = $entry;
                } else {
                    $unchanged[] = $entry[1]->key;
                }
            }
            $accepted = $writing;
        }
        // An Edit writes only a subtitle whose cues a person edited, and leaves every other as it is.
        if ($action->acceptsEditedCues()) {
            $edited = [];
            foreach ($accepted as $entry) {
                if ($entry[1]->editedCues === null) {
                    $unchanged[] = $entry[1]->key;
                } else {
                    $edited[] = $entry;
                }
            }
            $accepted = $edited;
        }

        $entries = [];
        $kinds = [];
        foreach ($accepted as [$source, $selection, $fingerprint, $taskKey]) {
            $entries[$taskKey][] = [$source, $selection, $fingerprint];
            $kinds[$taskKey] = $source->origin;
        }
        uksort($entries, static fn(string $left, string $right): int => ($kinds[$left] === SubtitleOrigin::External ? 0 : 1)
            <=> ($kinds[$right] === SubtitleOrigin::External ? 0 : 1));

        $routes = [];
        foreach ($entries as $taskKey => $taskEntries) {
            $external = $kinds[$taskKey] === SubtitleOrigin::External;
            $route = match (true) {
                $definitions[$taskKey]?->getPlanClass() === StagedTrackEditPlan::class => $this->stagedTrackRoute($taskKey, $definitions[$taskKey], $taskEntries),
                $action === SubtitleApplyAction::Trash && $external => $this->trashRoute($taskKey, $definitions[$taskKey], $taskEntries),
                $action === SubtitleApplyAction::Trash => $this->trackRemovalRoute($taskKey, $definitions[$taskKey], $taskEntries, $refused),
                $action === SubtitleApplyAction::Embed => $this->embedRoute($taskKey, $definitions[$taskKey], $taskEntries, $videos, $request->options),
                $external => $this->externalRoute($taskKey, $definitions[$taskKey], $taskEntries, $outcomes),
                $action->changesNames() => $this->trackEditRoute($taskKey, $definitions[$taskKey], $taskEntries, $outcomes, $refused),
                default => $this->embeddedRoute($taskKey, $definitions[$taskKey], $taskEntries),
            };
            if ($route !== null) {
                $routes[] = $route;
            }
        }

        $this->logger->debug(sprintf(
            'Routed a %s of %s subtitles into %s tasks, %s refused, %s unchanged.',
            $action->value,
            CountFormatter::format(count($request->selections)),
            CountFormatter::format(count($routes)),
            CountFormatter::format(count($refused)),
            CountFormatter::format(count($unchanged)),
        ), LogChannel::SUBTITLE_APPLY);

        return Result::successWithObject(
            new SubtitleApplyRouting($routes, $refused, $unchanged, $outcomes, $listed),
            'Apply routed.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_APPLY);
    }

    /**
     * The path Convert Subtitle Files writes an external file to, with the run's target format.
     *
     * @param array<string, mixed> $options
     */
    private static function convertedPath(string $path, array $options): string
    {
        $target = strtolower(Cast::toString($options['target_format'] ?? 'srt'));

        return preg_replace('/\.[^.]+$/', '.' . $target, $path) ?? $path;
    }

    /**
     * Whether a selection's choices keep lines that a sync against the audio would take out,
     * which Sync to Audio sends and both Retime tasks apply.
     *
     * @param array<string, mixed> $options
     */
    private static function keepsLinesOfASync(SubtitleApplyAction $action, SubtitleApplySelection $selection, array $options): bool
    {
        return $action === SubtitleApplyAction::Sync
            && ($options[SubtitleSyncTaskOption::METHOD] ?? '') === SubtitleSyncTaskOption::METHOD_SPEECH
            && SpeechKeptLines::linesOf($selection->lineOverrides) !== null;
    }

    /** @param array<string, mixed> $options */
    private function refusal(
        SubtitleApplyAction    $action,
        SubtitleSource         $source,
        SubtitleApplySelection $selection,
        ?TaskDefinition        $definition,
        array                  $options,
        string                 $videoPath,
    ): ?string {
        if ($source->isWaiting() && $action !== SubtitleApplyAction::Edit) {
            return $source->isWaitingTrack() ? NameMark::fromStars(WaitingVideoTrack::ONLY_EDIT) : WaitingSubtitleFile::ONLY_EDIT;
        }
        if ($selection->lineOverrides !== [] && !$action->acceptsLineOverrides() && !self::keepsLinesOfASync($action, $selection, $options)) {
            return self::REASON_LINE_CHOICES;
        }
        if ($selection->cueEdits !== [] && !$action->acceptsCueEdits()) {
            return self::REASON_CUE_EDITS;
        }
        if ($selection->undoneChanges !== [] && !$action->acceptsUndoneChanges()) {
            return self::REASON_UNDONE_CHANGES;
        }
        if ($selection->editedCues !== null && !$action->acceptsEditedCues()) {
            return self::REASON_EDITED_CUES;
        }
        $language = $selection->nameChange->language ?? '';
        if ($action->changesNames() && $language !== '' && $this->languages->getNameFromIso2($language) === null) {
            return self::REASON_UNKNOWN_LANGUAGE;
        }

        $gate = $this->gates->refusal($action, $source, $definition, $options, $videoPath);
        if ($gate !== null) {
            return $gate;
        }

        $approved = $selection->fingerprint();
        if (!$source->isExternal() && $approved !== null && $source->fingerprint !== null && !$approved->equals($source->fingerprint)) {
            return self::REASON_VIDEO_CHANGED;
        }

        return $selection->hasNoCueLeft() ? self::REASON_NO_CUE_LEFT : null;
    }

    /**
     * The fingerprint the plan entry carries: the one the preview showed, else the one the
     * file has now when `$read` allows the stat. An embedded source is dated by its video's
     * stored size and time.
     */
    private function fingerprint(SubtitleSource $source, SubtitleApplySelection $selection, bool $read): ?SourceFingerprint
    {
        // A track of a copy that waits in Staged Files is dated by the copy as the Edit step read it.
        if ($source->isWaitingTrack()) {
            return $selection->fingerprint() ?? $source->fingerprint;
        }
        if (!$source->isExternal()) {
            return $source->fingerprint;
        }
        $approved = $selection->fingerprint();
        if ($approved !== null || !$read) {
            return $approved;
        }

        $live = $this->reader->fingerprint($source->path)->log($this->resultHandler, __METHOD__);

        return $live->isSuccess() ? $live->getValue() : null;
    }

    /**
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     * @param array<string, SubtitleNameOutcome> $outcomes
     */
    private function externalRoute(string $taskKey, ?TaskDefinition $definition, array $entries, array $outcomes): SubtitleApplyRoute
    {
        $planEntries = [];
        $keys = [];
        foreach ($entries as [$source, $selection, $fingerprint]) {
            $planEntry = [
                'video_id' => $source->videoId,
                'path' => $source->path,
                'fingerprint' => self::fingerprintArray($fingerprint),
                'line_overrides' => $selection->lineOverrides,
                ...self::holdsOf($selection),
            ];
            $outcome = $outcomes[$selection->key] ?? null;
            if ($outcome !== null) {
                $planEntry['new_name'] = $outcome->nameAfter;
                $planEntry['on_conflict'] = $outcome->change->onConflict->value;
            }
            $planEntries[] = $planEntry;
            $keys[] = $selection->key;
        }

        return $this->newRoute($taskKey, $definition, SubtitleOrigin::External, $keys, count($planEntries), $planEntries, 1);
    }

    /**
     * One plan entry per video, holding every selected track of it, so the task re-muxes a
     * video once however many of its tracks change.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     */
    private function embeddedRoute(string $taskKey, ?TaskDefinition $definition, array $entries): SubtitleApplyRoute
    {
        $videos = [];
        $keys = [];
        foreach ($entries as [$source, $selection, $fingerprint]) {
            $videos[$source->videoId] ??= [
                'video_id' => $source->videoId,
                'path' => $source->path,
                'fingerprint' => self::fingerprintArray($fingerprint),
                'tracks' => [],
            ];
            $videos[$source->videoId]['tracks'][] = [
                'stream_order' => $source->streamOrder,
                'unique_id' => $source->uniqueId,
                'line_overrides' => $selection->lineOverrides,
                ...self::holdsOf($selection),
            ];
            $keys[] = $selection->key;
        }

        return $this->newRoute($taskKey, $definition, SubtitleOrigin::Embedded, $keys, count($videos), array_values($videos), 1);
    }

    /**
     * One plan entry per copy that waits in Staged Files, holding every track of it whose cues a
     * person edited, so Edit Subtitle Tracks in Staged Files writes a copy once however many of its
     * tracks change. Each track is named by its place in the copy and the format its text was read
     * in, as {@see StagedTrackEditPlan} takes it.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     */
    private function stagedTrackRoute(string $taskKey, ?TaskDefinition $definition, array $entries): SubtitleApplyRoute
    {
        $copies = [];
        $keys = [];
        foreach ($entries as [$source, $selection, $fingerprint]) {
            $copies[$source->path] ??= [
                'staged_id' => $source->stagedId,
                'video_id' => $source->videoId,
                'path' => $source->path,
                'fingerprint' => self::fingerprintArray($fingerprint),
                'tracks' => [],
            ];
            $copies[$source->path]['tracks'][] = [
                'track' => $source->stagedTrack,
                'format' => $source->format->sidecarExtension(),
                'cues' => array_map(static fn(EditedCue $cue): array => $cue->toArray(), $selection->editedCues ?? []),
            ];
            $keys[] = $selection->key;
        }

        return $this->newRoute($taskKey, $definition, SubtitleOrigin::Embedded, $keys, count($copies), array_values($copies), 1);
    }

    /**
     * The cues a selection edited and the changes it left out, as a plan entry carries them, or
     * nothing when it has neither, so a plan of another task stays as it was.
     *
     * @return array{cue_edits?: array<string, string>, undone_changes?: list<list<string>>, cues?: list<array{start: int, end: int, text: string, from: string}>}
     */
    private static function holdsOf(SubtitleApplySelection $selection): array
    {
        return [
            ...($selection->cueEdits === [] ? [] : ['cue_edits' => $selection->cueEdits]),
            ...($selection->undoneChanges === [] ? [] : ['undone_changes' => $selection->undoneChanges]),
            ...($selection->editedCues === null ? [] : ['cues' => array_map(static fn(EditedCue $cue): array => $cue->toArray(), $selection->editedCues)]),
        ];
    }

    /**
     * The Edit Tracks route of a Name and language Apply: one entry per video that lists
     * every stream and changes the planned tracks. A video whose streams cannot be read
     * refuses its tracks, and the other videos still route.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     * @param array<string, SubtitleNameOutcome> $outcomes
     * @param list<array{key: string, reason: string}> $refused
     */
    private function trackEditRoute(
        string              $taskKey,
        ?TaskDefinition     $definition,
        array               $entries,
        array               $outcomes,
        array               &$refused,
    ): ?SubtitleApplyRoute {
        $videos = [];
        foreach ($entries as [$source, $selection]) {
            $videos[$source->videoId] ??= ['path' => $source->path, 'outcomes' => [], 'keys' => []];
            $videos[$source->videoId]['outcomes'][$source->streamOrder ?? -1] = $outcomes[$selection->key];
            $videos[$source->videoId]['keys'][] = $selection->key;
        }

        $planEntries = [];
        $keys = [];
        foreach ($videos as $videoId => $video) {
            $entry = $this->trackEditPlanner->entry($videoId, $video['path'], $video['outcomes'])->log($this->resultHandler, __METHOD__);
            if ($entry->isFailure()) {
                $this->logger->warning('Name and language could not plan the tracks of video ' . $videoId . ': ' . $entry->getMessage(), LogChannel::SUBTITLE_APPLY);
                foreach ($video['keys'] as $key) {
                    $refused[] = ['key' => $key, 'reason' => self::REASON_TRACKS_UNREADABLE];
                }
                continue;
            }
            $planEntries[] = $entry->getValue();
            array_push($keys, ...$video['keys']);
        }

        return $planEntries === []
            ? null
            : $this->newRoute($taskKey, $definition, SubtitleOrigin::Embedded, $keys, count($planEntries), $planEntries, 2);
    }

    /**
     * The Move to Trash route: the external files as its targets, each VobSub index with the
     * `.sub` that holds its images, because the index is unreadable without it.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     */
    private function trashRoute(string $taskKey, ?TaskDefinition $definition, array $entries): SubtitleApplyRoute
    {
        $paths = [];
        $keys = [];
        foreach ($entries as [$source, $selection]) {
            $paths[] = $source->path;
            $companion = self::vobSubCompanion($source->path);
            if ($companion !== null) {
                $paths[] = $companion;
            }
            $keys[] = $selection->key;
        }

        return new SubtitleApplyRoute(
            SubtitleOrigin::External,
            $taskKey,
            $definition?->getLabel() ?? $taskKey,
            $keys,
            count($entries),
            [],
            targetPaths: $paths,
        );
    }

    /** The `.sub` beside a VobSub `.idx`, or null for any other file or when it is missing. */
    private static function vobSubCompanion(string $path): ?string
    {
        if (strtolower(TempDirectoryNames::extensionOf($path)) !== 'idx') {
            return null;
        }
        $base = substr($path, 0, -3);
        foreach (['sub', 'SUB', 'Sub'] as $extension) {
            if (is_file($base . $extension)) {
                return $base . $extension;
            }
        }

        return null;
    }

    /**
     * The Edit Tracks route of Move to Trash: one entry per video that keeps every
     * stream but the selected tracks. A video whose streams cannot be read refuses its tracks,
     * and the other videos still route.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     * @param list<array{key: string, reason: string}> $refused
     */
    private function trackRemovalRoute(string $taskKey, ?TaskDefinition $definition, array $entries, array &$refused): ?SubtitleApplyRoute
    {
        $videos = [];
        foreach ($entries as [$source, $selection]) {
            $videos[$source->videoId] ??= ['path' => $source->path, 'orders' => [], 'keys' => []];
            $videos[$source->videoId]['orders'][] = $source->streamOrder ?? -1;
            $videos[$source->videoId]['keys'][] = $selection->key;
        }

        $planEntries = [];
        $keys = [];
        foreach ($videos as $videoId => $video) {
            $entry = $this->trackEditPlanner->removal($videoId, $video['path'], $video['orders'])->log($this->resultHandler, __METHOD__);
            if ($entry->isFailure()) {
                $this->logger->warning(NameMark::fromStars('*Move to Trash* could not plan the tracks of video ') . $videoId . ': ' . $entry->getMessage(), LogChannel::SUBTITLE_APPLY);
                foreach ($video['keys'] as $key) {
                    $refused[] = ['key' => $key, 'reason' => self::REASON_TRACKS_UNREADABLE];
                }
                continue;
            }
            $planEntries[] = $entry->getValue();
            array_push($keys, ...$video['keys']);
        }

        return $planEntries === []
            ? null
            : $this->newRoute($taskKey, $definition, SubtitleOrigin::Embedded, $keys, count($planEntries), $planEntries, 2);
    }

    /**
     * The Embed Subtitles route: one entry per video naming the files to embed into it, each
     * with the language and type the tree read from its name, so the track takes them. While only
     * the videos that need it are converted, an MP4 that takes its files as it is keeps its
     * container.
     *
     * @param list<array{SubtitleSource, SubtitleApplySelection, ?SourceFingerprint}> $entries
     * @param array<int, VideoSubtitles> $videos
     * @param array<string, mixed> $options
     */
    private function embedRoute(string $taskKey, ?TaskDefinition $definition, array $entries, array $videos, array $options): ?SubtitleApplyRoute
    {
        $onlyNeeded = Cast::toBool($options[self::CONVERT_ONLY_NEEDED] ?? false);
        $needing = [];
        foreach ($entries as [$source]) {
            if (!$source->format->canEmbedInMp4()) {
                $needing[$source->videoId] = true;
            }
        }
        $planEntries = [];
        $keys = [];
        foreach ($entries as [$source, $selection, $fingerprint]) {
            $video = $videos[$source->videoId] ?? null;
            if ($video === null) {
                continue;
            }
            $planEntries[$source->videoId] ??= [
                'video_id' => $source->videoId,
                'path' => $video->path,
                'fingerprint' => self::fingerprintArray($video->fingerprint),
                'files' => [],
            ] + ($onlyNeeded && !isset($needing[$source->videoId]) && VideoContainers::has(VideoContainers::EMBED_INTO, TempDirectoryNames::extensionOf($video->path))
                ? ['keeps_container' => true] : []);
            $planEntries[$source->videoId]['files'][] = [
                'path' => $source->path,
                'fingerprint' => self::fingerprintArray($fingerprint),
                'language' => self::languageTag($source),
                'forced' => $source->forced,
                'hearing_impaired' => $source->hearingImpaired,
            ];
            $keys[] = $selection->key;
        }
        if ($planEntries === []) {
            return null;
        }

        return new SubtitleApplyRoute(
            SubtitleOrigin::External,
            $taskKey,
            $definition?->getLabel() ?? $taskKey,
            $keys,
            count($planEntries),
            ['version' => 1, 'entries' => array_values($planEntries)],
            countsVideos: true,
        );
    }

    /**
     * The language a name gives a subtitle as a code mkvmerge reads: the two-letter code
     * with the name's region, such as `pt-BR`, or an empty string for none.
     */
    private static function languageTag(SubtitleSource $source): string
    {
        if ($source->languageCode === '') {
            return '';
        }
        $dash = strpos($source->language, '-');

        return $dash === false ? $source->languageCode : $source->languageCode . substr($source->language, $dash);
    }

    /**
     * @param list<string> $keys
     * @param list<array<string, mixed>> $planEntries
     */
    private function newRoute(
        string              $taskKey,
        ?TaskDefinition     $definition,
        SubtitleOrigin      $kind,
        array               $keys,
        int                 $targetCount,
        array               $planEntries,
        int                 $planVersion,
    ): SubtitleApplyRoute {
        return new SubtitleApplyRoute(
            $kind,
            $taskKey,
            $definition?->getLabel() ?? $taskKey,
            $keys,
            $targetCount,
            ['version' => $planVersion, 'entries' => $planEntries],
        );
    }

    private function launch(SubtitleApplyRoute $route, SubtitleApplyRequest $request): SubtitleApplyRoute
    {
        $definition = $this->taskRegistry->get($route->taskKey);
        if ($definition === null) {
            $this->logger->warning('Apply refused: task ' . $route->taskKey . ' is not registered.', LogChannel::SUBTITLE_APPLY);
            return $route->failed('This task is not available.');
        }

        $targets = $route->plan === [] ? ['target_paths' => $route->targetPaths] : ['plan' => $route->plan];
        // Opened from a staged output, the run replaces it once its new output exists, and that
        // output waits in Staged Files beside the others the person is reviewing there.
        $replaces = $request->replacesStaged !== [] && $definition->stagesOutput()
            ? [TaskJob::REPLACES_STAGED_OPTION => $request->replacesStaged]
            : [];
        $launch = $this->taskHandler->launch([
            'task_key' => $route->taskKey,
            ...$targets,
            'options' => [
                ...$this->launchOptions($definition, $request),
                ...self::convertedExtensions($route, $definition),
                ...($replaces === [] ? [] : [FinishedOutput::OPTION => FinishedOutput::AlwaysWait->value]),
            ],
            'trigger_source' => 'manual',
            ...$replaces,
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            $this->logger->notice('Apply could not launch ' . LogText::name($definition->getLabel()) . ': ' . $launch->getMessage(), LogChannel::SUBTITLE_APPLY);
            return $route->failed(ReaderMessage::of($launch));
        }

        $job = $launch->getValue();

        return $route->launched(is_array($job) ? Cast::toStringKeyedArray($job, castIntegerKeys: true) : ['value' => $job]);
    }

    /**
     * Embed Subtitles' extensions with those of the videos the plan names, because the run leaves
     * out a video its extensions do not name. Edit Tracks adds its own while it converts.
     *
     * @return array{include_extensions?: list<string>}
     */
    private static function convertedExtensions(SubtitleApplyRoute $route, TaskDefinition $definition): array
    {
        if ($definition->getClassName() !== EmbedSubtitles::class) {
            return [];
        }
        $extensions = EmbedSubtitles::DEFAULT_TARGET_EXTS;
        foreach (Cast::toList($route->plan['entries'] ?? null) as $entry) {
            $extensions[] = strtolower(pathinfo(Cast::toString(is_array($entry) ? $entry['path'] ?? '' : ''), PATHINFO_EXTENSION));
        }

        return ['include_extensions' => array_values(array_unique($extensions))];
    }

    /**
     * The Apply's option values the task declares, plus the launch checkboxes. `skip_processed`
     * is off, because the user chose these files and a processed-file memory must not skip
     * them.
     *
     * @return array<string, mixed>
     */
    private function launchOptions(TaskDefinition $definition, SubtitleApplyRequest $request): array
    {
        $accepted = [];
        foreach ([...array_values($definition->getOptionsSchema()), ...$definition->getMasterOptionsSchema()] as $field) {
            if (is_array($field)) {
                $accepted[Cast::toString($field['key'] ?? '')] = true;
            }
        }

        $options = array_intersect_key($request->options, $accepted);
        if (isset($accepted['skip_processed'])) {
            $options['skip_processed'] = false;
        }
        foreach ([
            'ask_connections_to_rescan' => $request->askConnections,
            'rename_in_media_manager' => $request->renameInMediaManager,
            'check_file_use' => $request->checkFileUse,
        ] as $key => $checked) {
            if ($checked !== null && isset($accepted[$key])) {
                $options[$key] = $checked;
            }
        }

        return $options;
    }

    /** @return array{size: int, mtime: int}|null */
    private static function fingerprintArray(?SourceFingerprint $fingerprint): ?array
    {
        return $fingerprint === null ? null : ['size' => $fingerprint->size, 'mtime' => $fingerprint->mtime];
    }

}
