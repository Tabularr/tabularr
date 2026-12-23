<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Backup\LibraryList\LibraryListFolder;
use App\Config\AppSettingsRepository;
use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Config\Deployment\StartedWebServerSize;
use App\Config\Deployment\WebServerSize;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppAddress;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\TempPlacement;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\Logger;
use App\Core\Logging\LogText;
use App\Core\Logging\LogThreshold;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolLocator;
use App\Core\Process\ToolPathSettings;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Exclusions\GlobPattern;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\FileUse\EncoderQueueScope;
use App\Library\FileUse\Probes\DotSiblingProbe;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Statistics\LibraryStatisticsCache;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Subtitles\Cleaning\SavedCleaningStrings;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MetadataProvider\RequiredProviders;
use App\Scheduling\ScheduleZoneRealigner;
use App\Tasks\Execution\HealthDismissReview;
use App\Web\Config\SettingsPage;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\VersionTagSettingsPresenter;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Services\ThemeDiscovery;
use App\Web\Services\TopbarPagesNotifier;
use App\Web\Templating\ViewRenderer;

/**
 * The save every scalar settings form posts to, and the single-key save behind the controls
 * that have no form.
 *
 * Each value reaches its one owning store after the checks in {@see saveScalarPage()}. The
 * pages render in their own controllers.
 */
final class SettingsSaveController
{
    private const string MINIMUM_LOG_LEVEL_KEY = 'minimum_log_level';

    private const string TASK_LOG_LEVEL_KEY = 'task_log_level';

    public function __construct(
        private readonly AppSettingsRepository       $appSettingsRepository,
        private readonly ViewRenderer                $viewRenderer,
        private readonly ResultHandler               $resultHandler,
        private readonly Logger                      $logger,
        private readonly ThemeDiscovery              $themeDiscovery,
        private readonly Config                      $config,
        private readonly ConfigJsonStore             $configJsonStore,
        private readonly MetadataSourcePrecedence    $metadataSourcePrecedence,
        private readonly RebuildTitleMetadataTaskLauncher   $rebuildTitleMetadataTaskLauncher,
        private readonly SettingsStoreReader         $settingsStoreReader,
        private readonly VersionTagSettingsPresenter $versionTagSettingsPresenter,
        // Only the Scanning save uses it, to resolve `@group` references while the user
        // is still looking at the field. It is injected rather than reached for, because
        // ScanExclusionPolicyFactory reads the same groups during a scan and both go
        // through the one service that owns built-in-plus-override merging.
        private readonly ExtensionGroupService       $extensionGroupService,
        private readonly EventRecorder               $eventRecorder,
        private readonly LibraryStatisticsCache      $libraryStatisticsCache,
        private readonly ToolLocator                 $toolLocator,
        private readonly ToolPathSettings            $toolPaths,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly LibraryListFolder $libraryListFolder,
        private readonly LibraryRootWriteVerifier $libraryRootWriteVerifier,
        private readonly ScheduleZoneRealigner $scheduleZoneRealigner,
        private readonly SettingsSearchIndex $settingLabels,
        private readonly AppFolderPlaces $appFolderPlaces,
        private readonly OnlinePresets $onlinePresets,
        private readonly TopbarPagesNotifier $topbarPages,
        private readonly ProviderMatchesNotifier $matchesChanged,
    ) {}

    /**
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function validateVersionTagFields(array $fields, Request $request): ?string
    {
        if (isset($fields['tasks.version_tag.prefix'])) {
            $prefix = Cast::toString($request->getInputParam('tasks.version_tag.prefix', ''));
            if (preg_match('/^[A-Za-z]{1,' . VersionTagStyleFactory::PREFIX_MAX_LENGTH . '}$/', $prefix) !== 1) {
                return 'Version tag prefix must be 1 to 8 letters.';
            }
        }

        if (isset($fields['tasks.version_tag.wrap'])) {
            $wrap = Cast::toString($request->getInputParam('tasks.version_tag.wrap', ''));
            if (VersionTagWrap::tryFrom($wrap) === null) {
                return 'Version tag wrap is not a recognized option.';
            }
        }

        if (isset($fields['tasks.version_tag.placement'])) {
            $placement = Cast::toString($request->getInputParam('tasks.version_tag.placement', ''));
            if (VersionTagPlacement::tryFrom($placement) === null) {
                return 'Version tag placement is not a recognized option.';
            }
        }

        return null;
    }

    /**
     * Load values for a list of setting keys from each key's owning store.
     *
     * @param string[] $keys
     * @return array<string, string>
     */
    private function loadSettingsForPage(array $keys): array
    {
        return $this->settingsStoreReader->loadForPage($keys);
    }

    /**
     * Persist one setting to its single owning store: config.json for a `file` key and
     * `app_settings` for a `db` key. Never both, because a dual write produces
     * per-key-inconsistent precedence and database restores that resurrect stale
     * infrastructure keys.
     *
     * @param array{type: string, category: string} $meta
     * @return Result<mixed>
     */
    private function persistSettingToItsStore(string $key, string $value, array $meta): Result
    {
        if ($this->settingsStoreReader->isFileBacked($key)) {
            return $this->persistSettingToConfigFile($key, $value, $meta['type']);
        }

        if ($key !== ScheduleZoneRealigner::SETTING) {
            $saved = $this->appSettingsRepository->upsertRaw($key, $value);
            if ($key === OnlinePresets::SETTING && $saved->isSuccess() && !Cast::toBool($value)) {
                $this->onlinePresets->forget();
            }

            return $saved;
        }

        // Every schedule's time of day follows this setting, so a new zone moves their due times.
        $zone = $this->scheduleZoneRealigner->zoneName();
        $saved = $this->appSettingsRepository->upsertRaw($key, $value);
        if ($saved->isFailure()) {
            return $saved;
        }
        $moved = $this->scheduleZoneRealigner->realignFrom($zone)->log($this->resultHandler, __METHOD__);

        return $moved->isSuccess() ? $saved : Result::databaseFailure(NameMark::fromStars('The *Timezone* was saved, and not every schedule moved to it. ') . ReaderMessage::of($moved))->withFailureReason(MessageAudience::Reader)->withCause($moved);
    }

    /**
     * Build the per-key metadata map needed by save routes, restricted to the keys the
     * request actually carried.
     *
     * The filter is the point. A save route that persists every key on its page, reading
     * each as `getInputParam($key, '')`, writes an empty string over any field the request
     * omitted. The page's own form omits every setting that did not change on it, which is
     * what keeps a tab left open from writing stale values over a change made elsewhere. A
     * single-key POST to /settings/general/save leaves trash_dir, temp_dir and
     * transcode_dir in config.json alone, and that is reachable from the API as well.
     *
     * A key that is present and empty is kept, because that is a user clearing a field, and
     * {@see Request::getInputParam()} tells the two apart with array_key_exists.
     *
     * @param string[] $keys
     * @return array<string, array{type: string, category: string}>
     */
    private function saveFieldsForPage(array $keys, ?Request $request = null): array
    {
        $fields = [];
        foreach ($keys as $key) {
            if ($request !== null && $request->getInputParam($key) === null) {
                continue;
            }

            $fields[$key] = [
                'type'     => SettingsRegistry::typeFor($key),
                'category' => SettingsRegistry::categoryFor($key),
            ];
        }
        return $fields;
    }

    /**
     * Records a line such as "Settings updated: 3 values changed on the General page", or
     * nothing at all.
     *
     * Comparing against the pre-save snapshot is the point. A save after Reset, or from an
     * API caller, posts every key on the page, and most of them hold the value already
     * stored, so counting the posted keys would overstate the change.
     *
     * @param array<string, string> $before values as they were before this save
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function recordSettingsChanged(string $pageLabel, array $before, array $fields, Request $request): void
    {
        $changed = count($this->changedKeys($before, $fields, $request));
        if ($changed === 0) {
            return;
        }

        $this->eventRecorder->record(EventType::SettingsChanged, sprintf(
            'Settings updated: %s changed on the %s page.',
            CountFormatter::withNoun($changed, 'value', 'values'),
            $pageLabel,
        ));
    }

    /**
     * The posted keys whose value differs from the one stored before this save.
     *
     * @param array<string, string> $before values as they were before this save
     * @param array<string, array{type: string, category: string}> $fields
     * @return list<string>
     */
    private function changedKeys(array $before, array $fields, Request $request): array
    {
        $changed = [];
        foreach (array_keys($fields) as $key) {
            $posted = $request->getInputParam($key);
            if ($posted !== null && Cast::toString($posted) !== ($before[$key] ?? '')) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /**
     * POST /settings/metadata/save is the Save button of the Metadata page, which writes every
     * change the page holds at once: its settings, Metadata Priority, and each field's own order.
     *
     * The orders are checked before anything is written, so a refused order leaves the settings
     * as they were too. Metadata Priority comes as `precedence`, the sources highest first joined
     * by commas, and a field's own order as `field_order[<field>]`, where a `-` comes before the
     * sources the field does not use and an empty value makes the field follow Metadata Priority.
     * The page posts only the orders that changed, and an order the store already holds counts as
     * no change.
     *
     * The merge does not run inline. It takes about 37 seconds on the reference library even
     * when it writes nothing, and PHP holds the session file lock for the whole request, so an
     * inline version freezes every other page in the browser. Rebuild Title Metadata is queued
     * once per Save instead, and only when an order or Use Original Title changed, because the
     * merged titles follow both. See {@see RebuildTitleMetadataTaskLauncher}.
     */
    public function saveMetadataPage(Request $request): Response
    {
        $orders = $this->postedMetadataOrders($request);
        if (is_string($orders)) {
            return Response::html($this->saveStatusHtml($orders, true));
        }

        $changedKeys = $this->storeScalarPage($request, SettingsPage::Metadata, 'Metadata');
        if (is_string($changedKeys)) {
            return Response::html($this->saveStatusHtml($changedKeys, true));
        }

        $ordersStored = $this->storeMetadataOrders($orders)->log($this->resultHandler, __METHOD__);
        if ($ordersStored->isFailure()) {
            $this->logger->warning('saveMetadataPage could not store an order: ' . $ordersStored->getMessage(), LogCategory::forClass(self::class));

            return Response::html($this->saveStatusHtml(NameMark::fromStars('*Metadata Priority* could not be saved. ') . ReaderMessage::of($ordersStored), true));
        }

        $message = 'Settings saved.';
        if ($ordersStored->getValue() === true || in_array('metadata.use_original_title', $changedKeys, true)) {
            $message .= ' ' . self::mergeNotice($this->rebuildTitleMetadataTaskLauncher->launch()->log($this->resultHandler, __METHOD__));
        }
        // The guard judges a series inside its merge, so a change of Specials Shown as Another
        // Episode merges the series with specials on a media server, which marks or clears them.
        if (in_array(EpisodeGuard::SPECIALS_SETTING, $changedKeys, true)) {
            $judged = $this->rebuildTitleMetadataTaskLauncher->launchForSpecialsJudgedAgain()->log($this->resultHandler, __METHOD__);
            $message .= $judged->isFailure()
                ? ' The specials could not be checked again now, so they are checked at the next scan. ' . ReaderMessage::of($judged)
                : ($judged->isNoOp() ? '' : ' Tabularr checks the specials of each series again in the background.');
        }

        return $this->scalarPageSaved(SettingsPage::Metadata, $changedKeys, $request, $message);
    }

    /**
     * The orders a Metadata page save carries, or the sentence that refuses them. A field whose
     * order is null follows Metadata Priority.
     *
     * @return array{main: list<MetadataSource>|null, fields: array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}|null>}|string
     */
    private function postedMetadataOrders(Request $request): array|string
    {
        $main = $request->getInputParam('precedence');
        $fields = [];
        $posted = $request->getInputParam('field_order');
        foreach (is_array($posted) ? $posted : [] as $field => $order) {
            $field = Cast::toString($field);
            if (!in_array($field, MetadataSourcePrecedence::fields(), true)) {
                $this->logger->notice('saveMetadataPage unknown field ' . $field, LogCategory::forClass(self::class));

                return 'No metadata field is called ' . $field . '.';
            }
            $values = self::orderValues($order);
            if ($values === []) {
                $fields[$field] = null;
                continue;
            }
            $sides = MetadataSourcePrecedence::sidesOf($values);
            if ($sides['used'] === []) {
                return MetadataSourcePrecedence::fieldLabel($field) . ' needs at least one source above Not Used.';
            }
            $fields[$field] = $sides;
        }

        return ['main' => $main === null ? null : MetadataSource::fromValues(self::orderValues($main)), 'fields' => $fields];
    }

    /**
     * An order posted as a comma list, or as a list of values by an older caller.
     *
     * @return list<string>
     */
    private static function orderValues(mixed $posted): array
    {
        $values = is_array($posted) ? $posted : explode(',', Cast::toString($posted));

        return array_values(array_filter(
            array_map(static fn(mixed $value): string => trim(Cast::toString($value)), $values),
            static fn(string $value): bool => $value !== '',
        ));
    }

    /**
     * Stores the posted orders and answers whether any stored order changed. Metadata Priority is
     * stored first, because a field's order that equals the main one is dropped rather than kept.
     *
     * @param array{main: list<MetadataSource>|null, fields: array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}|null>} $orders
     * @return Result<bool>
     */
    private function storeMetadataOrders(array $orders): Result
    {
        if ($orders['main'] === null && $orders['fields'] === []) {
            return Result::successWithBool(false);
        }
        $before = $this->storedMetadataOrders();
        if ($orders['main'] !== null) {
            $saved = $this->metadataSourcePrecedence->save($orders['main']);
            if ($saved->isFailure()) {
                return $saved;
            }
        }
        foreach ($orders['fields'] as $field => $sides) {
            $saved = $sides === null
                ? $this->metadataSourcePrecedence->resetField($field)
                : $this->metadataSourcePrecedence->saveField($field, $sides['used'], $sides['unused']);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return Result::successWithBool($before !== $this->storedMetadataOrders());
    }

    /**
     * Every stored order as plain values, for telling whether a save changed one.
     *
     * @return array{main: list<string>, fields: array<string, list<string>>, unused: array<string, list<string>>}
     */
    private function storedMetadataOrders(): array
    {
        return [
            'main'   => $this->metadataSourcePrecedence->resolveValues(),
            'fields' => $this->metadataSourcePrecedence->resolveFieldValues(),
            'unused' => array_map(MetadataSource::toValues(...), $this->metadataSourcePrecedence->resolveUnused()),
        ];
    }

    /**
     * What a save that queued Rebuild Title Metadata says about it.
     *
     * @param Result<mixed> $launched
     */
    private static function mergeNotice(Result $launched): string
    {
        return $launched->isSuccess()
            ? NameMark::fromStars('*Rebuild Title Metadata* is queued and applies it to every title.')
            : NameMark::fromStars('*Rebuild Title Metadata* could not be queued, so titles keep their values for now. ') . ReaderMessage::of($launched);
    }

    /**
     * POST /settings/media-table/save
     * Saves all fields on the Media Table settings page in one request.
     */
    public function saveMediaTablePage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::MediaTable, 'Media Table');
    }

    /**
     * Refuse a directory setting that names a folder which does not exist.
     *
     * A directory that is configured and missing is a fatal boot condition rather than a
     * degraded setting. `DirectoryValidator` marks it fatal, so on the CLI side every task
     * refuses before doing any work. A NAS operator who types a `trash_dir` that does not
     * exist yet gets a working install whose every task then answers that the trash
     * directory does not exist, including tasks that have nothing to do with trash.
     *
     * The field already shows a live status offering to create a directory that is not
     * there. That is advice, and this is the refusal. A library path is refused at save for
     * this reason and by this argument, and the two settings have no business differing.
     *
     * A temp, trash, or transcode folder that is a library's own folder or holds one is refused
     * too. One already set that way is asked about by nothing here, because a stale value must
     * not block a save of the page's other fields, and Settings, Status warns of it.
     *
     * Empty is always allowed. For every one of these keys, empty means the default applies
     * or the feature is off, which is a valid and common choice.
     *
     * @param list<string> $savedKeys The keys this save is actually writing.
     * @return string|null An error message naming the key and the path, or null when every
     *                     configured directory in this save exists.
     */
    private function firstMissingDirectory(Request $request, array $savedKeys): ?string
    {
        foreach (SettingsRegistry::DIRECTORY_SETTING_KEYS as $key) {
            if (!in_array($key, $savedKeys, true)) {
                continue;
            }

            $path = trim(Cast::toString($request->getInputParam($key, '')));
            if ($path === '') {
                continue;
            }
            // Asked first, from a child on a share, so a silent share refuses the save at once
            // rather than holding it for the mount's timeout.
            $exists = $this->rootGuard->directoryExists($path);
            if ($exists === null) {
                $this->logger->notice(sprintf('Refused to save %s="%s": its drive is not answering.', $key, LogText::path($path)), LogCategory::forClass(self::class));

                return sprintf(
                    'The drive that holds %s is not answering, so the folder could not be checked. '
                    . 'Save again once it is up, or leave the setting empty.',
                    $path,
                );
            }
            $boundary = AppFileBoundary::diskRefusal($path, $this->config);
            if ($boundary !== null) {
                $this->logger->notice('Refused to save ' . $key . ': ' . $boundary, LogCategory::forClass(self::class));

                return $boundary;
            }
            $place = AppFolder::tryFrom($key);
            $library = $place === null || $place->configured($this->config) === $path ? null : $this->appFolderPlaces->refusal($place, $path);
            if ($library !== null) {
                $this->logger->notice('Refused to save ' . $key . ': ' . LogText::name($library), LogCategory::forClass(self::class));

                return $library;
            }
            if ($exists) {
                continue;
            }

            $this->logger->notice(sprintf(
                'Refused to save %s="%s": the folder does not exist, and a configured '
                . 'folder that is missing stops every task at boot.',
                $key,
                LogText::path($path),
            ), LogCategory::forClass(self::class));

            return sprintf(
                'That folder does not exist: %s. Create it first with the "Create it" button '
                . 'beside the field, or leave the setting empty. A configured folder that '
                . 'is missing stops every task, not only the ones that use it.',
                $path,
            );
        }

        return null;
    }

    /**
     * The one save every settings page with a scalar form goes through: CSRF, the
     * present-keys filter, the missing-directory refusal, the page's own pre-persist
     * validator, then per-key bounds and log-level checks before each value reaches its
     * owning store.
     *
     * Every page routes through here, with no exceptions and no second copy. Five pages
     * that hand-rolled this loop each drifted from it in a different direction, and the
     * drift was invisible from the page itself. General never ran
     * {@see SettingsRegistry::intBoundError()}, so `memory.auto_release_idle_minutes`, whose
     * range is 5 to 480, was stored unchecked and the browser's `min` and `max` were the
     * only guard on a route reachable from the API. What a page needs of its own goes
     * through the three hooks below, {@see pageValidationProblem()},
     * {@see applySavedChanges()} and {@see saveSuffixHtml()}, which are small enough to
     * read in one screen and cannot grow a private copy of the loop.
     */
    private function saveScalarPage(Request $request, SettingsPage $page, string $label): Response
    {
        $changedKeys = $this->storeScalarPage($request, $page, $label);

        return is_string($changedKeys)
            ? Response::html($this->saveStatusHtml($changedKeys, true))
            : $this->scalarPageSaved($page, $changedKeys, $request, 'Settings saved.');
    }

    /**
     * Checks and stores the keys of the page that the request carries, and answers the keys whose
     * value changed, or the sentence that refuses the save before anything is stored.
     *
     * @return list<string>|string
     */
    private function storeScalarPage(Request $request, SettingsPage $page, string $label): array|string
    {
        $fields = $this->saveFieldsForPage($page->keys(), $request);
        $before = $this->loadSettingsForPage(array_keys($fields));

        $directoryError = $this->firstMissingDirectory($request, array_keys($fields));
        if ($directoryError !== null) {
            return $directoryError;
        }
        $pageProblem = $this->pageValidationProblem($page, $fields, $request);
        if ($pageProblem !== null) {
            return $pageProblem;
        }

        foreach ($fields as $key => $meta) {
            $value = Cast::toString($request->getInputParam($key, ''));
            if ($meta['type'] === 'int') {
                $error = SettingsRegistry::intBoundError($key, $value, $this->settingLabels->labelOf($key));
                if ($error !== null) {
                    return $error;
                }
            }
            if ($key === self::MINIMUM_LOG_LEVEL_KEY || $key === self::TASK_LOG_LEVEL_KEY) {
                $value = strtolower(trim($value));
                if (LogThreshold::tryFromName($value) === null) {
                    return 'Invalid log level: ' . $value;
                }
            }

            $saveResult = $this->persistSettingToItsStore($key, $value, $meta)->log($this->resultHandler, __METHOD__);
            if ($saveResult->isFailure()) {
                return ReaderMessage::of($saveResult);
            }
            if ($key === self::MINIMUM_LOG_LEVEL_KEY) {
                $this->logger->setPersistedThresholdByName($value);
            }
            if ($key === self::TASK_LOG_LEVEL_KEY) {
                $this->logger->setCaptureThresholdByName($value);
            }
        }

        $this->recordSettingsChanged($label, $before, $fields, $request);
        $changedKeys = $this->changedKeys($before, $fields, $request);
        $this->applySavedChanges($page, $changedKeys, $request);

        return $changedKeys;
    }

    /**
     * The answer to a save that stored everything: the status beside Save, what the page adds
     * after it, and the events that make the top bar and Metadata Matches follow a changed setting.
     *
     * @param list<string> $changedKeys
     */
    private function scalarPageSaved(SettingsPage $page, array $changedKeys, Request $request, string $message): Response
    {
        $saved = Response::html($this->saveStatusHtml($message, false) . $this->saveSuffixHtml($page, $request));

        // A page such as Scanning holds a feature's switch among its fields, and the top bar of
        // every open page and of the tab that saved follows a switch that moved, as after the
        // single save. A required provider decides which titles Needs Review counts, so the count
        // in the top bar of every open page follows it too.
        $events = [];
        if (array_filter($changedKeys, TopbarPagesNotifier::isTopbarSwitch(...)) !== []) {
            $this->topbarPages->changed();
            $events[] = TopbarPagesNotifier::EVENT;
        }
        if (array_intersect($changedKeys, RequiredProviders::KEYS) !== []) {
            $this->matchesChanged->changed();
            $events[] = ProviderMatchesNotifier::EVENT;
        }

        return $events === [] ? $saved : $saved->withHeader('HX-Trigger', implode(', ', $events));
    }

    /**
     * The pre-persist check a page needs on top of the shared ones, or null when it needs
     * none. This is the first of the three narrow extension points {@see saveScalarPage()}
     * offers.
     *
     * Seven pages have one. Each refuses a value while the user is still looking at the
     * field rather than letting whatever runs next discover it, which would be a malformed
     * glob hours into a scan, a version tag the renamer cannot build, task results kept
     * longer than the task record they belong to, a notification link to no address, a
     * working directory that is not there, a tool path the app refuses to run, a Plex
     * address it cannot use, or library lists written where a scan indexes them. The refusal text is the status line the user
     * reads, so it is returned rather than thrown.
     *
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function pageValidationProblem(SettingsPage $page, array $fields, Request $request): ?string
    {
        if ($page === SettingsPage::FileNaming) {
            return $this->validateVersionTagFields($fields, $request);
        }
        if ($page === SettingsPage::Tools) {
            $toolProblem = $this->firstRefusedToolPath($fields, $request);
            if ($toolProblem !== null) {
                return $toolProblem;
            }
        }
        if ($page === SettingsPage::Backups && isset($fields['library_list_dir'])) {
            $refusal = $this->libraryListFolder->refusal(trim($request->getStringInput('library_list_dir')));
            if ($refusal !== null) {
                $this->logger->notice('Refused to save library_list_dir: ' . $refusal, LogCategory::forClass(self::class));
                return $refusal;
            }
        }
        if ($page === SettingsPage::General && isset($fields[AppAddress::KEY])) {
            return AppAddress::problem($request->getStringInput(AppAddress::KEY));
        }
        if ($page === SettingsPage::Metadata && isset($fields[PlexProviderGate::HOST_SETTING])) {
            $host = rtrim(trim($request->getStringInput(PlexProviderGate::HOST_SETTING)), '/');
            if ($host !== '') {
                $hostProblem = PlexProviderSettingsController::baseProblem($host);
                if ($hostProblem !== null) {
                    return 'Address for Plex: ' . $hostProblem;
                }
            }
        }
        if ($page === SettingsPage::Tasks) {
            $workingDirectoryProblem = $this->workingDirectoryProblem(
                isset($fields['temp_placement']) ? $request->getStringInput('temp_placement') : null,
                isset($fields['temp_dir']) ? $request->getStringInput('temp_dir') : null,
            );
            if ($workingDirectoryProblem !== null) {
                return $workingDirectoryProblem;
            }
            $retentionProblem = $this->retentionOrderProblem(
                isset($fields['tasks.prune.noop_age_days']) ? $request->getStringInput('tasks.prune.noop_age_days') : null,
                isset($fields['tasks.prune.age_days']) ? $request->getStringInput('tasks.prune.age_days') : null,
                isset($fields['jobs.prune.age_days']) ? $request->getStringInput('jobs.prune.age_days') : null,
            );
            if ($retentionProblem !== null) {
                return $retentionProblem;
            }
        }
        if ($page === SettingsPage::Tasks && isset($fields['tasks.file_use.encoder_sibling_prefix'])) {
            $prefix = Cast::toString($request->getInputParam('tasks.file_use.encoder_sibling_prefix', ''));
            if (!DotSiblingProbe::validPrefix($prefix)) {
                return NameMark::fromStars('*Encoder Prepended Character* must be one valid filename character.');
            }
        }
        if ($page === SettingsPage::Tasks && isset($fields['tasks.file_use.processing_scope'])
            && EncoderQueueScope::tryFrom($request->getStringInput('tasks.file_use.processing_scope')) === null) {
            return NameMark::fromStars('*Encoder Queue Check* is not a recognized option.');
        }
        if ($page === SettingsPage::Scanning && isset($fields[DetailedMediaInfoMode::SETTING])
            && DetailedMediaInfoMode::tryFrom($request->getStringInput(DetailedMediaInfoMode::SETTING)) === null) {
            return NameMark::fromStars('*Detailed MediaInfo* is not a recognized option.');
        }
        if ($page === SettingsPage::Scanning && isset($fields[SpeechCheckSetting::KEY])
            && SpeechCheckSetting::tryFrom($request->getStringInput(SpeechCheckSetting::KEY)) === null) {
            return NameMark::fromStars('*Check New Subtitles Against the Audio* is not a recognized option.');
        }
        if ($page === SettingsPage::Tasks && isset($fields['tasks.hard_link_policy'])
            && HardLinkPolicy::tryFrom($request->getStringInput('tasks.hard_link_policy')) === null) {
            return NameMark::fromStars('*Hard-Linked Files* is not a recognized option.');
        }
        if ($page === SettingsPage::General && isset($fields[FinishedOutput::SETTING])
            && FinishedOutput::tryFrom($request->getStringInput(FinishedOutput::SETTING)) === null) {
            return NameMark::fromStars('*Finished Output* is not a recognized option.');
        }
        if ($page === SettingsPage::Tasks && isset($fields['tasks.health_dismiss_review'])
            && HealthDismissReview::tryFrom($request->getStringInput('tasks.health_dismiss_review')) === null) {
            return NameMark::fromStars('*Dismiss Action* is not a recognized option.');
        }
        if ($page !== SettingsPage::Scanning) {
            return null;
        }

        // A pattern is refused here, while the user is still looking at the field, rather
        // than discovered mid-scan hours later. The scan stays failure-safe either way,
        // because ScanExclusionPolicyFactory drops an unusable pattern with a warning, but
        // that is the backstop for a hand-edited row rather than the way anyone should
        // learn they typed an unclosed bracket.
        $patternProblem = $this->firstExclusionPatternProblem($fields, $request);
        if ($patternProblem !== null) {
            $this->logger->notice('Rejected library exclusion pattern: ' . $patternProblem, LogCategory::forClass(self::class));
            return $patternProblem;
        }

        // The same applies to a `@group` that names nothing. It matters most in an "Only
        // these extensions" field, where an unknown group resolves to an empty only-list,
        // so the rule reads as configured and narrows nothing.
        $groupProblem = $this->firstUnknownExtensionGroupProblem($fields, $request);
        if ($groupProblem !== null) {
            $this->logger->notice('Rejected library extension list: ' . $groupProblem, LogCategory::forClass(self::class));
            return $groupProblem;
        }

        return null;
    }

    /**
     * The sentence refusing the first tool path this save changes, or null.
     *
     * A value already in config.json is not asked, because it stops running by itself if the rule
     * refuses it, and a stale value must not block a save of the page's other fields.
     *
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function firstRefusedToolPath(array $fields, Request $request): ?string
    {
        foreach (ExternalTool::cases() as $tool) {
            if (!isset($fields[$tool->settingKey()])) {
                continue;
            }

            $posted = ToolPathSettings::normalize($request->getStringInput($tool->settingKey()));
            if ($posted === $this->toolPaths->configured($tool)) {
                continue;
            }

            $refusal = $this->toolLocator->refusal($tool, $posted);
            if ($refusal !== null) {
                $this->logger->notice('Refused to save ' . $tool->settingKey() . ': ' . $refusal, LogCategory::forClass(self::class));

                return $refusal;
            }
        }

        return null;
    }

    /**
     * Refuses Custom Directory with no Temp Directory, which leaves every task that writes a
     * file with nowhere to write it. The placement deliberately has no fallback folder, as
     * OutputTempPathProvider says. A value this save does not carry is read from its store.
     */
    private function workingDirectoryProblem(?string $placement, ?string $tempDir): ?string
    {
        if ($placement === null && $tempDir === null) {
            return null;
        }
        $placement ??= $this->config->fileSettingString('temp_placement');
        $tempDir ??= $this->config->fileSettingString('temp_dir');
        if (TempPlacement::fromSetting($placement) !== TempPlacement::Custom || trim($tempDir) !== '') {
            return null;
        }

        return NameMark::fromStars('*Custom Folder* needs a *Temp Folder*. Choose a folder, or set *Working File Location* back to *Beside the File*.');
    }

    /**
     * Refuses a no-op period longer than the result period, and a result period longer than
     * the record period.
     *
     * Any value may arrive alone, from the single-key route or a page that posted some of
     * them, so a missing one is read from its store. Bounds are checked first, because the
     * comparison means nothing for a value the registry refuses anyway.
     */
    private function retentionOrderProblem(?string $noopDays, ?string $runDays, ?string $recordDays): ?string
    {
        if ($noopDays === null && $runDays === null && $recordDays === null) {
            return null;
        }
        foreach (['tasks.prune.noop_age_days' => $noopDays, 'tasks.prune.age_days' => $runDays, 'jobs.prune.age_days' => $recordDays] as $key => $value) {
            if ($value === null) {
                continue;
            }
            $boundError = SettingsRegistry::intBoundError($key, $value, $this->settingLabels->labelOf($key));
            if ($boundError !== null) {
                return $boundError;
            }
        }

        $noopRetention = $noopDays !== null ? Cast::toInt($noopDays) : $this->config->settingInt('tasks.prune.noop_age_days');
        $runRetention = $runDays !== null ? Cast::toInt($runDays) : $this->config->settingInt('tasks.prune.age_days');
        $recordRetention = $recordDays !== null ? Cast::toInt($recordDays) : $this->config->settingInt('jobs.prune.age_days');
        if ($noopRetention > $runRetention) {
            return $this->settingLabels->labelOf('tasks.prune.noop_age_days') . ' must not be longer than ' . $this->settingLabels->labelOf('tasks.prune.age_days') . '.';
        }
        if ($runRetention > $recordRetention) {
            return $this->settingLabels->labelOf('tasks.prune.age_days') . ' must not be longer than ' . $this->settingLabels->labelOf('jobs.prune.age_days') . '.';
        }

        return null;
    }

    /**
     * What a page does after every value is stored, given the keys whose value changed.
     * This is the second extension point, and it starts no work of its own.
     *
     * Scanning uses it. A change to the enrichment rules moves which files count as missing
     * mediainfo, so the stored statistics are marked stale, and the library panel
     * recalculates them on its next visit.
     *
     * General uses it when Library Access turns to Read and Write. Every library root is
     * probed once then, as a Libraries page save probes its path, so Status is current from
     * that moment. The posted value decides, because this request's Config still holds the
     * old one, as {@see libraryAccessOobHtml()} explains.
     *
     * @param list<string> $changedKeys
     */
    private function applySavedChanges(SettingsPage $page, array $changedKeys, Request $request): void
    {
        if ($page === SettingsPage::General
            && in_array(LibraryAccessLink::SETTING, $changedKeys, true)
            && !Cast::toBool($request->getInputParam(LibraryAccessLink::SETTING, ''))) {
            $this->libraryRootWriteVerifier->verifyEveryRoot();

            return;
        }

        if ($page !== SettingsPage::Scanning
            || array_intersect($changedKeys, ScanExclusionPolicyFactory::ENRICHMENT_RULE_KEYS) === []) {
            return;
        }

        $this->libraryStatisticsCache->markAllStale()->log($this->resultHandler, __METHOD__);
    }

    /**
     * HTML appended after the "Settings saved." strip. This is the third extension point,
     * and the only thing a page may add to a successful save's response.
     *
     * Two pages use it, and both send markup rather than status text. File Naming re-renders
     * its out-of-bounds warning from the values just stored, and General sends the theme and
     * the read-only indicator, so the page the reader is looking at follows the setting they
     * just changed. Everything else about the response is the same sentence on every page.
     */
    private function saveSuffixHtml(SettingsPage $page, Request $request): string
    {
        if ($page === SettingsPage::FileNaming) {
            return $this->versionTagSettingsPresenter->warningOobHtml($this->loadSettingsForPage($page->keys()));
        }
        if ($page !== SettingsPage::General) {
            return '';
        }

        return $this->themeOobHtml($request) . $this->libraryAccessOobHtml($request) . $this->webServerRunningOobHtml($request);
    }

    /**
     * The sentences under Web Workers and PHP Threads, out of band, so a save that changes one
     * says at once what the running server keeps until it restarts, and a save back to the
     * running number clears it.
     *
     * The number after a restart is read from config.json after the write, as the page reads it
     * for its fields, because both keys are `store=file` and the Config this request booted with
     * still holds the old value, as {@see libraryAccessOobHtml()} explains. An environment variable
     * that decides a number wins over it, as at the next start. A save that posts neither key
     * changes neither, so it sends nothing.
     */
    private function webServerRunningOobHtml(Request $request): string
    {
        if ($request->getStringInputIfSent(WebServerSize::WORKERS_SETTING) === null
            && $request->getStringInputIfSent(WebServerSize::THREADS_SETTING) === null) {
            return '';
        }
        $saved = $this->loadSettingsForPage([WebServerSize::WORKERS_SETTING, WebServerSize::THREADS_SETTING]);
        $next = WebServerSize::fromSaved(
            $saved[WebServerSize::WORKERS_SETTING] ?? SettingsRegistry::defaultFor(WebServerSize::WORKERS_SETTING),
            $saved[WebServerSize::THREADS_SETTING] ?? SettingsRegistry::defaultFor(WebServerSize::THREADS_SETTING),
        );
        $started = StartedWebServerSize::fromServer($_SERVER);

        return $this->viewRenderer->render('partials/settings/general/web-server-running.php', [
            'runningId' => 'web-server-workers-running',
            'sentence'  => $started->workersSentence($next->workers),
            'oob'       => true,
        ]) . $this->viewRenderer->render('partials/settings/general/web-server-running.php', [
            'runningId' => 'web-server-threads-running',
            'sentence'  => $started->threadsSentence($next->phpThreads),
            'oob'       => true,
        ]);
    }

    /**
     * The theme this save stored, out of band, so the page it was made from follows it.
     *
     * The theme and dateFormatter template globals are rebuilt from freshly hydrated Config
     * on every request (WebRuntimeBootstrapper::beginRequest), and this save has bumped the
     * APP_SETTINGS cache namespace, so the change takes effect on the next request in this
     * and every other worker, and no per-save global re-sync is needed. This is only so the
     * current page does not wait for that next request.
     *
     * The swapped element is all that goes out. `app/theme-switch` reads it and writes the
     * attribute on `<html>` from it, because a script sent instead would be an inline script
     * in a response, which the Content Security Policy refuses. The nonce that would admit
     * one belongs to the document rather than to the response that arrives later, so a
     * script here is refused however it is written and the page keeps its old theme until
     * the next navigation.
     */
    private function themeOobHtml(Request $request): string
    {
        $themeValue = Cast::toString($request->getInputParam('general.theme', ''));
        if ($themeValue === '' || !$this->themeDiscovery->isValidTheme($themeValue)) {
            return '';
        }

        return $this->viewRenderer->render('partials/settings/general/applied-theme.php', [
            'appliedTheme' => $themeValue,
            'oob'          => true,
        ]);
    }

    /**
     * The topbar's read-only indicator, out of band.
     *
     * The value is the one this request posted rather than
     * {@see \App\Core\Files\WritePolicy::isReadOnly()}, because `library_read_only` is a
     * `store=file` key and the Config this request booted with is refreshed from config.json by
     * the next request, not by the write above. So the policy would state the setting the user
     * just left, and the corner would keep its old answer until the next navigation, which is
     * the defect this exists to fix.
     *
     * The swapped element is all that goes out. `app/library-access` reads it and writes the
     * body attribute from it, because a script sent with it would be an inline script in a
     * response, which the Content Security Policy refuses.
     */
    private function libraryAccessOobHtml(Request $request): string
    {
        $posted = Cast::toString($request->getInputParam('library_read_only', ''));
        if ($posted === '') {
            return '';
        }

        return $this->viewRenderer->render('partials/topbar-library-access.php', [
            'libraryReadOnly' => Cast::toBool($posted),
            'oob'             => true,
        ]);
    }

    public function saveSubtitlesPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Subtitles, 'Subtitles');
    }

    /**
     * POST /settings/subtitles/add-string, which Always Keep and Always Remove in Edit Subtitles
     * send: adds the cue's text, `text`, to the list `list` names on Settings, Subtitles, unless
     * the list holds it in any case, and answers with the sentence the toast shows.
     */
    public function addSubtitleString(Request $request): Response
    {
        $list = $request->getStringInput('list');
        $text = trim($request->getStringInput('text'));
        $key = match ($list) {
            SubtitleCleaningOptions::STRINGS_TO_KEEP => SavedCleaningStrings::KEEP_SETTING,
            SubtitleCleaningOptions::STRINGS_TO_REMOVE => SavedCleaningStrings::REMOVE_SETTING,
            default => '',
        };
        if ($key === '' || $text === '') {
            return Response::json(['ok' => false, 'message' => 'Choose a cue whose text to add.'], 422);
        }
        $name = $key === SavedCleaningStrings::KEEP_SETTING ? 'Strings to Keep' : 'Strings to Remove';
        $before = $this->config->settingString($key);
        $after = SavedCleaningStrings::adding($before, $text);
        if (SavedCleaningStrings::lines($after) === SavedCleaningStrings::lines($before)) {
            return Response::json(['ok' => true, 'message' => $name . ' on ' . NameMark::of(SettingsPath::Subtitles->value) . ' already holds “' . $text . '”.']);
        }
        if ($after !== $before) {
            $saved = $this->appSettingsRepository->upsertRaw($key, $after)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Response::json(['ok' => false, 'message' => $name . ' could not be saved. ' . ReaderMessage::of($saved)], 500);
            }
            $this->eventRecorder->record(EventType::SettingsChanged, NameMark::fromStars('Settings updated: 1 value changed on the *Subtitles* page.'));
        }

        return Response::json(['ok' => true, 'message' => 'Added “' . $text . '” to ' . $name . ' on ' . NameMark::of(SettingsPath::Subtitles->value) . '.']);
    }

    public function saveFileNamingPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::FileNaming, 'File Naming');
    }

    public function saveToolsPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Tools, 'Media Tools');
    }

    public function saveBackupsPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Backups, 'Backups');
    }

    public function saveEventsPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Events, 'Events');
    }

    public function saveLogsPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Logs, 'Logs');
    }

    /**
     * `trash_dir` is one of the keys {@see firstMissingDirectory()} checks, so a mistyped
     * path is refused here rather than discovered by the next task that tries to trash
     * something. That check is inside the shared handler, and this page adds nothing.
     */
    public function saveTrashPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Trash, 'Trash');
    }

    /**
     * POST /settings/general/save
     *
     * The shared handler applies the registry bounds, so a save from the API or from the
     * topbar memory widget's auto-release toggle is held to the 5-480 that
     * `memory.auto_release_idle_minutes` declares, not to the browser's `min`/`max` alone.
     */
    public function saveGeneralPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::General, 'General');
    }

    /**
     * POST /settings/path-translation/save
     *
     * Persists the map from client root to server path into config.json's
     * `path_mappings.client_mounts`. It is a repeating list rather than one of the scalar
     * registry settings, so it has its own route, and it is still a
     * config.json-owned setting. It goes through ConfigJsonStore, which bumps CONFIG_GLOBAL
     * so every worker re-reads the map on its next request, and never touches app_settings.
     *
     * Rows are validated the way
     * {@see \App\Config\Loading\ConfigNormalizer::normalizeMountMap()} validates them, and here
     * a malformed row is reported to the user rather than dropped, because the user typed it.
     */
    public function savePathTranslation(Request $request): Response
    {
        $rawPrefixes = $request->getInputParam('client_prefix', []);
        $rawServerPaths = $request->getInputParam('server_path', []);
        $filesystemValue = strtolower(trim(Cast::toString($request->getInputParam(
            'client_filesystem',
            SettingsRegistry::CONFIG_DEFAULT_CLIENT_FILESYSTEM,
        ))));
        $clientFilesystem = ClientFilesystem::tryFrom($filesystemValue);
        if ($clientFilesystem === null) {
            return Response::html($this->saveStatusHtml(NameMark::fromStars('*Client Filesystem* must be Windows or Linux / macOS.'), true));
        }
        $prefixes = is_array($rawPrefixes) ? $rawPrefixes : [];
        $serverPaths = is_array($rawServerPaths) ? $rawServerPaths : [];

        $mounts = [];
        $seenRoots = [];
        foreach ($prefixes as $index => $rawPrefix) {
            $prefix = $clientFilesystem->normalizeRoot(Cast::toString($rawPrefix));
            $serverPath = trim(Cast::toString($serverPaths[$index] ?? ''));

            // A wholly blank row is how a user clears one, so skip it without complaint.
            if ($prefix === '' && $serverPath === '') {
                continue;
            }
            if (!$clientFilesystem->acceptsRoot($prefix)) {
                $example = $clientFilesystem === ClientFilesystem::Windows
                    ? 'a drive or UNC root, e.g. "Z:" or "\\\\nas\\media"'
                    : 'an absolute path starting with "/", e.g. "/mnt/media"';
                return Response::html($this->saveStatusHtml(
                    'Client root must be ' . $example . ', but got "' . $prefix . '".',
                    true,
                ));
            }
            $normalizedPath = PathNormalizer::normalize($serverPath);
            if (!PathNormalizer::isAbsolute($normalizedPath)) {
                return Response::html($this->saveStatusHtml(
                    'Server path for "' . $prefix . '" must be absolute.',
                    true,
                ));
            }
            // Duplicates compare with the client filesystem's case semantics: on a
            // Windows client "Z:/Media" and "z:/MEDIA" are the same root, and letting
            // both in would make mapClientToServer() resolve them by config order.
            $rootKey = $clientFilesystem->comparisonKey($prefix);
            if (array_key_exists($rootKey, $seenRoots)) {
                return Response::html($this->saveStatusHtml('Duplicate client root "' . $prefix . '".', true));
            }

            $seenRoots[$rootKey] = true;
            $mounts[$prefix] = $normalizedPath;
        }

        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($clientFilesystem, $mounts): array {
                $pathMappings = (array) ($document['path_mappings'] ?? []);
                $pathMappings['client_filesystem'] = $clientFilesystem->value;
                $pathMappings['client_mounts'] = $mounts;
                $document['path_mappings'] = $pathMappings;
                return $document;
            },
        )->log($this->resultHandler, __METHOD__);

        if ($mutateResult->isFailure()) {
            return Response::html($this->saveStatusHtml(ReaderMessage::of($mutateResult), true));
        }

        return Response::html($this->saveStatusHtml(sprintf('Saved %s.', CountFormatter::withNoun(count($mounts), 'path mapping', 'path mappings')), false));
    }

    /**
     * POST /settings/task-config/save
     * Saves all fields on the Task Config settings page in one request.
     */
    public function saveTaskConfigPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Tasks, 'Tasks');
    }

    /**
     * POST /settings/database/save
     * Saves all fields on the Database settings page in one request.
     *
     * The page declares no directory key, so the shared handler's missing-directory
     * refusal is a no-op here. It walks a fixed list and finds none of it in this save.
     */
    public function saveDatabasePage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Database, 'Database');
    }

    /**
     * POST /settings/scanning/save
     * Saves the global scan policy rows in one request.
     *
     * The exclusion patterns and `@group` references are refused before anything is
     * persisted, through {@see pageValidationProblem()}.
     */
    public function saveScanningPage(Request $request): Response
    {
        return $this->saveScalarPage($request, SettingsPage::Scanning, 'Scanning');
    }

    /**
     * The first unusable glob in either exclusion-pattern field, worded for the save
     * status line, or null when both fields are fine.
     *
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function firstExclusionPatternProblem(array $fields, Request $request): ?string
    {
        $patternKeys = [
            'library.exclude.ignore_patterns'    => 'Indexing Scope',
            'library.exclude.no_enrich_patterns' => 'MediaInfo and Matching',
        ];

        foreach ($patternKeys as $key => $label) {
            if (!isset($fields[$key])) {
                continue;
            }

            $raw = Cast::toString($request->getInputParam($key, ''));
            foreach (ExtensionListParser::parsePatterns($raw) as $pattern) {
                $problem = GlobPattern::validate($pattern);
                if ($problem !== null) {
                    return sprintf(NameMark::fromStars('*Exclude Path Patterns* under %s holds "%s", which cannot be used: %s'), $label, $pattern, $problem);
                }
            }
        }

        return null;
    }

    /**
     * The first `@group` reference in an extension field that names no extension group,
     * worded for the save status line, or null when all four fields resolve.
     *
     * It is refused on save because the two directions fail differently and one fails with
     * no sign of it. An unknown group in an "Exclude Extensions" field excludes nothing,
     * and in an "Only These Extensions" field it leaves the only-list empty, which the policy
     * reads as every extension. The user then sees a configured rule doing nothing, with no
     * error anywhere. {@see \App\Library\Exclusions\ScanExclusionPolicyFactory}
     * keeps its warn-and-carry-on backstop for values that arrive by another route, such as
     * a hand-edited row or a restored bundle, because a scan must never die and never fail
     * closed on a settings value.
     *
     * @param array<string, array{type: string, category: string}> $fields
     */
    private function firstUnknownExtensionGroupProblem(array $fields, Request $request): ?string
    {
        $extensionKeys = [
            'library.index.only_extensions'        => ['Indexing Scope', 'Only These Extensions'],
            'library.exclude.ignore_extensions'    => ['Indexing Scope', 'Exclude Extensions'],
            'library.enrich.only_extensions'       => ['MediaInfo and Matching', 'Only These Extensions'],
            'library.exclude.no_enrich_extensions' => ['MediaInfo and Matching', 'Exclude Extensions'],
        ];

        $groups = null;
        foreach ($extensionKeys as $key => [$section, $field]) {
            if (!isset($fields[$key])) {
                continue;
            }

            $raw = Cast::toString($request->getInputParam($key, ''));
            // No `@` in any of the four fields means no group lookup, which is the shape
            // the policy factory keeps, where configuring nothing costs nothing.
            if (!str_contains($raw, '@')) {
                continue;
            }

            $groups ??= $this->extensionGroupService->getMergedGroups();

            $unknown = [];
            ExtensionListParser::parse($raw, $groups, $unknown);
            if ($unknown !== []) {
                return sprintf(
                    '%s under %s names an extension group that does not exist: %s',
                    $field,
                    $section,
                    implode(', ', array_map(static fn(string $name): string => '@' . $name, array_unique($unknown))),
                );
            }
        }

        return null;
    }

    private function saveStatusHtml(string $message, bool $isError): string
    {
        return InlineStatus::html($message, $isError ? StatusTone::Error : StatusTone::Success, fade: !$isError);
    }

    /**
     * POST /settings/save is the single-key endpoint for the controls with no page form
     * behind them, which are the Show-advanced switch and the Schedules page's startup
     * toggle.
     *
     * The key must be one {@see SettingsRegistry} declares in `app_settings`, and its `type`
     * and `category` come from that declaration rather than from the request. Accepting any
     * key and storing it with whatever `value_type` and `category` the client posts is a way
     * to write arbitrary rows into `app_settings` under a type nothing reads back correctly.
     * It also applies no bounds, so an int key saved that way skips the min and max every page
     * form enforces. A `store=file` key is refused, because config.json holds what the page
     * that owns a key validates, such as the login settings, and what no page may change, such
     * as the script task master switch and the update feed.
     *
     * Both fields are still accepted so existing callers need no change, because the form
     * partial and the JS post them, and they are ignored in favor of the registry. A caller
     * whose posted category disagrees with the registry writes the row under a category the
     * settings pages do not read.
     */
    public function save(Request $request): Response
    {
        $key = trim($request->getStringInput('key'));
        $value = $request->getStringInput('value');

        if ($key === '') {
            $this->logger->notice('save missing key', LogCategory::forClass(self::class));
            return ApiResponder::error('Missing key', 400, 'validation_error', ['field' => 'key']);
        }

        $definition = SettingsRegistry::definitions()[$key] ?? null;
        if ($definition === null || ($definition['internal'] ?? false)) {
            $this->logger->notice('save refused unknown or internal key=' . $key, LogCategory::forClass(self::class));
            return ApiResponder::error('Unknown setting key', 400, 'validation_error', ['field' => 'key']);
        }

        if ($definition['store'] === SettingsRegistry::STORE_FILE) {
            $this->logger->notice('save refused config.json key=' . $key, LogCategory::forClass(self::class));
            return ApiResponder::error('This setting cannot be saved here', 400, 'validation_error', ['field' => 'key']);
        }

        $type = $definition['type'];
        $category = $definition['category'];

        if ($type === 'int') {
            $boundError = SettingsRegistry::intBoundError($key, $value, $this->settingLabels->labelOf($key));
            if ($boundError !== null) {
                $this->logger->notice('save out-of-bounds ' . $boundError, LogCategory::forClass(self::class));
                return ApiResponder::error($boundError, 400, 'validation_error', ['field' => 'value']);
            }
        }

        $retentionProblem = $this->retentionOrderProblem(
            $key === 'tasks.prune.noop_age_days' ? $value : null,
            $key === 'tasks.prune.age_days' ? $value : null,
            $key === 'jobs.prune.age_days' ? $value : null,
        );
        if ($retentionProblem !== null) {
            $this->logger->notice('save rejected retention: ' . $retentionProblem, LogCategory::forClass(self::class));
            return ApiResponder::error($retentionProblem, 400, 'validation_error', ['field' => 'value']);
        }

        $saveResult = $this->persistSettingToItsStore($key, $value, ['type' => $type, 'category' => $category])
            ->log($this->resultHandler, __METHOD__);
        if ($saveResult->isFailure()) {
            $this->logger->warning('save failed key=' . $key . ' error=' . $saveResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($saveResult), 500, 'settings_save_failed');
        }

        // The merged titles follow this setting, as they follow Metadata Priority.
        $says = $key === 'metadata.use_original_title' ? 'Setting saved. ' . self::mergeNotice($this->rebuildTitleMetadataTaskLauncher->launch()->log($this->resultHandler, __METHOD__)) : 'Setting saved.';
        // A feature's switch decides which pages the top bar shows, so every open page's bar follows.
        $featureSwitch = TopbarPagesNotifier::isTopbarSwitch($key);
        if ($featureSwitch) {
            $this->topbarPages->changed();
        }

        if ($request->wantsJson()) {
            return ApiResponder::ok();
        }
        $saved = Response::html('<div class="table-meta">' . \App\Web\Presenters\ViewEscape::escape($says) . '</div>');

        // A required provider decides which titles Needs Review counts, so the top bar count of every
        // open page follows, and the tab that turned a feature on or off fetches its bar at once, with
        // Mercure or without.
        return match (true) {
            in_array($key, RequiredProviders::KEYS, true) => $this->matchesChanged->answer($saved),
            $featureSwitch => $saved->withHeader('HX-Trigger', TopbarPagesNotifier::EVENT),
            default => $saved,
        };
    }

    /**
     * Write a file-backed setting into config.json's `global_config`, via the single
     * config.json writer ({@see ConfigJsonStore}), which bumps CONFIG_GLOBAL so every
     * worker re-reads the file. Callers route here through
     * {@see persistSettingToItsStore()}, and this method does not decide ownership.
     *
     * @return Result<mixed>
     */
    private function persistSettingToConfigFile(string $key, string $value, string $valueType): Result
    {
        $configPath = $this->config->getConfigJsonPath();

        $normalizedResult = $this->normalizeSettingValueForConfig($key, $value, $valueType);
        if ($normalizedResult->isFailure()) {
            return $normalizedResult;
        }
        $normalizedValue = $normalizedResult->getValue()['value'] ?? $value;

        $mutateResult = $this->configJsonStore->mutate(
            $configPath,
            static function (array $document) use ($key, $normalizedValue): array {
                $globalConfig = (array) ($document['global_config'] ?? []);
                $globalConfig[$key] = $normalizedValue;
                $document['global_config'] = $globalConfig;
                return $document;
            },
        );
        if ($mutateResult->isFailure()) {
            return $mutateResult;
        }

        return Result::success('Persisted setting key=' . $key . ' to config.json.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */
    private function normalizeSettingValueForConfig(string $key, string $value, string $valueType): Result
    {
        $normalizedType = strtolower(trim($valueType));

        // An auto-capable key may store the sentinel instead of a value of its declared
        // type, and it is written to config.json as the string "auto". The type branches
        // below otherwise reject it as an invalid integer setting value, and the save fails
        // on the app's own default.
        if (SettingsRegistry::isAutoValue($key, $value)) {
            return Result::successWithArray(
                ['value' => SettingsRegistry::AUTO],
                'Setting key=' . $key . NameMark::fromStars(' set to *Automatic*.'),
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($normalizedType === 'bool' || $normalizedType === 'boolean') {
            $v = strtolower(trim($value));
            if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
                return Result::successWithArray(['value' => true], 'Normalized bool setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
                return Result::successWithArray(['value' => false], 'Normalized bool setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            return Result::invalidArgumentFailure('Invalid boolean setting value: ' . $value, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        if ($normalizedType === 'int' || $normalizedType === 'integer') {
            if (!is_numeric($value)) {
                return Result::invalidArgumentFailure('Invalid integer setting value: ' . $value, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['value' => (int) $value], 'Normalized int setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($normalizedType === 'float') {
            if (!is_numeric($value)) {
                return Result::invalidArgumentFailure('Invalid float setting value: ' . $value, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['value' => (float) $value], 'Normalized float setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($normalizedType === 'json') {
            $decoded = RequestJson::decodeValue($value, $jsonError);
            if ($jsonError !== null) {
                return Result::invalidJsonFailure('Invalid JSON setting value: ' . $jsonError, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['value' => $decoded], 'Normalized JSON setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['value' => $value], 'Normalized string setting value.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
