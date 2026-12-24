<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\Migration\RuntimeSteps\R100ShortenLongPathsHandle;
use App\Core\Database\Migration\RuntimeSteps\R101RenameFilesTaskHandle;
use App\Core\Database\Migration\RuntimeSteps\R102SharedQuerySets;
use App\Core\Database\Migration\RuntimeSteps\R103OrderReadsWithoutMarks;
use App\Core\Database\Migration\RuntimeSteps\R104NewSubtitleAlerts;
use App\Core\Database\Migration\RuntimeSteps\R105RenamedTaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R106OrderFollowUps;
use App\Core\Database\Migration\RuntimeSteps\R107SpeechProfiles;
use App\Core\Database\Migration\RuntimeSteps\R108SpeechChecks;
use App\Core\Database\Migration\RuntimeSteps\R109SubtitleLineCounts;
use App\Core\Database\Migration\RuntimeSteps\R10JobFileMatch;
use App\Core\Database\Migration\RuntimeSteps\R110TemporaryEpisodeTitlesHandle;
use App\Core\Database\Migration\RuntimeSteps\R111KeptSpeechChecksMeetTheCrossingRule;
use App\Core\Database\Migration\RuntimeSteps\R112PlexmatchNoLines;
use App\Core\Database\Migration\RuntimeSteps\R113NewSubtitlesReadAgainForTheirAudioCheck;
use App\Core\Database\Migration\RuntimeSteps\R114KeptSpeechChecksMeetTodaysRules;
use App\Core\Database\Migration\RuntimeSteps\R115ReportUnitRows;
use App\Core\Database\Migration\RuntimeSteps\R116TitleTagChanges;
use App\Core\Database\Migration\RuntimeSteps\R117ComparisonsWithTracksOnly;
use App\Core\Database\Migration\RuntimeSteps\R118SameShowChecks;
use App\Core\Database\Migration\RuntimeSteps\R119SpeechReadOnTheClockFromZero;
use App\Core\Database\Migration\RuntimeSteps\R11JobFileEffect;
use App\Core\Database\Migration\RuntimeSteps\R120SpeechOfVideosWithoutTrackDelays;
use App\Core\Database\Migration\RuntimeSteps\R121OwedWorkFromRuntime;
use App\Core\Database\Migration\RuntimeSteps\R122EmbeddedSubtitleAnalysisSaysBlank;
use App\Core\Database\Migration\RuntimeSteps\R123Waveforms;
use App\Core\Database\Migration\RuntimeSteps\R124ImageBasedSubtitlesHandle;
use App\Core\Database\Migration\RuntimeSteps\R125OwedWorkFromRuntimeIntoTheLedger;
use App\Core\Database\Migration\RuntimeSteps\R126GroupListItemRows;
use App\Core\Database\Migration\RuntimeSteps\R127ConnectionOutages;
use App\Core\Database\Migration\RuntimeSteps\R128PlexProviderEpisodes;
use App\Core\Database\Migration\RuntimeSteps\R129SubtitleTaskPairHandles;
use App\Core\Database\Migration\RuntimeSteps\R12JobFileReport;
use App\Core\Database\Migration\RuntimeSteps\R130AlertsOfDeletedNewSubtitles;
use App\Core\Database\Migration\RuntimeSteps\R131OcrReadings;
use App\Core\Database\Migration\RuntimeSteps\R13JobSettings;
use App\Core\Database\Migration\RuntimeSteps\R14JobFileOutputIds;
use App\Core\Database\Migration\RuntimeSteps\R15MediaManagerOptionKeys;
use App\Core\Database\Migration\RuntimeSteps\R16DisposableCaches;
use App\Core\Database\Migration\RuntimeSteps\R17ConfigurationState;
use App\Core\Database\Migration\RuntimeSteps\R18JobSettingsToMain;
use App\Core\Database\Migration\RuntimeSteps\R19RemainingSchemaNames;
use App\Core\Database\Migration\RuntimeSteps\R20EmbeddedSubtitleAnalysisResults;
use App\Core\Database\Migration\RuntimeSteps\R21MediaServerMatchMisses;
use App\Core\Database\Migration\RuntimeSteps\R22MediaServerPendingReads;
use App\Core\Database\Migration\RuntimeSteps\R23ScanUnreadableFiles;
use App\Core\Database\Migration\RuntimeSteps\R24PendingReadRescanRequests;
use App\Core\Database\Migration\RuntimeSteps\R25Tasks;
use App\Core\Database\Migration\RuntimeSteps\R26PendingReadOrigins;
use App\Core\Database\Migration\RuntimeSteps\R27JobFileMonitorIndexes;
use App\Core\Database\Migration\RuntimeSteps\R28ConnectionFailureMessages;
use App\Core\Database\Migration\RuntimeSteps\R29TriggerReceipts;
use App\Core\Database\Migration\RuntimeSteps\R30TitleFolderEvidence;
use App\Core\Database\Migration\RuntimeSteps\R31TaskFileList;
use App\Core\Database\Migration\RuntimeSteps\R32ScanFollowedLinks;
use App\Core\Database\Migration\RuntimeSteps\R33ApiIdempotencyKeys;
use App\Core\Database\Migration\RuntimeSteps\R34NotificationDeliveries;
use App\Core\Database\Migration\RuntimeSteps\R35NotificationDeliveryClaims;
use App\Core\Database\Migration\RuntimeSteps\R36NotificationMessageIds;
use App\Core\Database\Migration\RuntimeSteps\R37JobFileTrackReverts;
use App\Core\Database\Migration\RuntimeSteps\R38TrashRecordsToMain;
use App\Core\Database\Migration\RuntimeSteps\R39ScanMountPoints;
use App\Core\Database\Migration\RuntimeSteps\R40WatchScopePaths;
use App\Core\Database\Migration\RuntimeSteps\R41MetadataProviderOwedFetches;
use App\Core\Database\Migration\RuntimeSteps\R42MetadataProviderPasses;
use App\Core\Database\Migration\RuntimeSteps\R43MetadataProviderTokens;
use App\Core\Database\Migration\RuntimeSteps\R44MetadataProviderMatching;
use App\Core\Database\Migration\RuntimeSteps\R45OwedFetchesPerConnection;
use App\Core\Database\Migration\RuntimeSteps\R46PendingReadsWaitOnLibraryScans;
use App\Core\Database\Migration\RuntimeSteps\R47MetadataProviderConversionMisses;
use App\Core\Database\Migration\RuntimeSteps\R48MediaServerScanFills;
use App\Core\Database\Migration\RuntimeSteps\R49OwedReadsAndFetchRetries;
use App\Core\Database\Migration\RuntimeSteps\R50MatchCandidateFacts;
use App\Core\Database\Migration\RuntimeSteps\R51RecentChangeCursors;
use App\Core\Database\Migration\RuntimeSteps\R52LibraryFillsPerConnection;
use App\Core\Database\Migration\RuntimeSteps\R53OwedFetchesWithCredits;
use App\Core\Database\Migration\RuntimeSteps\R54TriggerRefusals;
use App\Core\Database\Migration\RuntimeSteps\R55ScanWatchIntakeReads;
use App\Core\Database\Migration\RuntimeSteps\R56ScanActionHandles;
use App\Core\Database\Migration\RuntimeSteps\R57MediaManagerRescanHolds;
use App\Core\Database\Migration\RuntimeSteps\R58TriggerRefusalRuns;
use App\Core\Database\Migration\RuntimeSteps\R59TaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R60TableFamilies;
use App\Core\Database\Migration\RuntimeSteps\R61PurgeRunFileIndexes;
use App\Core\Database\Migration\RuntimeSteps\R62UnusedCacheIndex;
use App\Core\Database\Migration\RuntimeSteps\R63ScanJoins;
use App\Core\Database\Migration\RuntimeSteps\R64SevenTaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R65TaskCatalogHandles;
use App\Core\Database\Migration\RuntimeSteps\R66SubtitleContentFacts;
use App\Core\Database\Migration\RuntimeSteps\R67PlexProviderRequests;
use App\Core\Database\Migration\RuntimeSteps\R68OwedTrackListings;
use App\Core\Database\Migration\RuntimeSteps\R69PlexProviderCallers;
use App\Core\Database\Migration\RuntimeSteps\R70ProviderLaneStates;
use App\Core\Database\Migration\RuntimeSteps\R71MediaServerFileAbsences;
use App\Core\Database\Migration\RuntimeSteps\R72PlexProviderLeftOut;
use App\Core\Database\Migration\RuntimeSteps\R73ProviderRowsOfConnectionsNotInUse;
use App\Core\Database\Migration\RuntimeSteps\R74SubtitleTimingComparisons;
use App\Core\Database\Migration\RuntimeSteps\R75SourceRowsOfConnectionsNotInUse;
use App\Core\Database\Migration\RuntimeSteps\R76MediaSubtitleRequests;
use App\Core\Database\Migration\RuntimeSteps\R77SubtitleComparisonReferenceStamp;
use App\Core\Database\Migration\RuntimeSteps\R78LockTaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R79SubtitleContentFactsLanguage;
use App\Core\Database\Migration\RuntimeSteps\R80SubtitleContentFindings;
use App\Core\Database\Migration\RuntimeSteps\R81TvdbTaskHandle;
use App\Core\Database\Migration\RuntimeSteps\R82MediaServerFillTries;
use App\Core\Database\Migration\RuntimeSteps\R83ScanOwedTitleReads;
use App\Core\Database\Migration\RuntimeSteps\R84SubtitleDownloadAsks;
use App\Core\Database\Migration\RuntimeSteps\R85TableChangeCounts;
use App\Core\Database\Migration\RuntimeSteps\R86OwedReadCountsWithoutOldPlexRequests;
use App\Core\Database\Migration\RuntimeSteps\R87PlexProviderAskedId;
use App\Core\Database\Migration\RuntimeSteps\R88EpisodeOrderReads;
use App\Core\Database\Migration\RuntimeSteps\R89TrackEditLeftStates;
use App\Core\Database\Migration\RuntimeSteps\R90OwedSidecarMoves;
use App\Core\Database\Migration\RuntimeSteps\R91OwedSidecarMovesUnfinishedSince;
use App\Core\Database\Migration\RuntimeSteps\R92SharedCounts;
use App\Core\Database\Migration\RuntimeSteps\R93ScanOwedHandovers;
use App\Core\Database\Migration\RuntimeSteps\R94KeptFolderViews;
use App\Core\Database\Migration\RuntimeSteps\R95SharedTitleSets;
use App\Core\Database\Migration\RuntimeSteps\R96SubtitleDownloadAway;
use App\Core\Database\Migration\RuntimeSteps\R97KeptFolderViewReads;
use App\Core\Database\Migration\RuntimeSteps\R98KeptFlatOrders;
use App\Core\Database\Migration\RuntimeSteps\R99MediaManagerReadPaces;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFreeSpace;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Brings the attached runtime.db to {@see SCHEMA_VERSION}, gated by `PRAGMA runtime.user_version`.
 *
 * | runtime.db state | What happens |
 * |---|---|
 * | At SCHEMA_VERSION or above | Nothing. |
 * | No tables | {@see RuntimeSchema::ensure()} and a stamp, in one transaction. |
 * | Populated, from MIN_SUPPORTED_VERSION | Each pending {@see RuntimeMigrationStep}, stamping after each, then the {@see RuntimeSchema} sweep. |
 * | Populated, below MIN_SUPPORTED_VERSION | A failure, and runtime.db is left unchanged. |
 *
 * The fresh build is one transaction, because a second process that saw some tables and no
 * stamp would read runtime.db as too old. {@see SchemaMigrator} calls this on every boot.
 */
final class RuntimeSchemaMigrator
{
    /** The runtime schema version, stamped in `PRAGMA runtime.user_version`. */
    public const int SCHEMA_VERSION = 131;

    /**
     * The oldest runtime schema version that can be brought current. It is the runtime version
     * every install at the main floor, {@see SchemaMigrator::MIN_SUPPORTED_VERSION}, already has.
     */
    public const int MIN_SUPPORTED_VERSION = 9;

    /**
     * The ordered steps from MIN_SUPPORTED_VERSION up to SCHEMA_VERSION, one per version.
     *
     * @return list<RuntimeMigrationStep>
     */
    public static function migrationSteps(): array
    {
        return [
            new R10JobFileMatch(),
            new R11JobFileEffect(),
            new R12JobFileReport(),
            new R13JobSettings(),
            new R14JobFileOutputIds(),
            new R15MediaManagerOptionKeys(),
            new R16DisposableCaches(),
            new R17ConfigurationState(),
            new R18JobSettingsToMain(),
            new R19RemainingSchemaNames(),
            new R20EmbeddedSubtitleAnalysisResults(),
            new R21MediaServerMatchMisses(),
            new R22MediaServerPendingReads(),
            new R23ScanUnreadableFiles(),
            new R24PendingReadRescanRequests(),
            new R25Tasks(),
            new R26PendingReadOrigins(),
            new R27JobFileMonitorIndexes(),
            new R28ConnectionFailureMessages(),
            new R29TriggerReceipts(),
            new R30TitleFolderEvidence(),
            new R31TaskFileList(),
            new R32ScanFollowedLinks(),
            new R33ApiIdempotencyKeys(),
            new R34NotificationDeliveries(),
            new R35NotificationDeliveryClaims(),
            new R36NotificationMessageIds(),
            new R37JobFileTrackReverts(),
            new R38TrashRecordsToMain(),
            new R39ScanMountPoints(),
            new R40WatchScopePaths(),
            new R41MetadataProviderOwedFetches(),
            new R42MetadataProviderPasses(),
            new R43MetadataProviderTokens(),
            new R44MetadataProviderMatching(),
            new R45OwedFetchesPerConnection(),
            new R46PendingReadsWaitOnLibraryScans(),
            new R47MetadataProviderConversionMisses(),
            new R48MediaServerScanFills(),
            new R49OwedReadsAndFetchRetries(),
            new R50MatchCandidateFacts(),
            new R51RecentChangeCursors(),
            new R52LibraryFillsPerConnection(),
            new R53OwedFetchesWithCredits(),
            new R54TriggerRefusals(),
            new R55ScanWatchIntakeReads(),
            new R56ScanActionHandles(),
            new R57MediaManagerRescanHolds(),
            new R58TriggerRefusalRuns(),
            new R59TaskHandles(),
            new R60TableFamilies(),
            new R61PurgeRunFileIndexes(),
            new R62UnusedCacheIndex(),
            new R63ScanJoins(),
            new R64SevenTaskHandles(),
            new R65TaskCatalogHandles(),
            new R66SubtitleContentFacts(),
            new R67PlexProviderRequests(),
            new R68OwedTrackListings(),
            new R69PlexProviderCallers(),
            new R70ProviderLaneStates(),
            new R71MediaServerFileAbsences(),
            new R72PlexProviderLeftOut(),
            new R73ProviderRowsOfConnectionsNotInUse(),
            new R74SubtitleTimingComparisons(),
            new R75SourceRowsOfConnectionsNotInUse(),
            new R76MediaSubtitleRequests(),
            new R77SubtitleComparisonReferenceStamp(),
            new R78LockTaskHandles(),
            new R79SubtitleContentFactsLanguage(),
            new R80SubtitleContentFindings(),
            new R81TvdbTaskHandle(),
            new R82MediaServerFillTries(),
            new R83ScanOwedTitleReads(),
            new R84SubtitleDownloadAsks(),
            new R85TableChangeCounts(),
            new R86OwedReadCountsWithoutOldPlexRequests(),
            new R87PlexProviderAskedId(),
            new R88EpisodeOrderReads(),
            new R89TrackEditLeftStates(),
            new R90OwedSidecarMoves(),
            new R91OwedSidecarMovesUnfinishedSince(),
            new R92SharedCounts(),
            new R93ScanOwedHandovers(),
            new R94KeptFolderViews(),
            new R95SharedTitleSets(),
            new R96SubtitleDownloadAway(),
            new R97KeptFolderViewReads(),
            new R98KeptFlatOrders(),
            new R99MediaManagerReadPaces(),
            new R100ShortenLongPathsHandle(),
            new R101RenameFilesTaskHandle(),
            new R102SharedQuerySets(),
            new R103OrderReadsWithoutMarks(),
            new R104NewSubtitleAlerts(),
            new R105RenamedTaskHandles(),
            new R106OrderFollowUps(),
            new R107SpeechProfiles(),
            new R108SpeechChecks(),
            new R109SubtitleLineCounts(),
            new R110TemporaryEpisodeTitlesHandle(),
            new R111KeptSpeechChecksMeetTheCrossingRule(),
            new R112PlexmatchNoLines(),
            new R113NewSubtitlesReadAgainForTheirAudioCheck(),
            new R114KeptSpeechChecksMeetTodaysRules(),
            new R115ReportUnitRows(),
            new R116TitleTagChanges(),
            new R117ComparisonsWithTracksOnly(),
            new R118SameShowChecks(),
            new R119SpeechReadOnTheClockFromZero(),
            new R120SpeechOfVideosWithoutTrackDelays(),
            new R121OwedWorkFromRuntime(),
            new R122EmbeddedSubtitleAnalysisSaysBlank(),
            new R123Waveforms(),
            new R124ImageBasedSubtitlesHandle(),
            new R125OwedWorkFromRuntimeIntoTheLedger(),
            new R126GroupListItemRows(),
            new R127ConnectionOutages(),
            new R128PlexProviderEpisodes(),
            new R129SubtitleTaskPairHandles(),
            new R130AlertsOfDeletedNewSubtitles(),
            new R131OcrReadings(),
        ];
    }

    /**
     * Migrates the runtime schema attached to the main connection.
     *
     * The payload is how many bytes the forward walk left free inside runtime.db, measured as
     * {@see SchemaMigrator::upgradeFreedBytes()} measures the main file, and 0 when nothing
     * walked.
     *
     * @return Result<int>
     */
    public function migrate(SqliteConnection $main, LoggerInterface $logger): Result
    {
        $currentVersion = (int) $main->querySingle('PRAGMA runtime.user_version');
        if ($currentVersion >= self::SCHEMA_VERSION) {
            return Result::successWithInt(0, 'runtime.db schema is current.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->isFresh($main)) {
            return $this->createFresh($main, $logger);
        }

        if ($currentVersion < self::MIN_SUPPORTED_VERSION) {
            $message = sprintf(
                'runtime.db is at schema v%d, and the oldest version Tabularr can migrate from is v%d. '
                . 'runtime.db holds only what Tabularr can rebuild, so stop Tabularr, delete runtime.db '
                . 'with its -wal and -shm, and start it again. It has been left unchanged.',
                $currentVersion,
                self::MIN_SUPPORTED_VERSION,
            );
            $logger->error($message, LogCategory::forClass(self::class));

            return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        $freeBytesBefore = SqliteFreeSpace::bytes($main, RuntimeDatabase::SCHEMA_ALIAS);
        $ddl = new RuntimeDdlOperations();
        foreach (self::migrationSteps() as $step) {
            if ($step->targetVersion() <= $currentVersion) {
                continue;
            }

            $stepResult = $step->apply($main, $ddl, $logger);
            if ($stepResult->isFailure()) {
                $logger->error(sprintf(
                    'runtime.db step to v%d (%s) failed: %s. runtime.db left at v%d; it retries on the next boot.',
                    $step->targetVersion(),
                    $step->describe(),
                    $stepResult->getMessage(),
                    $currentVersion,
                ), LogCategory::forClass(self::class));

                return $stepResult;
            }

            $main->exec('PRAGMA runtime.user_version = ' . $step->targetVersion());
            $currentVersion = $step->targetVersion();
        }

        (new RuntimeSchema())->ensure($main);
        $main->exec('PRAGMA runtime.user_version = ' . self::SCHEMA_VERSION);
        $logger->verbose('runtime.db migrated forward to schema version ' . self::SCHEMA_VERSION . '.', LogCategory::forClass(self::class));
        $freeBytesAfter = SqliteFreeSpace::bytes($main, RuntimeDatabase::SCHEMA_ALIAS);
        $freed = $freeBytesBefore === null || $freeBytesAfter === null ? 0 : max(0, $freeBytesAfter - $freeBytesBefore);

        return Result::successWithInt($freed, 'runtime.db migrated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Builds runtime.db to the current shape and stamps it in one transaction.
     *
     * @return Result<int>
     */
    private function createFresh(SqliteConnection $main, LoggerInterface $logger): Result
    {
        // A failed BEGIN leaves the attachment unready so the next boundary retries it.
        $opened = $main->exec('BEGIN IMMEDIATE');
        if ($opened === false) {
            return Result::databaseFailure('Could not open a transaction for the fresh runtime.db build: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        (new RuntimeSchema())->ensure($main);
        $main->exec('PRAGMA runtime.user_version = ' . self::SCHEMA_VERSION);

        if ($main->exec('COMMIT') === false) {
            $message = 'Could not commit the fresh runtime.db build: ' . $main->lastErrorMsg();
            $main->exec('ROLLBACK');
            $logger->error($message, LogCategory::forClass(self::class));

            return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(0, 'runtime.db created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the attached runtime.db holds no table at all. */
    private function isFresh(SqliteConnection $main): bool
    {
        return (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        ) === 0;
    }
}
