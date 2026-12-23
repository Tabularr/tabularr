<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\SettingsRegistry;
use App\Core\Database\IdSequenceFloor;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V100TagCatalogTitleCounts;
use App\Core\Database\Migration\Steps\V101TagArchiveReason;
use App\Core\Database\Migration\Steps\V102TagSyncScheduleRows;
use App\Core\Database\Migration\Steps\V103TagFormerLinks;
use App\Core\Database\Migration\Steps\V104TagSyncCreationSource;
use App\Core\Database\Migration\Steps\V105TagGroupAppearance;
use App\Core\Database\Migration\Steps\V106LibraryKind;
use App\Core\Database\Migration\Steps\V107PreserveUngroupedTagAppearance;
use App\Core\Database\Migration\Steps\V108ScheduleIntervalMode;
use App\Core\Database\Migration\Steps\V109MetadataMergeDebts;
use App\Core\Database\Migration\Steps\V82CleanSubtitlesTaskId;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\Migration\Steps\V84StagedOutputReviewReason;
use App\Core\Database\Migration\Steps\V85MediaManagerStoredIdentifiers;
use App\Core\Database\Migration\Steps\V86MediaManagerSatellites;
use App\Core\Database\Migration\Steps\V87MediaManagerStoredLabels;
use App\Core\Database\Migration\Steps\V88RetiredRuntimeCaches;
use App\Core\Database\Migration\Steps\V89ConfigurationTables;
use App\Core\Database\Migration\Steps\V90IdentitySchemaNames;
use App\Core\Database\Migration\Steps\V91RetiredRepairMarkers;
use App\Core\Database\Migration\Steps\V92SatelliteSchema;
use App\Core\Database\Migration\Steps\V93TaskIdRenames;
use App\Core\Database\Migration\Steps\V94JobTables;
use App\Core\Database\Migration\Steps\V95TitleDetails;
use App\Core\Database\Migration\Steps\V96RemainingSchemaNames;
use App\Core\Database\Migration\Steps\V97CaseVariantPeople;
use App\Core\Database\Migration\Steps\V98MediaManagerFileCustomFormats;
use App\Core\Database\Migration\Steps\V99TitleTagSyncTables;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFreeSpace;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * The thin runner that brings the main library database to the current schema version, attaches
 * the sibling runtime.db and ensures the main database's cache tables. It is the single entry
 * point for all schema work.
 *
 * The DDL is split by lifecycle. See docs/DATABASE.md "Schema and migrations".
 * {@see CurrentSchema} owns the latest shape as idempotent DDL with no historical fixups, and
 * builds a fresh database directly. {@see SchemaDdlOperations} holds the shared generic DDL
 * primitives. {@see \App\Core\Database\Migration\MigrationStep} is the contract for
 * one incremental migration from a version to the next, and {@see migrationSteps()} lists them in
 * order.
 *
 * Each boot routes behind the `PRAGMA user_version` gate, which keeps the hot path free.
 *
 * | Database state | What happens |
 * |---|---|
 * | Version at SCHEMA_VERSION | Nothing but the sibling attach. |
 * | Version above SCHEMA_VERSION | From a newer release. It records {@see MigrationStatus::TooNew}, attaches nothing and leaves the database unchanged, for that release or a backup this one reads. |
 * | Empty, with no user tables | {@see CurrentSchema::create()} and then a stamp. A fresh database runs no historical fixups. |
 * | Populated, from MIN_SUPPORTED_VERSION to SCHEMA_VERSION | Each forward {@see MigrationStep} in order, stamping after each, then a final {@see CurrentSchema::ensure()} sweep. |
 * | Populated, below MIN_SUPPORTED_VERSION | Too old to migrate. It records {@see MigrationStatus::TooOld}, attaches nothing and leaves the database unchanged, for a restore from a supported backup or a new database. |
 *
 * Every branch except the first runs under {@see MigrationLock}, the fresh create included,
 * because a database with no tables yet and one with tables and no stamp are the same database a
 * moment apart, and a second process that read it mid-build would route it to the too-old floor.
 *
 * When the current shape changes, bump {@see SCHEMA_VERSION}, land the change in
 * {@see CurrentSchema} so a fresh database gets it, and add one versioned {@see MigrationStep} to
 * {@see migrationSteps()} bridging the previous version to the new one so an existing database
 * gets it. Omitting the step strands every existing database at the too-old floor, and
 * {@see \Tests\Unit\Core\Database\Migration\SchemaMigrationChainTest} fails the build when the
 * step chain has a gap.
 *
 * The SQLite version on the server is 3.40.1.
 */
class SchemaMigrator
{
    /**
     * The current main-database schema version. Every {@see migrate()} call compares it against
     * the header's `PRAGMA user_version`, and a header at or above it skips the whole block.
     */
    public const int SCHEMA_VERSION = 377;

    /**
     * The oldest `user_version` that can be brought current, which is the oldest install's
     * version. A populated database below it is refused with an actionable error and left
     * unchanged. {@see migrationSteps()} bridges every version above it. Raising it deletes the
     * steps at or below it. See docs/DATABASE.md "Schema and migrations".
     */
    public const int MIN_SUPPORTED_VERSION = 81;

    /**
     * What the update page shows while the backup before the first step is made, and what the
     * state file records when it could not be made. It says what Tabularr is doing, in the form
     * of {@see MigrationStep::describe()}.
     */
    public const string BACKUP_STEP_LABEL = 'Backing up the database before the update';

    /** The `app_settings` marker the fresh build leaves for the first web boot to save the starter presets. */
    public const string STARTER_PRESETS_PENDING_KEY = 'media_table.starter_presets_pending';

    private readonly SqliteConnection $db;
    private readonly MainDatabase $mainDatabase;
    private readonly SchemaDdlOperations $ddl;
    private readonly CurrentSchema $currentSchema;
    private readonly OwedRefreshRecorder $owedRefreshes;
    /** Set only when {@see migrate()} walked an existing database forward. */
    private ?string $upgradeAnnouncement = null;

    /** Set only when {@see migrate()} found a populated database below the floor or from a newer release. */
    private ?string $refusal = null;

    private ?FreshBuildFailure $buildFailure = null;

    /** The backup this walk started from, which a failed step records for its retry. */
    private string $updateBackupPath = '';

    /** Whether this walk made its own backup, which the progress page counts as step 1. */
    private bool $backupStep = false;

    /** Whether this walk made no backup because the data root holds throwaway data. */
    private bool $backupSkipped = false;

    /** Free space the forward walk added to the file, measured by {@see applyPendingSteps()}. */
    private int $upgradeFreedBytes = 0;

    private readonly ResultHandler $resultHandler;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                   $mainDatabase,
        private readonly LoggerInterface  $logger,
        private readonly RuntimeDatabase  $runtimeDatabase,
        private readonly CacheSchema      $cacheSchema,
        private readonly MigrationState   $state,
        private readonly MigrationLock    $lock,
        private readonly ?UpdateBackup    $updateBackup = null,
    ) {
        $this->resultHandler = new ResultHandler($logger);
        $this->mainDatabase = $mainDatabase;
        $this->db = $mainDatabase->getDb();

        // The schema-work collaborators are connection-bound helpers rather than broadly shared
        // services. They are built here from this migrator's own MainDatabase so they act on
        // the same connection by construction rather than by relying on DI singleton scope.
        // SchemaMigrator is allowlisted in NoNewOfInjectableClassRule for this composition. See
        // docs/DATABASE.md "Schema and migrations".
        $this->ddl = new SchemaDdlOperations($mainDatabase, $logger);
        $this->currentSchema = new CurrentSchema($mainDatabase, $this->ddl);
        $this->owedRefreshes = new OwedRefreshRecorder($this->db, $this->ddl);
    }

    /**
     * The ordered, forward-only migration steps that bridge a database from
     * MIN_SUPPORTED_VERSION up to SCHEMA_VERSION. Their {@see MigrationStep::targetVersion()}
     * values form a contiguous chain covering every version above the floor and up to
     * SCHEMA_VERSION, and
     * {@see \Tests\Unit\Core\Database\Migration\SchemaMigrationChainTest} fails the build when a
     * version bump leaves a gap.
     *
     * A step is pure and stateless, because its dependencies arrive as
     * {@see MigrationStep::apply()} arguments, so this is a plain list of constructions with no
     * container involvement.
     *
     * @return list<MigrationStep>
     */
    public static function migrationSteps(): array
    {
        return [
            new V82CleanSubtitlesTaskId(),
            new V83StagedOutputs(),
            new V84StagedOutputReviewReason(),
            new V85MediaManagerStoredIdentifiers(),
            new V86MediaManagerSatellites(),
            new V87MediaManagerStoredLabels(),
            new V88RetiredRuntimeCaches(),
            new V89ConfigurationTables(),
            new V90IdentitySchemaNames(),
            new V91RetiredRepairMarkers(),
            new V92SatelliteSchema(),
            new V93TaskIdRenames(),
            new V94JobTables(),
            new V95TitleDetails(),
            new V96RemainingSchemaNames(),
            new V97CaseVariantPeople(),
            new V98MediaManagerFileCustomFormats(),
            new V99TitleTagSyncTables(),
            new V100TagCatalogTitleCounts(),
            new V101TagArchiveReason(),
            new V102TagSyncScheduleRows(),
            new V103TagFormerLinks(),
            new V104TagSyncCreationSource(),
            new V105TagGroupAppearance(),
            new V106LibraryKind(),
            new V107PreserveUngroupedTagAppearance(),
            new V108ScheduleIntervalMode(),
            new V109MetadataMergeDebts(),
            new Steps\V110TaskTimeLimits(),
            new Steps\V111JobDeadlines(),
            new Steps\V112TagMediaPanelVisibility(),
            new Steps\V113TitleTvMazeIds(),
            new Steps\V114TagSmartCase(),
            new Steps\V115TrackRecipeVersionTwo(),
            new Steps\V116DefaultTrackNumber(),
            new Steps\V117PlexPersonPhotos(),
            new Steps\V118ReleaseOverrides(),
            new Steps\V119TrashUnmonitoredItems(),
            new Steps\V120ColumnPixelWidths(),
            new Steps\V121TagSyncAppearance(),
            new Steps\V122RescanStageLabels(),
            new Steps\V123TrimmedPathRepair(),
            new Steps\V124JobFailureCause(),
            new Steps\V125EnrichDiscImages(),
            new Steps\V126MediaServerSeriesLibraryType(),
            new Steps\V127SeriesSearchType(),
            new Steps\V128JobTargetSummary(),
            new Steps\V129Notices(),
            new Steps\V130RenameMatchMode(),
            new Steps\V131LibraryPathMediaServersFlag(),
            new Steps\V132JobReviewMark(),
            new Steps\V133TaskKeys(),
            new Steps\V134JobCurrentFile(),
            new Steps\V135RetiredRowStatusColumn(),
            new Steps\V136FilterPresetConfigObject(),
            new Steps\V137LongNamesOption(),
            new Steps\V138ClearFolderCounts(),
            new Steps\V139LibraryFileGenerations(),
            new Steps\V140AdditionalFiles(),
            new Steps\V141JobDeferredCount(),
            new Steps\V142AppTagRolesRulesAndHides(),
            new Steps\V143RenamePresetEdits(),
            new Steps\V144MediaTitleNames(),
            new Steps\V145SameTrackRules(),
            new Steps\V146ConnectionVersions(),
            new Steps\V147JobResultSnapshots(),
            new Steps\V148UniqueTaskPresetNames(),
            new Steps\V149Triggers(),
            new Steps\V150AddedDates(),
            new Steps\V151RottenTomatoesPercent(),
            new Steps\V152EncoderQueueScope(),
            new Steps\V153PanelKeepOpen(),
            new Steps\V154FilmExtraItems(),
            new Steps\V155TaskPresetBuiltIns(),
            new Steps\V156FilterClearSettings(),
            new Steps\V157TaskPresetUids(),
            new Steps\V158TaskPresetNamesPerTask(),
            new Steps\V159ApiTokenScopes(),
            new Steps\V160MediaTableSettings(),
            new Steps\V161VersionTagPrefix(),
            new Steps\V162NotificationTargets(),
            new Steps\V163ScriptTasks(),
            new Steps\V164ScriptTaskStateBeforeMissing(),
            new Steps\V165TrashCopiesAndTrackReverts(),
            new Steps\V166TrashEntriesOutlivePurge(),
            new Steps\V167RejectedStagedOutputs(),
            new Steps\V168MediaFileSnapshots(),
            new Steps\V169RetiredMediaTableSettings(),
            new Steps\V170TrashVolumes(),
            new Steps\V171MediaManagerOwedPaths(),
            new Steps\V172LeaseServerProcess(),
            new Steps\V173JobFinishedIndex(),
            new Steps\V174MetadataProviderTitles(),
            new Steps\V175TitleFolderKeeps(),
            new Steps\V176MetadataProviderEpisodes(),
            new Steps\V177MetadataProviderArtwork(),
            new Steps\V178MetadataProviderEpisodesFit(),
            new Steps\V179SharedStrings(),
            new Steps\V180MetadataProviderNotOnProvider(),
            new Steps\V181MediaFilesIndexSet(),
            new Steps\V182MetadataProviderImages(),
            new Steps\V183PlexBannerClaims(),
            new Steps\V184LibraryPathFirstScans(),
            new Steps\V185RetiredApiTokens(),
            new Steps\V186MediaInfoParseSpeed(),
            new Steps\V187MediaManagerHomeReleaseDate(),
            new Steps\V188MediaServerAnotherWork(),
            new Steps\V189HeldElsewhereProbes(),
            new Steps\V190MetadataProviderHidden(),
            new Steps\V191JobOrigin(),
            new Steps\V192MediaInfoPromotedColumns(),
            new Steps\V193ParallelTasksAutomatic(),
            new Steps\V194JobRealRunOf(),
            new Steps\V195AlbumYearPlaceholder(),
            new Steps\V196MovedTitlePairs(),
            new Steps\V197MediaServerDatePlaceholder(),
            new Steps\V198StyleColumns(),
            new Steps\V199ReadableColumnLabels(),
            new Steps\V200AskConnectionsToRescan(),
            new Steps\V201ConnectionDataClears(),
            new Steps\V202MediaServerEpisodeIds(),
            new Steps\V203EpisodeMap(),
            new Steps\V204TriggerConnection(),
            new Steps\V205SizeAndDateIndex(),
            new Steps\V206MetadataProviderPlots(),
            new Steps\V207LockedStylePreset(),
            new Steps\V208MergedTexts(),
            new Steps\V209TrackCountZeros(),
            new Steps\V210EpisodeOrders(),
            new Steps\V211AudioReleaseFacts(),
            new Steps\V212ProviderCollection(),
            new Steps\V213TitleMetadataChoices(),
            new Steps\V214NfoTables(),
            new Steps\V215MediaManagerCollection(),
            new Steps\V216EpisodeReviewCounts(),
            new Steps\V217MediaServerOrderChanges(),
            new Steps\V218NfoTitleIds(),
            new Steps\V219EpisodeOrderFailures(),
            new Steps\V220PlexmatchFiles(),
            new Steps\V221NextEpisode(),
            new Steps\V222MediaServerFieldLocks(),
            new Steps\V223PlexmatchFolders(),
            new Steps\V224JobDeadlineClock(),
            new Steps\V225NfoMetadataSource(),
            new Steps\V226NfoIdConflict(),
            new Steps\V227PresetSource(),
            new Steps\V228NfoMusic(),
            new Steps\V229NfoWriter(),
            new Steps\V230NfoPeopleAndOrders(),
            new Steps\V231NfoWrittenStat(),
            new Steps\V232SearchFileType(),
            new Steps\V233SystemScheduleNames(),
            new Steps\V234SearchNameIndexes(),
            new Steps\V235TaskLabels(),
            new Steps\V236TableFamilies(),
            new Steps\V237PortableIds(),
            new Steps\V238TaskOptionKeys(),
            new Steps\V239ServerOwnedRecords(),
            new Steps\V240UnusedSchema(),
            new Steps\V241WorkerStartMarks(),
            new Steps\V242OwedTrashRecords(),
            new Steps\V243NfoFilledTags(),
            new Steps\V244SevenTaskLabels(),
            new Steps\V245FolderRowStyle(),
            new Steps\V246SetupStepsOfEarlierInstalls(),
            new Steps\V247RunLaunchers(),
            new Steps\V248LibraryPathFirstScanStarts(),
            new Steps\V249MovePairsMatchedWhileAway(),
            new Steps\V250ScheduleCalendarDays(),
            new Steps\V251TabularrDefaultLeavesFileTypeIcons(),
            new Steps\V252PostersView(),
            new Steps\V253SubtitleChecks(),
            new Steps\V254TaskCatalogNames(),
            new Steps\V255NewSubtitleStates(),
            new Steps\V256TabularrDefaultReadableColors(),
            new Steps\V257ProviderDetailRows(),
            new Steps\V258NewSubtitleLanguages(),
            new Steps\V259MetadataProviderFacts(),
            new Steps\V260TabularrDefaultStylesProviderFacts(),
            new Steps\V261MetadataProviderDetails(),
            new Steps\V262TagRowsThatAddNoGroups(),
            new Steps\V263TabularrDefaultReadableMeters(),
            new Steps\V264NewSubtitleLanguagesBehindLabels(),
            new Steps\V265TabularrDefaultLeavesTvdbRatingTmdb(),
            new Steps\V266PresetDescription(),
            new Steps\V267EmptyTagCatalogAnswers(),
            new Steps\V268SubtitleDownloads(),
            new Steps\V269SubtitleDownloadSyncs(),
            new Steps\V270TitleCreditServerConnections(),
            new Steps\V271LockTaskNames(),
            new Steps\V272ProviderCastBesideServerCast(),
            new Steps\V273SourceNumbers(),
            new Steps\V274TvdbTaskName(),
            new Steps\V275ColumnTemplatesLeaveTitle(),
            new Steps\V276NewSubtitlesFollowTheirFiles(),
            new Steps\V277TabularrDefaultBarsUnderNumber(),
            new Steps\V278DetailedMediaInfo(),
            new Steps\V279TableChangeCounts(),
            new Steps\V280FilterTableChangeCounts(),
            new Steps\V281OtherNamesInTitleGroup(),
            new Steps\V282EpisodeOrderGroups(),
            new Steps\V283DetailedMediaInfoAutomatic(),
            new Steps\V284FetchTimesCountedWhenSet(),
            new Steps\V285ShownEpisodeIndexes(),
            new Steps\V286FileSignaturesCounted(),
            new Steps\V287MovedTitlePairsOpen(),
            new Steps\V288LibrariesCounted(),
            new Steps\V289ProviderCastPerConnection(),
            new Steps\V290DateAddedIndexes(),
            new Steps\V291MatchesCountIndexes(),
            new Steps\V292MediaChangeJournal(),
            new Steps\V293MatchesFetchedIndex(),
            new Steps\V294PostersMatchIndex(),
            new Steps\V295MediaInfoGeneralJournal(),
            new Steps\V296LibraryEpisodeOrder(),
            new Steps\V297MediaInfoTrackJournal(),
            new Steps\V298NfoFilledIndex(),
            new Steps\V299FileNameSearchIndex(),
            new Steps\V300MetadataSourceCounts(),
            new Steps\V301RestoredIndexes(),
            new Steps\V302ShortenLongPaths(),
            new Steps\V303RenameFilesTaskName(),
            new Steps\V304ShortenTitleFloor(),
            new Steps\V305SubtitleLanguagesKeepDefault(),
            new Steps\V306AudioLanguagesKeepDefault(),
            new Steps\V307TmdbOwnAbsoluteName(),
            new Steps\V308ProviderIdSearchIndexes(),
            new Steps\V309EpisodeOrderReadAt(),
            new Steps\V310EpisodeOrderGroupRules(),
            new Steps\V311EpisodeTitleMatches(),
            new Steps\V312NorwegianBokmalName(),
            new Steps\V313TemplateCopiesTakeTheirFixes(),
            new Steps\V314TemplateCopiesTakeTheSecondFixes(),
            new Steps\V315TemplateCopiesTakeTheThirdFixes(),
            new Steps\V316TemporaryEpisodeTitlesTaskName(),
            new Steps\V317LibraryPathRetiredTwins(),
            new Steps\V318MediaTracksCopiesShowFormats(),
            new Steps\V319EpisodeGroupsJudgeTabularrOnly(),
            new Steps\V320MediaServerLibraryOrdersCounted(),
            new Steps\V321RatingColumnsSayTheyAreRatings(),
            new Steps\V322SetAsideEpisodeAnswers(),
            new Steps\V323JobReportUnits(),
            new Steps\V324EnglishDefaultsKeepEnm(),
            new Steps\V325ArtistsTaggedAlbumByAlbum(),
            new Steps\V326TaskDefaultsMatchTheirNames(),
            new Steps\V327TitleAddedDatesFromFiles(),
            new Steps\V328TitleTagStates(),
            new Steps\V329SearchMatchDatesLeaveTheTitle(),
            new Steps\V330FileAddedDatesFromServersInUse(),
            new Steps\V331TitleMergeAndHistory(),
            new Steps\V332ShortHeadersOverShortValues(),
            new Steps\V333ColumnWidthsLeftToAuto(),
            new Steps\V334TwoWideColumnsGetALimit(),
            new Steps\V335SonarrEpisodeFileRecords(),
            new Steps\V336SeriesTypes(),
            new Steps\V337SavedRunsWriteTheirLogFile(),
            new Steps\V338ReleasedTitles(),
            new Steps\V339VobSubLanguagesOwed(),
            new Steps\V340CopiesMatchedAgain(),
            new Steps\RetiredDerivationStep(341),
            new Steps\RetiredDerivationStep(342),
            new Steps\V343FinishedOutputValues(),
            new Steps\RetiredDerivationStep(344),
            new Steps\V345FileChecksums(),
            new Steps\RetiredDerivationStep(346),
            new Steps\V347StatisticsWriters(),
            new Steps\V348GeneratedNamesAndOptionVersions(),
            new Steps\V349TemplateCopiesFollowTheirTemplate(),
            new Steps\V350OwedWork(),
            new Steps\V351MediaInfoDerivationVersions(),
            new Steps\V352TrackAndStarterCopiesFollowTheirTemplate(),
            new Steps\V353LibrariesAndConnectionsKeepTheirSettings(),
            new Steps\V354TitleHistoryStart(),
            new Steps\V355FileLineages(),
            new Steps\V356TitleExtras(),
            new Steps\V357JobMessageIsFailureCount(),
            new Steps\V358SideFileLines(),
            new Steps\V359SongIdentities(),
            new Steps\V360MusicEditions(),
            new Steps\V361MusicTagsKeepWhatMediaInfoGave(),
            new Steps\V362LyricsFilesOnTheirSongsLines(),
            new Steps\V363OwedTablesIntoTheLedger(),
            new Steps\V364MovedSongsKeepNoMergedLinks(),
            new Steps\V365FileFirstModifiedTimes(),
            new Steps\V366OwedWorkFromRuntimeIndexes(),
            new Steps\V367RunInputs(),
            new Steps\V368FileKeepsItsLine(),
            new Steps\V369RunHeldFolders(),
            new Steps\V370CastSourceChangesCounted(),
            new Steps\V371TitleDatesFromArrivingFiles(),
            new Steps\V372LiveFileCountsPerLine(),
            new Steps\V373EpisodeMapTitles(),
            new Steps\V374PlanEntriesAsRows(),
            new Steps\V375SourceJudgmentTables(),
            new Steps\V376SeriesRuntimesOfEpisodes(),
            new Steps\V377StoredFigures(),
        ];
    }

    /**
     * Whether this database needs steps applied before the app can use it.
     *
     * It is a free `PRAGMA user_version` read, plus a check that the database is populated only
     * when that read is behind. A brand-new file is built directly to the current shape and is
     * not pending in any sense a user should wait for.
     *
     * It exists so the web tier decides to hand the work to a detached runner before committing
     * to run it inline, and that decision has to be made without doing any of the work. A
     * database from a newer release is not pending, because no step runs and {@see migrate()}
     * refuses it inline.
     */
    public function isPending(): bool
    {
        $currentVersion = (int) $this->db->querySingle('PRAGMA user_version');
        if ($currentVersion >= self::SCHEMA_VERSION) {
            return false;
        }

        return !$this->isFreshDatabase() && $currentVersion >= self::MIN_SUPPORTED_VERSION;
    }

    /** Whether the database is at this release's schema, so it is built and every step ran. */
    public function isCurrent(): bool
    {
        return (int) $this->db->querySingle('PRAGMA user_version') === self::SCHEMA_VERSION;
    }

    /**
     * Records that a migration is under way, before anything else observes the database.
     *
     * It is split from the hand-off in {@see MigrationCoordinator} so this class keeps knowing
     * only about the schema. The version it reads and the step descriptions it owns are what the
     * progress page needs, and nothing here knows that a detached process exists.
     *
     * @param string $updateBackup The backup this update starts from, which a restore or a retry
     *                             names, so the walk makes no backup of its own. '' otherwise.
     */
    public function announcePending(string $updateBackup = ''): void
    {
        $currentVersion = (int) $this->db->querySingle('PRAGMA user_version');
        // A walk handed no backup makes its own first, so the page names that step from the start.
        $skipped = $updateBackup === '' && $this->updateBackup !== null && $this->updateBackup->skippedBecause() !== '';
        $backsUp = $updateBackup === '' && $this->updateBackup !== null && !$skipped;
        // A retry hands back the backup the failed run made and counted, so the page keeps
        // counting it and a step keeps the number the failed page showed for it.
        $previous = $this->state->read();
        $counted = $updateBackup !== '' && $previous->backupStep && $previous->updateBackup === $updateBackup;

        $this->state->markRunning(
            $currentVersion,
            self::SCHEMA_VERSION,
            $backsUp ? self::BACKUP_STEP_LABEL : $this->firstPendingLabel($currentVersion),
            $updateBackup,
            $backsUp || $counted,
            $skipped,
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * The one sentence describing an upgrade this call performed, or null when the schema was
     * already current, which is the usual case, or the database was built fresh.
     *
     * {@see \App\Kernel\Bootstrap} reads it right after {@see migrate()} so the upgrade lands in
     * the event history. It is a value rather than an injected recorder, because the migrator
     * runs before most of the container exists and its construction sites, one in production and
     * forty in the suite, should not grow a dependency for it.
     */
    public function upgradeAnnouncement(): ?string
    {
        return $this->upgradeAnnouncement;
    }

    /**
     * The sentence saying why this database was refused and what to do, or null when it was
     * neither below the floor nor from a newer release.
     *
     * {@see \App\Kernel\Bootstrap} logs it, once per launch, because only the composition
     * root knows whether this process is a web worker that waits or a command that exits.
     */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * How much free space this call's forward walk left inside the database file.
     *
     * A rebuilding step copies a table, drops the original and renames, so the file grows by
     * the new table and the old one's pages go on the freelist. Nothing returns them to the
     * disk but a `VACUUM`, which this never runs: on a multi-gigabyte library it holds an
     * exclusive lock for minutes, and chaining one onto an upgrade is what
     * {@see \App\Scheduling\ScheduleSeeder} refuses to do.
     *
     * It is the delta across the walk rather than the freelist total, so a database that was
     * already carrying free pages is not reported as having just made them. The runtime.db
     * walk's delta is added, so a runtime-only upgrade counts too. Zero when both schemas were
     * already current, when the databases were built fresh, or when a connection could not be
     * measured. {@see \App\Kernel\Bootstrap} reads it.
     */
    public function upgradeFreedBytes(): int
    {
        return $this->upgradeFreedBytes + $this->runtimeDatabase->upgradeFreedBytes();
    }

    /** Why {@see migrate()} could not build a new database, or null when it did not have to or did. */
    public function buildFailure(): ?FreshBuildFailure
    {
        return $this->buildFailure;
    }

    public function migrate(): void
    {
        $startedAt = $this->monotonicClock->now();
        $this->buildFailure = null;
        // A run answers for the database it reads now, so a refusal an earlier run in this
        // process recorded goes, as when a start runs again on a database that reads again.
        $this->refusal = null;

        // The version gate skips the whole block when the header is already current. This is
        // the hot path, because a task-worker subprocess is spawned per webhook and a long-lived
        // FrankenPHP worker boots the app too. `PRAGMA user_version` is a free header read that
        // needs no table to exist and is stamped per database.
        $currentVersion = (int) $this->db->querySingle('PRAGMA user_version');
        if ($currentVersion > self::SCHEMA_VERSION) {
            $this->rejectNewerSchema($currentVersion);

            return;
        }

        if ($currentVersion === self::SCHEMA_VERSION) {
            // The schema is current. The sibling databases are still ATTACHed to this
            // connection every boot, because that is per-connection setup rather than schema
            // work.
            $this->clearStaleBlockingState(self::SCHEMA_VERSION);
            $this->attachSiblingDatabases();
            $this->logger->debug(sprintf(
                'Schema already at version %d — skipping migrations (%.2fms).',
                $currentVersion,
                ($this->monotonicClock->now() - $startedAt) * 1000,
            ), LogCategory::forClass(self::class));
            return;
        }

        // One migrator runs at a time. Everything below this point decides what the database is
        // from two reads that have to agree, the header and whether any table exists, so all of
        // it runs under the lock, the fresh-create path included. A web worker, the scheduler and
        // a task worker spawned by a webhook all boot the same Bootstrap and arrive here
        // together, with only SQLite's busy timeout between them. The acquire blocks, because a
        // process that arrives mid-migration waits for the schema it is about to use rather than
        // proceeding against the old one. The web tier never gets here while gated, because it
        // hands off instead.
        //
        // The fresh path belongs inside this lock. Outside it, a from-scratch install hits this:
        // two processes boot together against the new empty file, the first starts creating
        // tables, and the second reads that tables exist while the header is still 0, which is
        // indistinguishable from a pre-versioning database and lands on the too-old branch below.
        // The install then logs a loud, wrong error and records a failed migration that gates the
        // web tier, for a database that is being built correctly a millisecond away.
        $locked = $this->lock->acquire();

        try {
            // Re-read after waiting, because whoever held the lock has almost certainly just
            // finished the work and replaying it would be wasted at best.
            $currentVersion = (int) $this->db->querySingle('PRAGMA user_version');
            if ($currentVersion > self::SCHEMA_VERSION) {
                $this->rejectNewerSchema($currentVersion);

                return;
            }

            if ($currentVersion === self::SCHEMA_VERSION) {
                $this->clearStaleBlockingState(self::SCHEMA_VERSION);
                $this->attachSiblingDatabases();
                $this->logger->verbose(
                    'Another process completed the migration while this one waited.',
                    LogCategory::forClass(self::class),
                );

                return;
            }

            // A brand-new database is built to the current shape directly and runs no
            // historical fixups. The signal is that the database has no user tables at all
            // rather than that `user_version` is 0, because an ancient, fully populated database
            // also reads version 0. The pre-versioning backups under archive/backups are exactly
            // that, stamped 0 and carrying media_titles and media_episodes. Keying on the header
            // would route such a database to the fresh path and stamp it without ever running its
            // one-shot migrations, corrupting it on restore with no symptom. Keying on the
            // presence of any table routes a populated 0-stamped database to the too-old floor
            // below.
            if ($this->isFreshDatabase()) {
                $this->createFreshDatabase($startedAt);

                return;
            }

            // A populated database at or above the supported floor is walked forward one step
            // at a time. Each step performs only its incremental change, and the runner stamps
            // `user_version` to the step's target after it succeeds, so a crash resumes at the
            // next un-applied step rather than replaying from the start. Every step is
            // idempotent, so re-running a half-applied one is harmless too. After the last step a
            // final CurrentSchema::ensure() sweep brings the shape fully to current, covering any
            // column or index a step did not spell out, and then the header is stamped to
            // SCHEMA_VERSION.
            if ($currentVersion >= self::MIN_SUPPORTED_VERSION) {
                $this->applyPendingSteps($currentVersion, $startedAt);

                return;
            }

            // A populated database below the supported floor is too old, because no step bridges
            // from below MIN_SUPPORTED_VERSION. It stamps and mutates nothing, so the database is
            // left intact for a restore and the next boot finds the same state. runtime.db is not
            // attached, because its own steps read tables of the main database that this schema
            // lacks, and nothing past the gate runs to need it.
            $this->state->markTooOld($currentVersion, self::MIN_SUPPORTED_VERSION, self::SCHEMA_VERSION)->log($this->resultHandler, __METHOD__);
            $this->refusal = sprintf(
                'The database is at schema v%d, and the oldest schema this release updates is v%d. '
                . 'Tabularr waits at the migration gate and changes nothing. Restore a backup taken '
                . 'at v%d or later, or stop Tabularr and move %s with its -wal and -shm files '
                . 'aside to start a new database.',
                $currentVersion,
                self::MIN_SUPPORTED_VERSION,
                self::MIN_SUPPORTED_VERSION,
                $this->mainDatabase->getDatabasePath(),
            );
        } finally {
            if ($locked) {
                $this->lock->release();
            }
        }
    }

    /**
     * Refuses a schema a newer release produced, and changes nothing.
     *
     * A downgrade cannot infer which columns, constraints or meanings are safe to discard, so
     * the database stays as it is for the release that created it. Nothing is attached, because
     * that release's runtime.db may be newer too.
     */
    private function rejectNewerSchema(int $currentVersion): void
    {
        $this->state->markTooNew($currentVersion, self::SCHEMA_VERSION)->log($this->resultHandler, __METHOD__);
        $this->refusal = self::newerSchemaRefusal($currentVersion, $this->mainDatabase->getDatabasePath());
    }

    /**
     * What the log says about a database at `$currentVersion` that a newer version of Tabularr
     * wrote. The web start says it from a look at the file before anything opens it, as
     * {@see \App\Kernel\Bootstrap} explains, and a command says it from here.
     */
    public static function newerSchemaRefusal(int $currentVersion, string $databasePath): string
    {
        return sprintf(
            'The database %s is at schema v%d, and this version of Tabularr reads schemas up to v%d, '
            . 'so a newer version of Tabularr wrote it. Tabularr changes nothing by itself. In a browser, '
            . 'it offers to restore the backup the update made before it changed the database, or '
            . 'install the newer version again.',
            $databasePath,
            $currentVersion,
            self::SCHEMA_VERSION,
        );
    }

    /**
     * Builds a brand-new database to the current shape and stamps it, as one transaction.
     *
     * The transaction is not housekeeping. Being populated and being stamped are the two facts
     * {@see migrate()} routes on, and between the first `CREATE TABLE` and the
     * `PRAGMA user_version` write the database satisfies the first and not the second, which is
     * the signature of a pre-versioning database and routes to the too-old floor. The
     * {@see MigrationLock} keeps well-behaved processes out of that window, and it is advisory,
     * because {@see MigrationLock::acquire()} returns false and callers proceed anyway when the
     * lock file cannot be opened. Committing the whole build atomically removes the window
     * itself, so another connection sees an empty file at version 0 or the finished schema at
     * SCHEMA_VERSION and nothing in between.
     *
     * `PRAGMA user_version` participates in the transaction, because it is a header field written
     * through the same journal as the DDL, so the stamp cannot outlive a rollback and a rollback
     * cannot outlive the stamp.
     *
     * The first statement that fails ends the build, and the database stays empty. Nothing is
     * attached then, because tables in runtime.db say that the main database was built.
     */
    private function createFreshDatabase(float $startedAt): void
    {
        $failure = $this->db->stoppingAtFirstFailure(function (): void {
            $this->db->exec('BEGIN IMMEDIATE');
            $this->currentSchema->create();
            // Only a new install gets the starter presets, so this build is the one place that
            // asks for them. An upgrade walks the steps and never reaches here.
            $this->ddl->seedRow(
                'INSERT OR IGNORE INTO app_settings (setting_key, setting_value, created_at, updated_at)
                 VALUES (:setting_key, :setting_value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                [':setting_key' => self::STARTER_PRESETS_PENDING_KEY, ':setting_value' => '1'],
                'starter presets marker',
            );
            // The build analyzes tables that are still empty, and a zero count left behind would
            // plan the first scan as if they stayed empty.
            $this->ddl->forgetEmptyStatistics();
            $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            $this->db->exec('COMMIT');
        });
        if ($failure !== null) {
            // SQLite ended the transaction already where the disk is full, and then this fails.
            $this->db->exec('ROLLBACK');
            $this->buildFailure = new FreshBuildFailure($failure['code'], $failure['message']);
            // Bootstrap reports it, because only the composition root knows what waits for it.
            $this->logger->verbose('Could not build the new database: ' . $failure['message'], LogCategory::forClass(self::class));

            return;
        }

        $this->clearStaleBlockingState(self::SCHEMA_VERSION);
        $this->attachSiblingDatabases();
        $this->numberAboveRuntimeIds();
        $this->logger->verbose(sprintf(
            'Fresh database created at schema version %d (%.2fms).',
            self::SCHEMA_VERSION,
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));
    }

    /**
     * Starts the new database's ids above every id runtime.db still holds.
     *
     * A database built beside a used runtime.db, as Start a New Database leaves one, would
     * otherwise give its first job the number of a run whose files and log runtime.db keeps. See
     * {@see IdSequenceFloor}. A failure leaves the ids as they are and is said once.
     */
    private function numberAboveRuntimeIds(): void
    {
        $ceilings = IdSequenceFloor::runtimeCeilings($this->db, RuntimeDatabase::SCHEMA_ALIAS);
        $raised = $ceilings->isSuccess() ? IdSequenceFloor::raise($this->db, $ceilings->getValue()) : $ceilings;
        if ($raised->isFailure()) {
            $this->logger->warning(
                'The new database could not start its IDs above those runtime.db holds: ' . $raised->getMessage(),
                LogCategory::forClass(self::class),
            );
        }
    }

    /**
     * Walks the database forward, one step at a time, under the migration lock.
     *
     * Each step performs only its incremental change, and the header is stamped to the step's
     * target after it succeeds, so a crash resumes at the next un-applied step rather than
     * replaying from the start. Every step is idempotent, so re-running a half-applied one is
     * harmless too. After the last step a final {@see CurrentSchema::ensure()} sweep brings the
     * shape fully to current.
     */
    private function applyPendingSteps(int $currentVersion, float $startedAt): void
    {
        // Recorded before the first step rather than after, because everything that holds
        // traffic back reads this file: the kernel gate, the progress page and the status
        // endpoint. A migration that announced itself only on completion would be invisible for
        // the interval that matters.
        $fromVersion = $currentVersion;
        // A try that starts where the last one ended counts, also when the last one ended without
        // a word, so a step that cannot finish is tried a bounded number of times and then waits
        // for a person rather than being started again for good.
        $last = $this->state->read();
        $sameUpdate = $last->targetVersion === self::SCHEMA_VERSION && $last->status !== MigrationStatus::Idle;
        // A stopped update waits for Try Again, which records it as running with no try made.
        if ($sameUpdate && $last->status === MigrationStatus::Stopped) {
            $this->attachSiblingDatabases();

            return;
        }
        $tries = $sameUpdate && $last->currentVersion === $currentVersion
            && in_array($last->status, [MigrationStatus::Running, MigrationStatus::Failed, MigrationStatus::NotBackedUp], true)
            ? $last->tries + 1 : 1;
        $previousVersion = $sameUpdate && $last->previousVersion !== '' ? $last->previousVersion : $this->lastSeenVersion();
        if ($tries > SettingsRegistry::MIGRATION_TRIES) {
            $this->stopUpdate($last, $tries - 1);

            return;
        }
        $backup = $this->backUpBeforeTheFirstStep($currentVersion);
        if ($backup === null) {
            return;
        }
        $this->updateBackupPath = $backup;
        $this->state->markRunning($fromVersion, self::SCHEMA_VERSION, $this->firstPendingLabel($currentVersion), $backup, $this->backupStep, $this->backupSkipped, $tries, $previousVersion)->log($this->resultHandler, __METHOD__);
        // A fatal error inside a step, running out of memory among them, ends the process past any
        // catch, so the watch names the step and the reason from PHP's shutdown and records the
        // failure here, after rolling the step's transaction back.
        $watch = StepWatch::forThisProcess($this->logger);
        $watch->arm(function (MigrationStep $step, string $reason) use ($fromVersion, &$currentVersion): void {
            $this->recordFatal($step, $reason, $fromVersion, $currentVersion);
        });

        try {
            // Read before the first step, so what {@see upgradeFreedBytes()} reports is this
            // walk's own doing rather than a freelist an earlier upgrade or a large delete left.
            // Both pragmas are header reads, so this costs nothing next to the steps themselves.
            $freeBytesBefore = SqliteFreeSpace::bytes($this->db);

            // A step at any version may leave a refresh owed, so the table that records it
            // exists before the first step rather than from v129 on.
            $tableResult = $this->owedRefreshes->ensureTable();
            if ($tableResult->isFailure()) {
                $this->failWalk('Creating the notices table', $tableResult->getMessage(), $fromVersion, $currentVersion);
                return;
            }

            // A refusal from before the walk belongs to no step.
            $this->ddl->takeFailures();
            foreach (self::migrationSteps() as $step) {
                if ($step->targetVersion() <= $currentVersion) {
                    continue; // Already applied on an earlier boot.
                }
                $stepResult = $watch->run($step, fn(): Result => $step->apply($this->db, $this->ddl, $this->logger));
                if ($stepResult->isFailure()) {
                    $this->ddl->takeFailures();
                    $this->failStep($step, $stepResult->getMessage(), $fromVersion, $currentVersion);
                    return;
                }
                // A step that reports success over a column, index, or name SQLite refused would be
                // stamped without it for good, so the refusal fails the step.
                $refused = $this->ddl->takeFailures();
                if ($refused !== []) {
                    $this->failStep($step, implode(' ', $refused), $fromVersion, $currentVersion);
                    return;
                }
                // Recorded before the stamp, so a crash between the two runs the step and the
                // record again, and the second insert writes nothing.
                if ($step instanceof LeavesRefreshOwed) {
                    $recorded = $this->owedRefreshes->record($step);
                    if ($recorded->isFailure()) {
                        $this->failStep($step, $recorded->getMessage(), $fromVersion, $currentVersion);
                        return;
                    }
                    $this->logger->verbose(sprintf(
                        'Migration step to v%d left %d refreshes owed.',
                        $step->targetVersion(),
                        $recorded->getValue(),
                    ), LogCategory::forClass(self::class));
                }
                $this->db->exec('PRAGMA user_version = ' . $step->targetVersion());
                $currentVersion = $step->targetVersion();
                $this->state->markStepComplete(
                    $fromVersion,
                    $currentVersion,
                    self::SCHEMA_VERSION,
                    $this->firstPendingLabel($currentVersion),
                    $backup,
                    $this->backupStep,
                    $this->backupSkipped,
                )->log($this->resultHandler, __METHOD__);
            }

            $this->currentSchema->ensure();
            // A step that rebuilds or renames a table, or adds an index, leaves a table or an index
            // without planner statistics until Prune History and Logs refreshes them that night. On a
            // library migrated from schema 278 this took 1.8 s, and it kept a metadata merge at 0.3 s
            // rather than 117 s.
            $analyzed = $this->ddl->analyzeTablesWithoutStatistics();
            $this->ddl->forgetEmptyStatistics();
            $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            $this->state->markComplete(self::SCHEMA_VERSION)->log($this->resultHandler, __METHOD__);
            $this->attachSiblingDatabases();
            $this->upgradeFreedBytes = $this->freedSince($freeBytesBefore);
            // Only the forward walk announces, because a fresh build is an installation rather than
            // an upgrade and there is nobody it would be news to. The composition root reads this and
            // records the event, so this class stays free of the recorder and its forty-odd test
            // construction sites stay free of a stub for it.
            $this->upgradeAnnouncement = sprintf('Database upgraded to schema version %d.', self::SCHEMA_VERSION);
            $this->logger->verbose(sprintf(
                'Database migrated forward to schema version %d (%.2fms), and analyzed %s that had no statistics or an index without them.',
                self::SCHEMA_VERSION,
                ($this->monotonicClock->now() - $startedAt) * 1000,
                CountFormatter::withNoun(count($analyzed), 'table', 'tables'),
            ), LogCategory::forClass(self::class));
        } finally {
            // The watch's shutdown function holds it for the rest of the process, so the walk
            // takes back what it handed the watch, which holds this migrator and its database.
            // A fatal error skips this, so the watch still records it.
            $watch->disarm();
        }
    }

    /**
     * Stops the walk at a failed step and records the failure.
     *
     * Nothing is stamped, so the next boot retries the step. The database is part-migrated,
     * and recording that is what stops the app serving a schema the code does not expect.
     */
    private function failStep(MigrationStep $step, string $error, int $fromVersion, int $currentVersion): void
    {
        $this->logger->error(sprintf(
            'Migration step to v%d (%s) failed: %s. '
            . 'Database left at v%d.',
            $step->targetVersion(),
            $step->describe(),
            $error,
            $currentVersion,
        ), LogCategory::forClass(self::class));
        $this->failWalk($step->describe(), $error, $fromVersion, $currentVersion);
    }

    /**
     * Records a step that PHP stopped with a fatal error, from the shutdown of the process. The
     * step's open transaction is rolled back first, so the step changes nothing, and the sibling
     * databases are attached after the record, so the events of the failure land in runtime.db
     * before the process ends.
     */
    private function recordFatal(MigrationStep $step, string $reason, int $fromVersion, int $currentVersion): void
    {
        if ($this->db->inTransaction()) {
            $this->db->exec('ROLLBACK');
        }
        $this->logger->error(sprintf(
            'Migration step to v%d (%s) failed: %s Database left at v%d.',
            $step->targetVersion(),
            $step->describe(),
            $reason,
            $currentVersion,
        ), LogCategory::forClass(self::class));
        $this->state->markFailed($fromVersion, $currentVersion, self::SCHEMA_VERSION, $step->describe(), $reason, $this->updateBackupPath, $this->backupStep, $this->backupSkipped)->log($this->resultHandler, __METHOD__);
        $this->attachSiblingDatabases();
    }

    /**
     * Stops an update that failed at one step on every one of its tries, so nothing starts it
     * again until a person chooses Try Again or goes back to the version they had. The reason is
     * the one the last failed try recorded, which the record keeps though each start records the
     * update as running before the runner takes it.
     */
    private function stopUpdate(MigrationSnapshot $last, int $tries): void
    {
        $reason = match (true) {
            $last->error !== ''        => $last->error,
            $last->lastTryError !== '' => $last->lastTryError,
            default                    => 'Each try ended without a word, as a process does when the system stops it, for example for using too much memory.',
        };
        $this->logger->error(sprintf(
            'The database update stopped after %d tries at %s, with the database at schema v%d, and it does not start again by itself: %s',
            $tries,
            $last->stepLabel === '' ? 'its first step' : LogText::name($last->stepLabel),
            $last->currentVersion,
            $reason,
        ), LogCategory::forClass(self::class));
        $this->state->markStopped($last, $reason)->log($this->resultHandler, __METHOD__);
        $this->attachSiblingDatabases();
    }

    /**
     * The version of Tabularr that last started on this database, which the web tier records in
     * `app.last_seen_version`, or '' when the database holds none.
     */
    private function lastSeenVersion(): string
    {
        $exists = $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_settings'");
        if ($exists !== 1) {
            return '';
        }
        $statement = $this->db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :key');
        if ($statement === false) {
            // The page of a stopped update then names no version to go back to, and the update goes on.
            $this->logger->warning('Could not read the version that last opened the database: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));

            return '';
        }
        $statement->bindValue(':key', 'app.last_seen_version', SQLITE3_TEXT);
        $rows = $statement->execute();
        $row = $rows === false ? false : $rows->fetchArray(SQLITE3_NUM);
        $statement->close();

        return is_array($row) && is_string($row[0] ?? null) ? $row[0] : '';
    }

    /** Records a walk that stopped at `$currentVersion` and attaches the sibling databases. */
    private function failWalk(string $stepLabel, string $error, int $fromVersion, int $currentVersion): void
    {
        $this->state->markFailed($fromVersion, $currentVersion, self::SCHEMA_VERSION, $stepLabel, $error, $this->updateBackupPath, $this->backupStep, $this->backupSkipped)->log($this->resultHandler, __METHOD__);
        $this->attachSiblingDatabases();
    }

    /**
     * Backs up the database before the first step changes it, and answers the backup's path, or
     * null when no backup could be made, which leaves the database as it is.
     *
     * One update makes one backup. A walk that stopped at a step, or a runner that was stopped,
     * goes on from where the database is, and the state file still names the backup this update
     * made, so the retry makes no second one, which would be a copy of a database partly updated
     * and would push one more good backup past the count kept. A restore of an older backup
     * names the restored file instead, because that file is the backup of what the update
     * changes. An empty answer means nothing makes backups here, as in a test.
     *
     * A named backup that is no longer on disk is made again while the database is still as the
     * update found it, because the update would otherwise change a database that has no backup.
     * Once a step has changed the database the walk goes on without one, because a copy made
     * then is not a backup of what the update began with.
     *
     * A refusal records {@see MigrationStatus::NotBackedUp} and the reason, which the Updating the
     * Database page shows, and the update is tried again after the hold a failed step gets.
     *
     * A data root of throwaway data makes no backup, as {@see UpdateBackup::skippedBecause()}
     * says, and the walk goes on with one line in the log that says why.
     */
    private function backUpBeforeTheFirstStep(int $currentVersion): ?string
    {
        if ($this->updateBackup === null) {
            return '';
        }
        $previous = $this->state->read();
        if ($previous->updateBackup !== ''
            && $previous->targetVersion === self::SCHEMA_VERSION
            && $previous->status->blocksRequests()
            && $currentVersion >= $previous->fromVersion
            && ($currentVersion > $previous->fromVersion || is_file($previous->updateBackup))
        ) {
            $this->backupStep = $previous->backupStep;
            return $previous->updateBackup;
        }
        $skipped = $this->updateBackup->skippedBecause();
        if ($skipped !== '') {
            $this->backupSkipped = true;
            $this->logger->info('No backup was made before the update, because ' . $skipped . '.', LogCategory::forClass(self::class));

            return '';
        }

        $this->state->markRunning($currentVersion, self::SCHEMA_VERSION, self::BACKUP_STEP_LABEL, '', true)->log($this->resultHandler, __METHOD__);
        $taken = $this->updateBackup->take($this->db, $this->mainDatabase->getDatabasePath(), $currentVersion)->log($this->resultHandler, __METHOD__);
        if ($taken->isSuccess()) {
            $this->backupStep = true;
            return $taken->getValue();
        }

        $this->state->markNotBackedUp($currentVersion, self::SCHEMA_VERSION, self::BACKUP_STEP_LABEL, $taken->getMessage())->log($this->resultHandler, __METHOD__);
        $this->refusal = 'Tabularr backs up the database before an update changes it, and the backup could not be made. '
            . $taken->getMessage() . ' Nothing was changed. Tabularr waits at the migration gate and tries the backup again '
            . 'about every ' . DurationFormatter::words(SettingsRegistry::MIGRATION_FAILED_RETRY_HOLD_SECONDS) . '.';

        return null;
    }

    /**
     * Free space the walk added, given the reading taken before it.
     *
     * A null on either side means no measurement rather than no growth, so it reports zero
     * and the caller does nothing. A negative delta is a walk that consumed free pages,
     * which is a step reusing what was already there and is also nothing to act on.
     */
    private function freedSince(?int $freeBytesBefore): int
    {
        $freeBytesAfter = SqliteFreeSpace::bytes($this->db);
        if ($freeBytesBefore === null || $freeBytesAfter === null) {
            return 0;
        }

        return max(0, $freeBytesAfter - $freeBytesBefore);
    }

    /**
     * Retires a running or failed record once the database is demonstrably current.
     *
     * Without this the gate is a one-way door. A failed migration resolved outside this process,
     * by a restored backup, a hand-applied fix or an upgrade that ships the corrected step,
     * leaves the database current and the state file still saying it failed, so the app goes on
     * refusing every request for a problem that no longer exists.
     *
     * A read guards it, so the hot path stays a single `is_file()` on the common boot where
     * nothing is wrong. This runs on every process start, including a task worker spawned per
     * webhook.
     */
    private function clearStaleBlockingState(int $version): void
    {
        if ($this->state->read()->status->blocksRequests()) {
            $this->state->markComplete($version)->log($this->resultHandler, __METHOD__);
        }
    }

    private function firstPendingLabel(int $currentVersion): string
    {
        foreach (self::migrationSteps() as $step) {
            if ($step->targetVersion() > $currentVersion) {
                return $step->describe();
            }
        }

        return '';
    }

    /**
     * Whether the database has no user tables at all, which is the signal for a brand-new
     * database to be built directly to the current shape. It is not a test of
     * `user_version === 0`, because an ancient, populated database, such as a pre-versioning
     * backup still carrying `media_titles` and `media_episodes`, also reads 0. See the note in
     * {@see migrate()}. Such a database is migrated and never fresh-created.
     */
    private function isFreshDatabase(): bool
    {
        return (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        ) === 0;
    }

    /**
     * ATTACHes runtime.db to the main connection and ensures the main database's cache tables.
     *
     * It runs on every migrate() call, including the version-skip path, because both are
     * per-connection setup rather than schema work. A booting worker needs the sibling database
     * visible and the discardable cache tables present even when no migration is due. runtime.db
     * gates its own schema DDL by its own `PRAGMA user_version`, and the cache tables use an
     * idempotent `CREATE TABLE IF NOT EXISTS`. See CacheSchema.
     */
    private function attachSiblingDatabases(): void
    {
        $this->mainDatabase->registerRuntimeDatabase($this->runtimeDatabase);
        // The runtime database's schema, covering job_files, job_data_groups and job_logs,
        // lives in RuntimeDatabase and is invoked here so migrate() stays the single entry
        // point.
        $runtimeResult = $this->runtimeDatabase->ensureAttached($this->db);
        if ($runtimeResult->isFailure()) {
            $this->logger->warning('runtime.db schema failed: ' . $runtimeResult->getMessage(), LogCategory::forClass(self::class));
        }

        // The version counters and folder counts live with the data whose changes they track.
        $cacheResult = $this->cacheSchema->ensure($this->db);
        if ($cacheResult->isFailure()) {
            $this->logger->warning('cache tables failed: ' . $cacheResult->getMessage(), LogCategory::forClass(self::class));
        }
    }
}
