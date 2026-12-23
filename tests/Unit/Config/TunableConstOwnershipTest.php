<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\TestCase;

/**
 * The fence for the developer-curated half of {@see \App\Config\SettingsRegistry}. Every
 * tunable-shaped constant. A timeout, TTL, page size, flush interval, threshold, debounce
 * window, batch size, or anything else a developer might plausibly tweak. Belongs on the
 * registry as a plain `public const`, so tuning it means editing one file. A tunable buried
 * in a service is the exact scattering the registry exists to end.
 *
 * This scans all of `src/` for `const` declarations whose name carries a tunable token
 * (the {@see self::NAME_TOKENS} list) and fails on any that is neither on the registry nor
 * in {@see self::ALLOWLIST}. It is a ratchet: it ships green with the entire pre-sweep
 * inventory allowlisted, each move-batch deletes the entries it relocates, and a NEW
 * scattered tunable fails the build from its first commit. Before the sweep even finishes.
 *
 * The scan is name-based and deliberately type-agnostic: an untyped `const SUGGESTION_LIMIT`
 * is just as scattered as a typed one, so matching on the type keyword would leave an
 * obvious evasion.
 *
 * Two exemptions are wholesale (a namespace, not a per-const line), because centralizing
 * them would recreate a known bug:
 * - `App\Tasks\User\*`. Tier-3 task-option defaults single-source their `#[Task]` schema
 * defaults; a registry copy is the fabricated-tier-3-default bug.
 * - `App\MediaProcessing\*`. Value-object defaults that surface as task-option defaults;
 * same reasoning, different namespace.
 *
 * The registry file itself is skipped. It is where these live, not where they scatter.
 */
final class TunableConstOwnershipTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../src';

    /**
 * The words that make a const name tunable-shaped, each a regex for one or two whole
 * `_`-separated segments of the name. A segment match keeps `WINDOWS_NETWORK_TYPE` and
 * `EVENTS_FLUSHED` out, which a substring match caught.
 *
 * @var list<string>
 */
    private const array NAME_TOKENS = [
        'TIMEOUTS?', 'TTL', 'THRESHOLDS?', 'LIMITS?', 'INTERVALS?', 'RETR[A-Z]*', 'DELAYS?',
        'WINDOW', 'BATCH(?:ES)?', 'FLUSH', 'DEBOUNCE', 'PAGE_SIZE', 'CHUNKS?', 'CONCURREN[A-Z]*',
        'WORKERS', 'BUDGETS?', 'COOLDOWNS?', 'GRACE', 'STALE', 'EXPIR[A-Z]*', 'DEFAULTS?', 'IDLE', 'REUSE',
    ];

    /**
 * Directory fragments whose whole subtree is exempt (see the class docblock). Matched
 * against the forward-slash relative path.
 *
 * @var list<string>
 */
    private const array EXEMPT_DIRS = [
        'Tasks/User/',
        'MediaProcessing/',
    ];

    /**
 * The deliberate exceptions, keyed by `Relative/Path.php::CONST_NAME`, value = the
 * reason it is NOT on the registry. Two kinds:
 *
 * - STAYS. A true invariant (tweaking it means the program is wrong) or a tier-3
 * feeder that must single-source a task's `#[Task]` default from outside its
 * namespace. Permanent.
 * - DERIVATION. A const *defined in terms of* a registry const (`= SettingsRegistry::X`).
 * The relationship is domain knowledge that belongs at the use site; only the base
 * value moved. Permanent.
 *
 * MOVER entries are seeded here so the fence is green on the day it lands, and each
 * move-batch deletes the entries it relocates. When the sweep is done this list is only
 * the STAYS and DERIVATIONs.
 *
 * @var array<string, string>
 */
    private const array ALLOWLIST = [
        // STAYS (permanent)
        'Library/Scanner/Progress/MediaInfoStep.php::COST_WORKERS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which the scan step that spends it declares, because a person does not change a measurement and a new scan step touches only itself.',
        'Connections/Registry/ConnectionScanWeights.php::DEFAULT_HELD_ALBUM_MICROSECONDS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which a connection type that measures none of its own gets, declared where a type\'s scan costs are, because a person does not change a measurement and the scan steps that read it may not be named from the foundation layer.',
        'Connections/Registry/ConnectionScanWeights.php::DEFAULT_TITLE_MICROSECONDS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which a connection type that measures none of its own gets, declared where a type\'s scan costs are, because a person does not change a measurement and the scan steps that read it may not be named from the foundation layer.',
        'Connections/Registry/ConnectionScanWeights.php::DEFAULT_OWED_READ_MICROSECONDS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which a connection type that measures none of its own gets, declared where a type\'s scan costs are, because a person does not change a measurement and the scan steps that read it may not be named from the foundation layer.',
        'Connections/Registry/ConnectionScanWeights.php::DEFAULT_FORCED_TITLE_MICROSECONDS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which a connection type that measures none of its own gets, declared where a type\'s scan costs are, because a person does not change a measurement and the scan steps that read it may not be named from the foundation layer.',
        'Connections/Registry/ConnectionScanWeights.php::DEFAULT_SERIES_TITLE_MICROSECONDS'
            => 'STAY: a cost the scan\'s progress bar was measured to take, which a connection type that measures none of its own gets, declared where a type\'s scan costs are, because a person does not change a measurement and the scan steps that read it may not be named from the foundation layer.',
        'Tasks/AudioTracks/AbstractAddAudioTrackTask.php::DEFAULT_EVERY_LANGUAGE'
            => 'STAY: tier-3 feeder, the default of an option both Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD declare in #[Task(defaults)], held on their shared base so the two cannot differ.',
        'Library/Files/ReleaseSampleRule.php::DEFAULT_LONGEST_SAMPLE_MINUTES'
            => 'STAY: tier-3 feeder, the default of Longest Sample, which Remove Release Leftover Files declares in #[Task(defaults)] and the duplicate finders and the ReleaseSamples fact read too, held on the rule they share so a sample is one thing for all of them.',
        'Tasks/AudioTracks/AbstractAddAudioTrackTask.php::DEFAULT_MAKE_DEFAULT'
            => 'STAY: tier-3 feeder, the default of an option both Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD declare in #[Task(defaults)], held on their shared base so the two cannot differ.',
        'Tasks/AudioTracks/AbstractAddAudioTrackTask.php::DEFAULT_TRACK_TITLE'
            => 'STAY: tier-3 feeder, the default of an option both Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD declare in #[Task(defaults)], held on their shared base so the two cannot differ.',
        'Core/Database/Migration/FileLineageSplit.php::ROWS_PER_BATCH'
            => 'STAY: the file rows a schema step that runs once reads at a time, which holds its heap to a batch under the update process\'s memory_limit, with no run of its own for a person to tune it on.',
        'Core/Database/Migration/Steps/V357JobMessageIsFailureCount.php::BATCH'
            => 'STAY: the job rows a schema step that runs once reads at a time, which holds its heap to a batch under the update process\'s memory_limit, with no run of its own for a person to tune it on.',
        'Web/Presenters/LongList.php::CHUNK_BYTES'
            => 'STAY: how many bytes of a long list\'s rows the view packs at a time, which changes no answer, only how much of the list is in memory at once.',
        'Web/Controllers/PathNavController.php::FIRST_BATCH'
            => 'STAY: how many entries of a folder the path bar\'s first ask takes, which changes no answer, only how soon a folder that holds a subfolder answers.',
        'Web/Controllers/PathNavController.php::BATCH_GROWTH'
            => 'STAY: how much each later ask of the path bar\'s check grows, which changes no answer, only how many asks a folder of files takes.',
        'Core/Database/Migration/Steps/V304ShortenTitleFloor.php::OLD_DEFAULT'
            => 'STAY: the default a saved run held before schema step 304, a fact about databases written before it that the step reads, not a value anyone tunes.',
        'Core/Database/Migration/Steps/V304ShortenTitleFloor.php::NEW_DEFAULT'
            => 'STAY: the default schema step 304 writes in place of the old one, which stays as it was when the step shipped, whatever default the task has later, so it is not a value anyone tunes.',
        'Core/Database/Migration/Steps/V305SubtitleLanguagesKeepDefault.php::OLD_DEFAULT'
            => 'STAY: the default a saved run held before schema step 305, a fact about databases written before it that the step reads, not a value anyone tunes.',
        'Core/Database/Migration/Steps/V305SubtitleLanguagesKeepDefault.php::NEW_DEFAULT'
            => 'STAY: the default schema step 305 writes in place of the old one, which stays as it was when the step shipped, whatever default the task has later, so it is not a value anyone tunes.',
        'Core/Database/Migration/Steps/V306AudioLanguagesKeepDefault.php::OLD_DEFAULT'
            => 'STAY: the default a saved run held before schema step 306, a fact about databases written before it that the step reads, not a value anyone tunes.',
        'Core/Database/Migration/Steps/V306AudioLanguagesKeepDefault.php::NEW_DEFAULT'
            => 'STAY: the default schema step 306 writes in place of the old one, which stays as it was when the step shipped, whatever default the task has later, so it is not a value anyone tunes.',
        'Core/Database/Migration/Steps/V324EnglishDefaultsKeepEnm.php::DEFAULT_LISTS'
            => 'STAY: the defaults saved runs held before schema step 324 and the ones the step writes in their place, facts about databases written before it that stay as they were when the step shipped, so they are not values anyone tunes.',
        'Core/Database/Migration/Steps/V326TaskDefaultsMatchTheirNames.php::OLD_DEFAULTS'
            => 'STAY: the defaults saved runs of seven tasks held before schema step V326, a fact about databases written before it that the step reads, not a value anyone tunes.',
        'Backup/SettingsBundle/SettingsBundleService.php::TASK_DEFAULTS_VERSION'
            => 'STAY: the settings file format written after seven tasks turned their extra work off, a fact about files written before it that the import reads, not a value anyone tunes.',
        'Tasks/Execution/ExactCutsOption.php::DEFAULT'
            => 'STAY: tier-3 feeder, the default of Exact Cuts, which Split Multi-Episode Files and Join Video Parts declare in #[Task(defaults)] and the timeline dialog reads, held on the option they share so the two tasks and the dialog cannot differ.',
        'Tasks/Execution/TaskPresetTransfer.php::OLD_DEFAULTS_VERSION'
            => 'STAY: the preset JSON format written before seven tasks turned their extra work off, a fact about strings written before it that the import reads, not a value anyone tunes.',
        'Core/Lifecycle/ServerProcessMemo.php::STALE_SECONDS'
            => 'STAY: how old a stopped php -S development server\'s memo file must be before the next one deletes it, which only keeps that temp folder from growing and runs on no install, so it is not a value anyone tunes.',
        'Web/Setup/SetupWebhookJobs.php::STALE_SECONDS'
            => 'STAY: how long a webhook job may run before its record reads it as ended without a result, which follows from SetupTriggers::APP_STEP_SECONDS, the longest one app takes to answer, and is not a value anyone tunes.',
        'Web/Query/FolderCountLock.php::RETRY_MICROSECONDS'
            => 'STAY: how often a request that waits for the folder count of another worker tries the lock again, a detail of the wait that FolderCountLock::WAIT_SECONDS bounds, not a value anyone tunes.',
        'Web/Query/SharedQuerySets.php::GRACE_SECONDS'
            => 'STAY: how long a replaced or evicted shared set stays after its last read, which outlasts any request that reads it on the other worker, a detail of the shared store that changes no answer and that no one tunes.',
        'Web/Query/MediaTableWhereBuilder.php::SEEK_COUNT_LIMIT'
            => 'STAY: the name of the bound parameter that stops a count, whose value comes from SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS, not a value anyone tunes.',
        'Library/Files/MediaFileRepository.php::DELETED_BETWEEN_LIMIT'
            => 'STAY: a bound on rows that retired together within a minute, which a restore reads to find the files set aside with a video, not a value anyone tunes.',
        'Tasks/TrackEdit/TrackEditConversion.php::DEFAULT'
            => 'STAY: the default of the Edit Tracks option Convert Unsupported Videos to MKV, which the schema of the task, its launch, and the dialog read from the class that owns the option.',
        'Core/Utils/SubtitleNameLabels.php::DEFAULT'
            => 'STAY: the word a subtitle file name uses for a default subtitle, a naming convention of other programs, not a value anyone tunes.',
        'Core/Files/FileTransfer.php::COMPARE_CHUNK_BYTES'
            => 'STAY: how much of each file a stopped move\'s comparison reads at a time, a read size that changes no answer.',
        'Core/Files/EdgeHash.php::CHUNK_BYTES'
            => 'STAY: the bytes at each end of a file that a library scan hashes into media_files.edge_hash, so another value would make every stored hash differ, not a value anyone tunes.',
        'Tasks/Execution/TaskLifecycleService.php::READ_DETAILED_AND_RETRY'
            => 'STAY: the origin that a run of Read Detailed MediaInfo and Run Again stores in jobs.origin, a name, not a value anyone tunes.',
        'Web/Services/SelectionFileListing.php::LIMIT'
            => 'STAY: how many file names the fold of the Delete, Move, and Copy dialogs lists before it counts the rest, a bound on its size that no one tunes.',
        'Web/Api/BazarrWebhookCall.php::LANGUAGE_NAME_LIMIT'
            => 'STAY: the longest language name kept from a Bazarr call, longer than any language\'s name, which no one tunes.',
        'Web/Services/SystemSummaryReader.php::EVENT_WINDOW'
            => 'STAY: the 24 hours GET /api/v1/system/summary promises in its spec and the dashboard guides, so a change is an API change.',
        'Notifications/ChatMessageChoices.php::DEFAULT_TEMPLATE'
            => "STAY: the template that sends the event's own sentence, which the plan fixes and no one tunes.",
        'Notifications/NotificationRetryPolicy.php::RETRYABLE_CLIENT_ERRORS'
            => 'STAY: the HTTP statuses that mean try again, which HTTP defines and no one tunes.',
        'Notifications/NotificationRetryPolicy.php::RETRY_AFTER_STATUSES'
            => 'STAY: the HTTP statuses whose Retry-After a receiver means, which HTTP defines.',
        'Connections/Tvdb/TvdbEpisodeMapper.php::PAGE_SIZE'
            => 'STAY: the episodes TheTVDB answers on one page, which its API fixes.',
        'Connections/Tvdb/TvdbTitles.php::UPDATES_WINDOW_DAYS'
            => 'STAY: a day inside the 90 days the TheTVDB updates feed answers, which its API fixes.',
        'Core/Process/PosixTimeout.php::KILLED_AFTER_GRACE_EXIT_CODE'
            => 'STAY: the status GNU timeout reads after its KILL, 128 plus 9, which POSIX shells define.',
        'Core/Process/PosixTimeout.php::KILLED_AFTER_GRACE_SIGNAL'
            => "STAY: KILL's signal number, which PHP's exec() reports for a process KILL ended.",
        'Core/Process/WindowsPriority.php::IDLE_PRIORITY_CLASS'
            => 'STAY: the priority class number of the Windows API, which Windows defines.',
        'Notifications/Script/ScriptCommand.php::BATCH_EXTENSIONS'
            => 'STAY: the extensions Windows runs through cmd.exe, which Windows defines.',
        'Notifications/Script/ScriptTargetSender.php::SETTING_TIME_LIMIT'
            => 'STAY: the key a Script target stores its limit under, not the limit itself.',
        'Tasks/Facts/ReleaseNames.php::DEFAULT_STREAMING_PLATFORMS'
            => 'STAY: a tier-3 feeder that names the registry value, so a script task attribute can read it.',
        'Tasks/TrackSelection/TrackTaskOption.php::DEFAULTS'
            => 'STAY: tier-3 option defaults shared by the track tasks and their attributes.',
        'Tasks/TrackSelection/TrackTaskOption.php::DEFAULT_LIST'
            => 'STAY: the empty selection default read by the shared task option mapper.',
        'Tasks/TrackSelection/TrackTaskOption.php::POSITION_DEFAULTS'
            => 'STAY: tier-3 position defaults shared by the removal task attributes.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_AUDIO_CODECS'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_CHAPTERS'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_COMMENTARY_TRACKS'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_DESTINATION_FOLDER'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_HIDDEN_FILES'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_LANGUAGES'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Extraction/AbstractTrackExtractionTask.php::DEFAULT_OVERWRITE_EXISTING'
            => 'STAY: tier-3 feeder shared by the extraction tasks and their attribute defaults.',
        'Tasks/Batch/Results/FileReport.php::REASON_RUN_TIME_LIMIT'
            => 'STAY: a resolution reason shared by the engine and monitor, rather than a numeric limit.',
        'Tasks/Batch/Results/FileReport.php::REASON_RUN_TIME_LIMIT_STOPPED'
            => 'STAY: a resolution reason shared by the engine and monitor, rather than a numeric limit.',
        'Tasks/Batch/Results/FileReport.php::CHANGED_BEFORE_RUN_TIME_LIMIT'
            => 'STAY: a summary code shared by the engine and monitor, rather than a numeric limit.',
        'Auth/ApiTokenExpiry.php::DEFAULT'
            => 'STAY: not a tunable, and caught only because an enum names its own fallback case '
             . 'DEFAULT. It is which of the four Expires choices a mint form opens on and an '
             . 'unreadable choice falls back to, and the four are a closed vocabulary in the same '
             . 'file. A deployment that set it to something else would not tune anything, it would '
             . 'name a case that does not exist. It sits here for the same reason a refusal string '
             . 'does.',
        'Core/Diagnostics/HostFirewall.php::BUDGET_SECONDS'
            => 'STAY: install-time only. It bounds how long the install report may spend asking firewalld '
             . 'and ufw, and the report runs before any settings file exists, so no setting could reach '
             . 'it. A longer budget would only hold the end of an install behind a firewall that does not '
             . 'answer.',
        'Core/Process/VersionBannerCheck.php::TIMEOUT_SECONDS'
            => 'STAY: how long a program may take to print its version before it counts as not the '
             . 'tool. A real tool answers in well under a second, so no deployment tunes it, and a '
             . 'longer wait would only delay the refusal of a program that is not the tool.',
        'Core/Process/XdgMimeTypeLookup.php::TIMEOUT_SECONDS'
            => 'STAY: how long the desktop may take to name a file\'s type before the opener refuses '
             . 'the file. The lookup reads a few bytes and answers in well under a second, so no '
             . 'deployment tunes it, and a longer wait would only hold a click behind a dead mount.',
        'Core/Files/DirectoryWriteProbe.php::DELETE_RETRY_MS'
            => 'STAY: how long a write probe tries a refused delete again, about half a second, which '
             . 'outlasts the moment an indexer or a virus scanner holds a new file open. No deployment '
             . 'tunes it, because a longer wait only slows every probe of a folder that really refuses.',
        'Web/PresetBrowser/LibraryDrawTurn.php::RETRY_MICROSECONDS'
            => 'STAY: how often a drawing of a preset on the library tries the lock again while the '
             . 'drawing of the same page before it stops, every 50 ms, which a dropped drawing reaches '
             . 'at its next step. No deployment tunes it, because the wait is bounded by WAIT_MILLISECONDS '
             . 'and a slower try only delays the newer drawing.',
        'Tasks/Execution/TaskDeadline.php::STOP_READ_INTERVAL_SECONDS'
            => 'STAY: how often a run reads its stop request between two files, once a second, which '
             . 'keeps a run over many small files from one database read per file. No deployment tunes '
             . 'it, because Stop also ends the worker and the read only covers a worker that was not ended.',
        'Core/Files/MacMountListing.php::TIMEOUT_SECONDS'
            => "STAY: how long the Mac's `mount` listing may take before the scan reads no table. It "
             . 'reads the kernel list and answers at once even beside a dead share, so no deployment '
             . 'tunes it, and a longer wait would only hold a scan behind a hung command.',
        'Tools/Provisioning/CurlToolDownloader.php::CONNECT_TIMEOUT_SECONDS'
            => 'STAY: install-time only. This bounds reaching an upstream download host while a tool is '
             . 'being fetched; the running app never uses it, so there is no deployment whose behavior '
             . 'it would tune. The transfer itself is deliberately NOT time-bounded (a slow connection is '
             . 'legitimate) — a stalled one is caught by the low-speed guard beside it instead.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_PROCESSED'
            => 'STAY: not a knob but a fallback WORD — the participle used when a task declares no '
             . 'processedVerb ("10 files processed"). The tunable thing is the per-task verb, and it '
             . 'already has an owner: `#[Task(processedVerb: ...)]`. A registry copy is the fabricated '
             . 'tier-3 default the App\Tasks\User exemption above exists to prevent, one layer up.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_MUTATION_CHANGE'
            => 'STAY: fallback WORD for Mutation-profile changeVerb ("modified"), same reason as '
             . 'DEFAULT_PROCESSED — owned by `#[Task(changeVerb: ...)]`, not a settings key.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_METADATA_CHANGE'
            => 'STAY: fallback WORD for Metadata-profile changeVerb ("updated"), same reason as '
             . 'DEFAULT_MUTATION_CHANGE.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_FINDER_PROCESSED'
            => 'STAY: fallback WORD for a Finder-profile processedVerb ("checked"), same reason as '
             . 'DEFAULT_PROCESSED.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_MATCH'
            => 'STAY: fallback WORD for a Finder\'s match ("Found"), owned by '
             . '`#[Task(resultWords: ...)]`, same reason as DEFAULT_MUTATION_CHANGE.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_RELATED'
            => 'STAY: fallback WORD for a Finder\'s context row ("Related"), same reason as '
             . 'DEFAULT_MATCH.',
        'Tasks/Execution/Models/TaskResultWording.php::DEFAULT_NOT_MATCH'
            => 'STAY: fallback WORD for a file a Finder checked and passed ("Not a match"), same '
             . 'reason as DEFAULT_MATCH.',
        'Core/Diagnostics/ProcessMemoryReader.php::DEFAULT_PROC_ROOT'
            => 'STAY: the Linux procfs mount point. Not a knob — the parameter it defaults exists '
             . 'only so unit tests can point at a fixture tree; a deployment that changed it would '
             . 'simply stop reading process memory.',
        'Core/Diagnostics/HostResources.php::DEFAULT_PROC_ROOT'
            => 'STAY: the same Linux procfs mount point as ProcessMemoryReader above, for the '
             . 'same reason — the parameter it defaults exists only so unit tests can point at '
             . 'a fixture tree, and a deployment that changed it would simply stop reporting '
             . 'the host figures on its startup banner.',
        'Core/Diagnostics/HostResources.php::DEFAULT_CGROUP_ROOT'
            => 'STAY: the kernel-fixed cgroup filesystem mount point, read to find this '
             . 'process\'s CPU quota when sizing an automatic worker pool. Same category as the '
             . 'DEFAULT_PROC_ROOT entries above — the parameter it defaults exists only so unit '
             . 'tests can point at a fixture tree, and a deployment that changed it would simply '
             . 'stop noticing its own container limits.',
        'MediaInfo/Worker/MediaFileReferences.php::SEARCH_CHUNK_BYTES'
            => 'STAY: how much of a fixed stretch is read at once, which changes no answer.',
        'Streaming/Mp4BoxReader.php::TABLE_CHUNK_BYTES'
            => 'STAY: how much of a table is read at once, which changes no answer.',
        'Tasks/System/StatisticsWriterBackfillDuty.php::BATCH'
            => 'STAY: how many files one look takes from the database at once, which changes no answer.',
        'Tasks/System/StatisticsWriterBackfillDuty.php::BUDGET_SECONDS'
            => 'STAY: how long one tick of the background runner reads before the runner turns to its '
             . 'other duties, which sets only the pace of a read every file gets once.',
        'Tasks/System/MediaInfoDerivationDuty.php::BATCH'
            => 'STAY: how many files one transaction works out, which changes no answer.',
        'Tasks/System/MediaInfoDerivationDuty.php::BUDGET_SECONDS'
            => 'STAY: how long one tick of the background runner works before the runner turns to its '
             . 'other duties, which sets only the pace of a pass every waiting file gets once.',
        'Config/AppDataRoot.php::HLS_LIMIT_FILE'
            => 'STAY: the name of the session file that holds a limit, not the limit itself, in the list of the data root names.',
        'Streaming/HlsOutputDuty.php::LIMIT_FILE'
            => 'STAY: the name of the session file that holds a limit, not the limit itself.',
        'Streaming/MatroskaSegment.php::DEFAULT_TIMESTAMP_SCALE'
            => 'STAY: the TimestampScale the Matroska specification assigns a file that names '
             . 'none, one millisecond per tick. It is a fact about the file format, and a '
             . 'different value would misread every cue time in such a file.',
        'Streaming/MatroskaKeyframeIndex.php::ID_DEFAULT_DURATION'
            => 'STAY: the EBML ID of the DefaultDuration element of a Matroska track. It is a fact '
             . 'of the file format that names the element, not a duration anyone tunes.',
        'Streaming/PlexWebSegmentDrops.php::CHROMIUM_PARSE_CHUNK_BYTES'
            => 'STAY: the piece size Chromium parses an appended media segment in, measured in '
             . 'Chrome 152. The prediction has to match the browser, so another value would only '
             . 'name the wrong segments.',
        'Core/Http/RequestBodyMemory.php::ZEND_CHUNK'
            => 'STAY: what PHP takes from the system at once. It is a fact about PHP\'s memory manager, and '
             . 'another value would only make the bound on a body wrong.',
        'Core/Files/MountTable.php::DEFAULT_MOUNTS_PATH'
            => 'STAY: the Linux mount table, in the same category as the DEFAULT_PROC_ROOT entries '
             . 'above — the parameter it defaults exists only so unit tests can point at a fixture '
             . 'file, and a deployment that changed it would simply stop noticing that its database '
             . 'directory is on a network share.',
        'Core/Files/ConfiguredMounts.php::DEFAULT_FSTAB_PATH'
            => 'STAY: the Linux table of configured mounts, beside DEFAULT_MOUNTS_PATH. The parameter it '
             . 'defaults exists only so unit tests can point at a fixture file, and a deployment that '
             . 'changed it would read a trash folder on an unmounted share as gone.',
        'Core/Files/BindMounts.php::DEFAULT_MOUNTINFO_PATH'
            => 'STAY: the Linux table of this process\'s mounts with their roots, beside DEFAULT_MOUNTS_PATH. '
             . 'The parameter it defaults exists only so unit tests can point at a fixture file, and a '
             . 'deployment that changed it would index a bind-mounted folder twice.',
        'Core/Files/VolumeIdentity.php::DEFAULT_UUID_FOLDER'
            => 'STAY: the Linux folder of filesystem UUID links, beside DEFAULT_MOUNTS_PATH. The '
             . 'parameter it defaults exists only so unit tests can point at a fixture folder, and a '
             . 'deployment that changed it would record a source in place of a disk\'s UUID.',
        'Core/Diagnostics/ProcessSupervisionReader.php::DEFAULT_CGROUP_PATH'
            => 'STAY: the kernel-fixed path to the current process\'s cgroup. Same category as '
             . 'DEFAULT_PROC_ROOT above — the parameter it defaults exists only so unit tests can '
             . 'point at a fixture file, and a deployment that changed it would simply stop being '
             . 'able to name its own supervising unit.',
        'Library/Scanner/Parallel/LaneSupervisor.php::MEMORY_LIMIT_ENV'
            => 'STAY: an environment VARIABLE NAME, not a limit — the channel a lane child reads its '
             . 'parent\'s memory ceiling from, sitting beside SCOPE_ENV and CACHE_ENV which the scan '
             . 'happens not to match. The value it carries is never chosen here: it is whatever '
             . 'ini_get(\'memory_limit\') reads in the worker, which the task\'s own memory_limit_mb '
             . 'option already owns (WorkerMemoryLimit). A registry row would invent a second, '
             . 'competing answer to a question that is already settled one tier up.',
        'MetadataProvider/Models/TvdbId.php::LIMIT'
            => 'STAY: a fact about TheTVDB, the first number that is none of its ids, which sits far '
             . 'above the largest it has issued and below the stand-ins a Sonarr that serves another '
             . 'source\'s data writes. A person who changed it would make the app take a stand-in for '
             . 'a TheTVDB id, so there is nothing to tune.',
        'Library/Files/TrashRemovalReason.php::EXPIRED'
            => 'STAY: a stored vocabulary value, exactly like its siblings in DeleteReason — the '
             . 'literal written into media_file_trash_entries.deleted_reason when the retention sweeper '
             . 'unlinked a trash copy, and read back to render "expired by retention". Caught only '
             . 'because the scan matches "EXPIR". Nothing is tunable about it: changing the string '
             . 'in a deployment would not adjust any behavior, it would orphan every row already '
             . 'written. The real tunable is the registry\'s tasks.trash.retention_days.',
        'Library/FileUse/MediaCompletenessInspector.php::TIMEOUT_MARKER'
            => 'STAY: a wire token — '
             . 'the literal bin/windows/run-tail-decode.ps1 prints when it had to kill a probe, so '
             . 'the caller can tell "the watchdog fired" from "ffmpeg answered". The scan matches '
             . '"TIMEOUT"; the real tunable is the registry\'s '
             . 'FILE_USE_COMPLETENESS_TIMEOUT_SECONDS, which this const deliberately is not.',
        'Auth/SessionLifetime.php::KEY_EXPIRES_AT'
            => 'STAY: a $_SESSION key NAME (the string "_auth_expires_at"), not a duration. The '
             . 'scan is name-based, so "EXPIR" matches it; the actual tunable behind this — how '
             . 'long "Remember me" lasts — is the registry row security.remember_me_days.',
        'Core/Utils/StringUtils.php::DEFAULT_REPLACEMENT_CHARACTER'
            => 'STAY: tier-3 feeder — it IS StripSpecialCharacters::$replacement_character default '
             . '(App\\Tasks\\User), and the Servarr rename processors take the same default.',
        'Core/Database/MainDatabase.php::DEFAULT_FILE_NAME'
            => 'STAY: deployment database filename — docs/ops reference it; an invariant.',
        'Library/Factories/LibraryOptionsFactory.php::DEFAULT_EPISODE_RANGE_PATTERN'
            => 'STAY: parser grammar (regex), not a tunable value.',
        'MediaTable/Fields/MediaTableMetadata.php::DEFAULT_COLUMN_PRESET_ID'
            => 'STAY: row identifier wired to ui_presets data — an invariant.',
        'MediaTable/Fields/MediaTableMetadata.php::DEFAULT_FILTER_PRESET_ID'
            => 'STAY: row identifier wired to ui_presets data — an invariant.',
        'MediaTable/Fields/MediaColumnReferenceCatalog.php::DEFAULT_COLUMN_LABELS'
            => 'The short header words of the built-in column layout, such as Year, which app/column-builder repeats, not a value to tune.',
        'Config/Deployment/WebServerSize.php::WORKERS_SETTING'
            => 'The setting key the workers are stored under, not a number of them.',
        'Config/Deployment/WebServerSize.php::WORKERS_VARIABLE'
            => 'The environment variable that names the workers, a deployment contract.',
        'Config/Deployment/StartedWebServerSize.php::WORKERS_VARIABLE'
            => 'The name of the variable the Caddyfile hands each request with the number of workers the server started with, not a number of them.',
        'Config/Cli/RunOptions.php::MASTER_DEFAULT_SETTINGS'
            => 'STAY: tier-2 overlay wiring (app_settings key => OptionSpec overrideKey), coupled to applyMasterDefaults() — not a tunable value.',
        'Web/Controllers/TaskPartialsController.php::PAGE_SIZE_SETTING_KEY'
            => 'STAY: a settings-KEY identifier string (app_settings key name), not a tunable value.',
        'Web/Controllers/ScheduleController.php::MINIMUM_INTERVAL_SETTING_KEY'
            => 'STAY: a settings-KEY identifier string (app_settings key name), not a tunable value. The floor itself is the registry key schedules.minimum_interval_minutes.',
        'Web/PresetPreview/PresetPreview.php::PAGE_SIZE'
            => 'STAY: a bound above the size of the invented library the preset website draws, so one page holds it all.',
        'Web/Api/V1/Http/PageRequest.php::DEFAULT_LIMIT'
            => 'STAY: the page size api/openapi.yaml publishes for every v1 collection. A script relies on it, so it is part of the API contract, not a knob.',
        'Web/Api/V1/Http/PageRequest.php::MAX_LIMIT'
            => 'STAY: the largest page api/openapi.yaml publishes for every v1 collection, part of the API contract, not a knob.',
        'Web/Api/V1/Controllers/JobsController.php::DEFAULT_TRIGGER_SOURCE'
            => 'STAY: the triggerSource label api/openapi.yaml publishes as the default of POST /jobs. Scripts filter jobs by it, so it is part of the API contract, not a knob.',
        'Tasks/Batch/Processors/BatchProcessor.php::BATCH_LOOP_CHILD_SEGMENTS'
            => 'STAY: PerfTrace segment-name list mirroring which probes are direct batch_loop children — structural instrumentation wiring, not a tunable value.',

        'Library/Statistics/LibraryStatisticsCache.php::MARKED_STALE_KEY'
            => 'STAY: the key a stored statistics payload carries its stale mark under, not a value anyone tunes.',

        'Core/Logging/Logger.php::EVENT_THRESHOLD'
            => 'STAY: the events channel deliberately has no knob. A log line is not an event, so nothing below "something went wrong" belongs in runtime.events at any log setting — putting it on the registry would re-offer the setting this design removed (docs/LOGGING.md "Events").',

        // DERIVATIONS (permanent)
        'Core/Background/BackgroundRunner.php::LEASE_STALE_SECONDS'
            => 'DERIVATION: lease staleness == supervisor staleness; references the registry base.',

        // MOVERS (burned down as each is relocated; empty at end of sweep)
    ];

    /**
 * A tunable const declared in src/ but neither on the registry nor allowlisted is a new
 * scattering. Fail, naming it. This catches both mutation directions:
 * a fresh `const int FAKE_TIMEOUT = 1` in any service, and deleting an allowlist entry
 * whose const is still in place.
 */
    public function testEveryTunableConstIsOnTheRegistryOrExplicitlyAllowlisted(): void
    {
        $unexpected = [];
        foreach ($this->detectedTunableConsts() as $identity) {
            if (!array_key_exists($identity, self::ALLOWLIST)) {
                $unexpected[] = $identity;
            }
        }
        sort($unexpected);

        self::assertSame(
            [],
            $unexpected,
            "These tunable-shaped constants live outside App\\Config\\SettingsRegistry and are "
            . "not allowlisted. Move each onto the registry as a `public const` and reference it "
            . "at the use site, or — only if it is a true invariant or a tier-3 feeder — add it "
            . "to ALLOWLIST with a reason:\n  " . implode("\n  ", $unexpected),
        );
    }

    /**
 * The mirror, keeping the ratchet honest: an allowlist entry whose const no longer
 * exists is stale. Someone moved or renamed the const but left the exception behind,
 * so the fence now silently permits a name it should re-scrutinize.
 */
    public function testNoAllowlistEntryIsStale(): void
    {
        $detected = $this->detectedTunableConsts();

        $stale = [];
        foreach (array_keys(self::ALLOWLIST) as $identity) {
            if (!in_array($identity, $detected, true)) {
                $stale[] = $identity;
            }
        }
        sort($stale);

        self::assertSame(
            [],
            $stale,
            "These ALLOWLIST entries point at a tunable const that the scan no longer finds. "
            . "If you moved the const to the registry, delete its allowlist entry; if you "
            . "renamed it, update the entry:\n  " . implode("\n  ", $stale),
        );
    }

    /**
 * The scan is only a fence if it actually finds the shapes it is meant to police.
 * Anchored on the two permanent allowlist kinds (a STAY and a DERIVATION) so it stays
 * valid through the whole move-batch burndown. A mover would vanish as it relocates.
 */
    public function testTheScanFindsKnownTunables(): void
    {
        $detected = $this->detectedTunableConsts();

        self::assertContains(
            'Core/Database/MainDatabase.php::DEFAULT_FILE_NAME',
            $detected,
            'the fence must still see the permanent STAY consts (name token: DEFAULT)',
        );
        self::assertContains(
            'Core/Background/BackgroundRunner.php::LEASE_STALE_SECONDS',
            $detected,
            'the fence must still see the permanent DERIVATION consts (name token: STALE)',
        );
    }

    /**
 * Every `Relative/Path.php::CONST_NAME` in src/ whose const name carries a tunable
 * token, excluding the registry itself and the two exempt namespaces.
 *
 * @return list<string>
 */
    private function detectedTunableConsts(): array
    {
        $tokens = implode('|', self::NAME_TOKENS);
        // Optional type keyword (int/float/string/bool/array/FQCN…) then the token-carrying
        // ALL-CAPS name, then `=`. The all-caps name never collides with the lowercase type,
        // and backtracking lets the optional type fall away for untyped consts.
        $pattern = '/\bconst\s+(?:[A-Za-z_][A-Za-z0-9_|?\\\\]*\s+)?'
            . '((?:[A-Z0-9]+_)*(?:' . $tokens . ')(?:_[A-Z0-9]+)*)\s*=/';

        $found = [];
        foreach ($this->appPhpFiles() as $relPath => $source) {
            foreach (self::EXEMPT_DIRS as $exempt) {
                if (str_contains($relPath, $exempt)) {
                    continue 2;
                }
            }
            if (preg_match_all($pattern, $source, $matches) > 0) {
                foreach ($matches[1] as $constName) {
                    $found[] = $relPath . '::' . $constName;
                }
            }
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /**
 * All `src/**.php` sources keyed by forward-slash path relative to src/, excluding
 * SettingsRegistry.php (where these consts are supposed to live).
 *
 * @return array<string, string>
 */
    private function appPhpFiles(): array
    {
        $root = (string) realpath(self::APP_DIR);
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if ($file->getFilename() === 'SettingsRegistry.php') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $sources[$rel] = (string) file_get_contents($file->getPathname());
        }

        return $sources;
    }
}
