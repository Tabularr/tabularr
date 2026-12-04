<?php

declare(strict_types=1);

namespace App\Core\Logging;

/** Declares the channels shared across classes or dedicated to a diagnostic concern. */
final class LogChannel
{
    public const string ACTIVE_CARDS = 'ActiveCards';
    public const string CLI = 'CLI';
    public const string COLUMN_PRESET_SAVE = 'ColumnPresetSave';
    public const string COMMAND = 'CMD';
    public const string CONNECTION_ROOT_FOLDER_PROBE = 'ConnectionRootFolderProbe';
    /** The log category of a connection test, which the Test button strips from its message. */
    public const string CONNECTION_TESTER = 'ConnectionTester';
    public const string HLS = 'HLS';
    public const string FSWATCH = 'fswatch';
    public const string INOTIFYWAIT = 'inotifywait';
    public const string LIBRARY_SCAN = 'LibraryScanner';
    public const string MERCURE_DIAGNOSTICS = 'MercureDiag';
    public const string PARALLEL_ENRICHMENT = 'ParallelEnrichment';
    public const string PERFORMANCE = 'Perf';
    /** The Windows watch backend's name, in the duty's messages and on its diagnostic lines. */
    public const string READ_DIRECTORY_CHANGES = 'ReadDirectoryChangesW';
    public const string SCAN_ACTIVITY_DIAGNOSTICS = 'ScanActivityDiag';
    public const string SCAN_BUTTON_DIAGNOSTICS = 'ScanButtonDiag';
    public const string SCAN_ENRICH_LANE = 'ScanEnrichLane';
    public const string SCAN_MEMORY = 'ScanMemory';
    /** The subtitle fixer's console identity, which the Fix subtitle files task prints on its lines. */
    public const string SUBFIXER = 'SubFixer';
    public const string SUBTITLE_ANALYSIS = 'SubtitleAnalysis';
    public const string SUBTITLE_APPLY = 'SubtitleApply';
    public const string SUBTITLE_INVENTORY = 'SubtitleInventory';
    public const string SUBTITLE_MANAGER = 'SubtitleManager';
    public const string SUBTITLE_NAMING = 'SubtitleNaming';
    public const string SUBTITLE_PLAN = 'SubtitlePlan';
    public const string SUBTITLE_PREVIEW = 'SubtitlePreview';
    /** The category of the lines the background runner writes into a running job's log. */
    public const string TASK_STALL = 'TaskStallDuty';
    public const string WEB_URL_IDENTITY_PROBE = 'WebUrlIdentityProbe';

    private function __construct() {}
}
