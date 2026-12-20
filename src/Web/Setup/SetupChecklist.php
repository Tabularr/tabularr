<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolLocation;
use App\Core\Process\ToolLocator;
use App\Core\Process\ToolSource;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\Files\LibraryFileCount;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Watch\WatcherCapability;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\UnschedulableTaskSchedules;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Config\FeatureSetting;
use App\Web\Config\SettingsDestination;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\TriggerSources;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use App\Web\Security\NetworkAccess;
use App\Web\Services\ThemeDiscovery;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The setup checklist: one line per part of the setup, each read from the settings that hold
 * it, so a change on any settings page shows here on the next read.
 *
 * It stores nothing. The setup keeps no state of its own, and every answer comes from the
 * services the settings pages read.
 */
final class SetupChecklist
{
    /** The First Scan line's value while a library scan runs or waits before every library has had its first scan. */
    public const string FIRST_SCAN_RUNNING = 'Running';

    /** What a step says first while it is not saved in Setup and the person made what it sets up elsewhere. */
    public const string NOT_SAVED = 'Not saved in ' . NameMark::OPEN . 'Setup' . NameMark::CLOSE . '.';

    /** The words a sentence starts with for a count from one to nine. */
    private const array COUNT_WORDS = [1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine'];

    /** The schedule that scans every library. */
    private const string LIBRARY_SCAN = 'library-scan';

    /** The schedule that backs up the database. */
    private const string DATABASE_BACKUP = 'database-backup';

    /** The schedule that looks for a newer release. */
    private const string UPDATE_CHECK = 'update-check';

    /** The descriptions the Welcome step gives the three themes it offers. */
    private const array THEME_DETAILS = [
        'light' => 'Light backgrounds everywhere',
        'dark'  => 'Dark backgrounds everywhere',
        'auto'  => "Follows this device's light or dark setting",
    ];

    /** The media tools a first scan and the file tasks need, each with the binaries it ships. */
    private const array TOOL_GROUPS = [
        'MediaInfo'  => [ExternalTool::MediaInfo],
        'FFmpeg'     => [ExternalTool::Ffmpeg, ExternalTool::Ffprobe],
        'MKVToolNix' => [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit],
    ];

    public function __construct(
        private readonly Config                   $config,
        private readonly ThemeDiscovery           $themeDiscovery,
        private readonly ConnectionRegistry       $connectionRegistry,
        private readonly ProviderLocaleCatalog    $providerLocales,
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly UserRepository           $userRepository,
        private readonly ToolLocator              $toolLocator,
        private readonly ScheduleRepository       $scheduleRepository,
        private readonly TriggerRepository        $triggerRepository,
        private readonly LibraryFirstScans        $firstScans,
        private readonly LibraryFileCount         $mediaFiles,
        private readonly DateFormatterFactory     $dateFormatterFactory,
        private readonly ResultHandler            $resultHandler,
        private readonly FirstScanRuns            $firstScanRuns,
        private readonly WatcherCapability        $watcherCapability,
        private readonly UnschedulableTaskSchedules $unschedulable,
        private readonly ProviderAvailability     $providerAvailability,
    ) {}

    /** @return list<SetupLine> The lines in checklist order. */
    public function lines(): array
    {
        return [
            $this->theme(),
            $this->connections(),
            $this->libraries(),
            $this->signIn(),
            $this->changesToFiles(),
            $this->trashFolder(),
            $this->mediaTools(),
            $this->libraryScan(),
            $this->triggers(),
            $this->backupsAndUpdates(),
            ...array_map($this->feature(...), Feature::cases()),
            $this->firstScanLine(),
        ];
    }

    private function theme(): SetupLine
    {
        $theme = $this->config->settingString('general.theme');
        $label = $this->themeDiscovery->discover()[$theme] ?? ucfirst($theme);

        return new SetupLine('Theme', SetupStep::Welcome, SetupMark::Done, $label, self::THEME_DETAILS[$theme] ?? '', SettingsDestination::General, 'appearance', 'Theme: ' . $label);
    }

    private function connections(): SetupLine
    {
        $names = [];
        $off = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if ($connection->enabled) {
                $names[] = $connection->name;
            } else {
                $off[] = $connection->name;
            }
        }
        $language = $this->languageLabel($this->config->settingString('metadata.provider_language'));
        $languageLine = 'Provider Language ' . $language;
        // A connection that is off reads nothing, so it is named apart and not counted.
        $offLine = $off === [] ? '' : self::listPhrase($off) . (count($off) === 1 ? ' is off. ' : ' are off. ');
        $made = self::listedOn(count($names) + count($off), 'connection', 'connections', SettingsDestination::Connections);
        if ($names === []) {
            return new SetupLine('Connections', SetupStep::Connections, SetupMark::Todo, $off === [] ? 'None added' : 'None on', $offLine . $languageLine, SettingsDestination::Connections, made: $made);
        }

        return new SetupLine(
            'Connections',
            SetupStep::Connections,
            SetupMark::Done,
            CountFormatter::format(count($names)) . ($off === [] ? ' added' : ' on'),
            self::listPhrase($names) . '. ' . $offLine . $languageLine,
            SettingsDestination::Connections,
            brief: self::listPhrase($names),
            made: $made,
        );
    }

    private function libraries(): SetupLine
    {
        $names = array_map(static fn($library): string => $library->name, $this->libraryRegistry->getLibraries());
        if ($names === []) {
            return new SetupLine('Libraries', SetupStep::Libraries, SetupMark::Todo, 'None added', 'Each library is a set of folders Tabularr scans', SettingsDestination::Libraries);
        }

        return new SetupLine('Libraries', SetupStep::Libraries, SetupMark::Done, CountFormatter::format(count($names)), self::listPhrase($names), SettingsDestination::Libraries, brief: CountFormatter::withNoun(count($names), 'library', 'libraries'), made: self::listedOn(count($names), 'library', 'libraries', SettingsDestination::Libraries));
    }

    private function signIn(): SetupLine
    {
        $method = AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod());
        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;
        $on = $method->isEnabled() && $user instanceof User;
        $made = $user instanceof User && $user->username !== ''
            ? 'The sign-in account ' . $user->username . ' is set on ' . self::settingsPage(SettingsDestination::Security) . '.'
            : '';
        $detail = match (true) {
            !$user instanceof User || $user->username === '' => 'No password set, so anyone who can reach Tabularr opens it',
            !$method->isEnabled() => 'Anyone who can reach Tabularr opens it without the password of ' . $user->username,
            default => 'Username ' . $user->username,
        };
        // Disabled for Local Addresses lets every local visitor in under Local Network Only,
        // which is everyone who can connect, as AuthPolicy::allowsWithoutCredentials() reads it.
        if ($on
            && AuthRequirement::fromSetting($this->config->getSecurityAuthenticationRequired()) === AuthRequirement::DisabledForLocalAddresses
            && NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()) === NetworkAccess::LocalOnly) {
            $value = 'Off for local addresses, ' . $this->whoCanConnect();

            return new SetupLine('Sign-In', SetupStep::Security, SetupMark::Warn, $value, $detail . '. A visitor on the local network opens Tabularr without signing in', SettingsDestination::Security, brief: $value, made: $made);
        }
        $value = ($on ? 'On, ' : 'Off, ') . $this->whoCanConnect();

        return new SetupLine('Sign-In', SetupStep::Security, $on ? SetupMark::Done : SetupMark::Todo, $value, $detail, SettingsDestination::Security, brief: $value, made: $made);
    }

    /**
     * The Who Can Connect choice the Security step shows for the stored keys. A server that
     * listens on this computer alone answers nobody else, whatever Network Access says.
     */
    private function whoCanConnect(): string
    {
        $access = NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess());
        if (DesktopServer::runsHere() && ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING)) === ListenScope::ThisComputer) {
            return ListenScope::ThisComputer->label();
        }

        return $access->label();
    }

    private function changesToFiles(): SetupLine
    {
        $readOnly = $this->config->fileSettingBool('library_read_only');
        $outside = $this->config->fileSettingBool('tasks_outside_libraries');

        return new SetupLine(
            'Changes to Files',
            SetupStep::Safety,
            SetupMark::Done,
            $readOnly ? 'Read Only' : 'Read and Write',
            'Tasks Outside Libraries ' . ($outside ? 'Allowed' : 'Refused'),
            SettingsDestination::General,
            'safety',
            $readOnly ? 'Read Only' : 'Read and Write',
        );
    }

    private function trashFolder(): SetupLine
    {
        $folder = trim($this->config->fileSettingString('trash_dir'));
        if ($folder === '') {
            return new SetupLine('Trash Folder', SetupStep::Safety, SetupMark::Warn, 'Not set', 'Trashed files go to a hidden .trash folder in each library folder', SettingsDestination::Trash);
        }

        return new SetupLine('Trash Folder', SetupStep::Safety, SetupMark::Done, $folder, 'Trashed files go to this folder', SettingsDestination::Trash);
    }

    private function mediaTools(): SetupLine
    {
        $ready = [];
        $missing = [];
        $managedOnly = true;
        foreach (self::TOOL_GROUPS as $name => $tools) {
            $locations = array_map(fn(ExternalTool $tool): ?ToolLocation => $this->toolLocator->locate($tool), $tools);
            if (in_array(null, $locations, true)) {
                $missing[] = $name;
                continue;
            }
            $ready[] = $name;
            foreach ($locations as $location) {
                $managedOnly = $managedOnly && $location->source === ToolSource::Managed;
            }
        }

        if ($missing === []) {
            return new SetupLine(
                'Media Tools',
                SetupStep::Safety,
                SetupMark::Done,
                self::listPhrase($ready) . ' ready',
                $managedOnly ? "Tabularr's own pinned builds" : 'Found on this computer',
                SettingsDestination::Tools,
            );
        }

        $value = $ready === []
            ? self::listPhrase($missing) . ' missing'
            : self::listPhrase($ready) . ' ready, ' . self::listPhrase($missing) . ' missing';
        // A scan reads each file's tracks with MediaInfo, so without it the first scan fills no
        // track columns and the line is still to do. With it, a missing FFmpeg or MKVToolNix is
        // a warning, so a tool more never reads as a step less finished.
        $mediaInfoMissing = in_array('MediaInfo', $missing, true);
        $detail = $mediaInfoMissing ? 'A scan without MediaInfo reads no tracks' : self::missingToolsDetail($missing);

        return new SetupLine('Media Tools', SetupStep::Safety, $mediaInfoMissing ? SetupMark::Todo : SetupMark::Warn, $value, $detail, SettingsDestination::Tools);
    }

    /**
     * What waits for the tools that are missing, MediaInfo not among them.
     *
     * @param list<string> $missing
     */
    private static function missingToolsDetail(array $missing): string
    {
        $waits = [];
        if (in_array('FFmpeg', $missing, true)) {
            $waits[] = 'converting files, checking them, and playing them in the browser';
        }
        if (in_array('MKVToolNix', $missing, true)) {
            $waits[] = 'editing and extracting tracks in MKV files';
        }

        return 'Waiting for ' . (count($waits) === 1 ? 'it' : 'them') . ': ' . implode(', and ', $waits);
    }

    private function libraryScan(): SetupLine
    {
        $scan = $this->schedule(self::LIBRARY_SCAN);
        $recent = $this->schedule(ScheduleSeeder::RECENT_CHANGES);
        $value = $scan !== null && $scan->enabled ? $scan->cadence()->describe() : 'Off';
        // With nothing for it to ask, Get Recent Changes from Managers and Servers is left out of
        // the line, as the Automation step shows what it needs in place of its interval.
        $recentText = match (true) {
            $recent !== null && $this->unschedulable->connectionReason($recent) !== '' => '',
            $recent !== null && $recent->enabled => NameMark::fromStars(', *Get Recent Changes from Managers and Servers* ') . lcfirst($recent->cadence()->describeInterval()),
            default => NameMark::fromStars(', *Get Recent Changes from Managers and Servers* off'),
        };

        return new SetupLine(
            'Library Scan',
            SetupStep::Automation,
            $value === 'Off' ? SetupMark::Todo : SetupMark::Done,
            $value,
            $this->folderWatching() . $recentText,
            SettingsDestination::SystemSchedules,
            brief: $value === 'Off' ? 'Library Scan off' : $value,
        );
    }

    /** Whether folder watching is on for the library folders, as the Library Scan line says it. */
    private function folderWatching(): string
    {
        if (!$this->watcherCapability->isSupported()) {
            return 'Folder watching not available here';
        }
        $paths = 0;
        $watched = 0;
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                $paths++;
                $watched += $path->inotifyEnabled ? 1 : 0;
            }
        }

        return match (true) {
            $paths > 0 && $watched === $paths => 'Folder watching on',
            $watched === 0 => 'Folder watching off',
            default => 'Folder watching on ' . CountFormatter::format($watched) . ' of ' . CountFormatter::withNoun($paths, 'folder', 'folders'),
        };
    }

    private function triggers(): SetupLine
    {
        $listed = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        /** @var list<Trigger> $all */
        $all = $listed->isSuccess() ? $listed->getValue() : [];
        $sources = [];
        foreach ($all as $trigger) {
            if ($trigger->isEnabled) {
                $sources[$trigger->source] = TriggerSources::label($trigger->source);
            }
        }
        $address = trim($this->config->fileSettingString('server.app_address'));
        $detail = $address === '' ? 'Tabularr Address not set' : 'Tabularr Address ' . $address;
        if ($sources === []) {
            // A trigger is what an app calls, so without an app that sends one there is none to add.
            // Get Recent Changes from Managers and Servers and Library Scan still keep up without one, so none is worth a
            // look rather than left to do.
            return $this->connectsAMediaManager()
                ? new SetupLine('Triggers', SetupStep::Automation, SetupMark::Warn, 'None', $detail, SettingsDestination::Triggers)
                : new SetupLine('Triggers', SetupStep::Automation, SetupMark::Done, 'None needed', 'Sonarr, Radarr, and Lidarr call a trigger, and none is connected and on', SettingsDestination::Triggers);
        }

        $enabled = count(array_filter($all, static fn(Trigger $trigger): bool => $trigger->isEnabled));

        return new SetupLine('Triggers', SetupStep::Automation, SetupMark::Done, self::listPhrase(array_values($sources)), $detail, SettingsDestination::Triggers, brief: CountFormatter::withNoun($enabled, 'trigger', 'triggers'), made: self::listedOn($enabled, 'trigger', 'triggers', SettingsDestination::Triggers));
    }

    /** Whether an app that calls a trigger is connected and on, as the Automation step lists them. */
    private function connectsAMediaManager(): bool
    {
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            if (ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager) {
                return true;
            }
        }

        return false;
    }

    private function backupsAndUpdates(): SetupLine
    {
        $backup = $this->schedule(self::DATABASE_BACKUP);
        $update = $this->schedule(self::UPDATE_CHECK);
        $backupsOn = $backup !== null && $backup->enabled;
        $updatesOn = $update !== null && $update->enabled;
        $value = ($backupsOn ? 'Backups ' . lcfirst($backup->cadence()->describeInterval()) : 'Backups off')
            . ', ' . ($updatesOn ? 'update check ' . lcfirst($update->cadence()->describeInterval()) : 'update check off');
        $kept = $this->config->settingInt('backups.retention_count');
        $detail = $kept === 0 ? 'Every backup kept' : 'Newest ' . CountFormatter::withNoun($kept, 'backup', 'backups') . ' kept';

        return new SetupLine('Backups and Updates', SetupStep::Automation, $backupsOn ? SetupMark::Done : SetupMark::Warn, $value, $detail, SettingsDestination::Backups);
    }

    /**
     * A feature of the Features step, on or off. Both are a choice the person may make, so
     * neither is left to do, and the rail names each feature's state once the step is saved. A
     * feature with two switches, of which only one is on, names that one, as in "Shows Another Episode
     * only", and says what each of the two does now.
     *
     * A feature whose connection need is not met says what it needs, as the Features step does,
     * from {@see ProviderAvailability::unmetSentence()}, whatever its switches hold, because they
     * stay as saved and work once the connection is there. While that sentence names a connection
     * that has no API key, the line opens the Connections page, where the key is entered.
     */
    private function feature(Feature $feature): SetupLine
    {
        $need = $feature->connectionNeed();
        $needs = $need === null ? '' : $this->providerAvailability->unmetSentence($need);
        if ($need !== null && $needs !== '') {
            $namesConnection = $needs !== $need->sentence();

            return new SetupLine(
                $feature->label(),
                SetupStep::Features,
                SetupMark::Done,
                $needs,
                '',
                $namesConnection ? SettingsDestination::Connections : $feature->settingsPage(),
                $namesConnection ? '' : $feature->settingsSection(),
                // "Needs a media server" reads on as "Media Server Matching needs a media server",
                // and a sentence that names a connection without an API key follows a colon.
                brief: $feature->label() . ($namesConnection ? ': ' : ' ') . lcfirst($needs),
            );
        }
        $on = array_values(array_filter($feature->switches(), fn(FeatureSetting $switch): bool => $this->config->settingBool($switch->key)));
        $all = count($on) === count($feature->switches());
        $value = match (true) {
            $all => 'On',
            $on === [] => 'Off',
            default => ListWords::joined(array_map(static fn(FeatureSetting $switch): string => $switch->label, $on)) . ' only',
        };
        $detail = match (true) {
            $all && $feature === Feature::OnlinePresets => 'The preset builders offer the presets that people share on presets.tabularr.com',
            $all => rtrim($feature->lead(), '.'),
            $feature === Feature::NewSubtitles => NameMark::fromStars('No subtitle is listed, and the top bar shows no link to *New Subtitles*'),
            $feature === Feature::TitleMatching => 'No title is searched for by name, and the top bar shows Metadata Matches only while a title lacks a match it needs, a title was moved, a series waits for its episode order, or a media server shows a file as the wrong episode',
            $feature === Feature::OnlinePresets => NameMark::fromStars('Tabularr asks presets.tabularr.com for nothing, except for a preset link that you paste into *Import*'),
            $on === [] => 'No file that a media server shows as the wrong episode is listed or named in notifications',
            $on[0]->key === ShownEpisodeKind::Another->setting() => 'Files that a media server shows as the wrong episode are listed, and files that it matched to no episode are not',
            default => 'Files that a media server matched to no episode are listed, and files that it shows as the wrong episode are not',
        };

        return new SetupLine(
            $feature->label(),
            SetupStep::Features,
            SetupMark::Done,
            $value,
            $detail,
            $feature->settingsPage(),
            $feature->settingsSection(),
            brief: $feature->label() . ($on === [] ? ' off' : ' on'),
        );
    }

    /** The First Scan line alone, which the First Scan step's buttons read when a scan starts or ends. */
    public function firstScanLine(): SetupLine
    {
        $progressResult = $this->firstScans->progress()->log($this->resultHandler, __METHOD__);
        $progress = $progressResult->isSuccess() ? $progressResult->getValue() : ['paths' => 0, 'stamped' => 0, 'lastStampedAt' => null];
        $libraries = count($this->libraryRegistry->getLibraries());
        if ($progress['paths'] === 0) {
            return new SetupLine('First Scan', SetupStep::FirstScan, SetupMark::Todo, 'Not run', 'No library exists yet', AppDestination::Tasks, query: self::scanQuery(null));
        }
        if ($progress['stamped'] < $progress['paths'] || $progress['lastStampedAt'] === null) {
            $scanned = CountFormatter::format($progress['stamped']) . ' of ' . CountFormatter::withNoun($progress['paths'], 'folder', 'folders') . ' scanned';
            $active = $this->firstScanRuns->active();
            $percent = $active?->percent;

            return new SetupLine(
                'First Scan',
                SetupStep::FirstScan,
                SetupMark::Todo,
                $percent === null ? 'Not finished' : self::FIRST_SCAN_RUNNING,
                $percent === null ? $scanned : $percent . '% done, ' . $scanned,
                AppDestination::Tasks,
                progress: match (true) {
                    $percent !== null => 'Scanning, ' . $percent . '%',
                    $progress['stamped'] > 0 => $scanned,
                    default => '',
                },
                query: self::scanQuery($active === null ? $this->firstScanRuns->unfinished() : $active->id),
            );
        }

        $finishedAt = strtotime($progress['lastStampedAt'] . ' UTC');
        $date = $this->dateFormatterFactory->create()->styled('friendly_long', $finishedAt === false ? 0 : $finishedAt);
        $filesResult = $this->mediaFiles->count()->log($this->resultHandler, __METHOD__);
        $files = $filesResult->isSuccess() ? $filesResult->getValue() : 0;

        return new SetupLine(
            'First Scan',
            SetupStep::FirstScan,
            SetupMark::Done,
            'Finished on ' . $date,
            CountFormatter::withNoun($files, 'file', 'files') . ' in ' . CountFormatter::withNoun($libraries, 'library', 'libraries'),
            AppDestination::Tasks,
            brief: CountFormatter::withNoun($files, 'file', 'files'),
            query: self::scanQuery($this->firstScanRuns->finished()),
            made: $libraries === 1 ? 'The library has had its first scan.' : 'Every library has had its first scan.',
        );
    }

    /**
     * What the First Scan line's page opens on: its scan's run, or every run when it has none,
     * so no choice the page remembers hides a scan.
     *
     * @return array<string, int|string>
     */
    private static function scanQuery(?int $jobId): array
    {
        return $jobId === null
            ? ['date_range' => TaskDashboardDateRange::All->value, 'kind' => TaskDashboardKind::All->value]
            : ['job' => $jobId];
    }

    /**
     * The numbered steps a first run left to do, in rail order. A first scan that runs or
     * waits is not left.
     *
     * @param list<SetupLine> $lines
     * @return list<SetupStep>
     */
    public static function stepsLeft(array $lines): array
    {
        $left = [];
        foreach ($lines as $line) {
            if ($line->mark === SetupMark::Todo && $line->value !== self::FIRST_SCAN_RUNNING
                && $line->step->number() !== null && !in_array($line->step, $left, true)) {
                $left[] = $line->step;
            }
        }

        return $left;
    }

    /**
     * The lines as Summary shows them beside the rail: a line of a step that is not set is still
     * to do, whatever the settings hold, so Summary and the rail mark the same steps. A step is
     * set when the person saved it in Setup or made every part of it on a settings page, as
     * {@see self::madeOnSettings()} reads it. A line of a step that is not set, and that names
     * what the person made, such as the triggers added on Settings, says first that its step was
     * not saved in Setup.
     *
     * @param list<SetupLine> $lines
     * @param list<SetupStep> $saved The steps the person saved, from {@see SetupSavedSteps}.
     * @return list<SetupLine>
     */
    public static function asSaved(array $lines, array $saved): array
    {
        $set = array_values(array_filter(
            SetupStep::cases(),
            static fn(SetupStep $step): bool => in_array($step, $saved, true) || self::madeOnSettings(self::linesOf($lines, $step)),
        ));

        return array_map(static fn(SetupLine $line): SetupLine => in_array($line->step, $set, true) ? $line : new SetupLine(
            $line->name,
            $line->step,
            SetupMark::Todo,
            $line->value,
            $line->made === '' ? $line->detail : trim(self::NOT_SAVED . ' ' . $line->made . ' ' . $line->detail),
            $line->destination,
            $line->section,
            $line->brief,
            $line->progress,
            $line->query,
            $line->made,
        ), $lines);
    }

    /**
     * Whether the person made every part of a step on a settings page, so the step is set
     * without its Save: each of its lines is set and names what the person made, such as a
     * library added on the Libraries page. A step with a part the app ships as a default, such
     * as Automation's Library Scan schedule, never is, so a default never marks a step.
     *
     * @param list<SetupLine> $own The lines of one step.
     */
    public static function madeOnSettings(array $own): bool
    {
        return $own !== [] && array_filter($own, static fn(SetupLine $line): bool => $line->mark === SetupMark::Todo || $line->made === '') === [];
    }

    /**
     * @param list<SetupLine> $lines
     * @return list<SetupLine> The lines of `$step`, in checklist order.
     */
    private static function linesOf(array $lines, SetupStep $step): array
    {
        return array_values(array_filter($lines, static fn(SetupLine $line): bool => $line->step === $step));
    }

    /**
     * Each place's state on the setup's rail. One rule marks every step: a step is set once
     * none of its lines is still to do and the person saved it in Setup or made every part of it
     * on a settings page, so a default the app ships never marks one. A set step's state joins the short states of its lines. A step
     * still to do says what is under way, such as the first scan's progress, and a saved one
     * says what its lines left to do hold. A step that is not saved, and whose lines name what
     * the person made, says so, such as that the Connections page of Settings lists two connections.
     *
     * @param list<SetupLine> $lines
     * @param list<SetupStep> $saved The steps the person saved, from {@see SetupSavedSteps}.
     * @return array<string, array{done: bool, state: string}> Keyed by {@see SetupStep} value.
     */
    public static function stepStates(array $lines, array $saved): array
    {
        $states = [];
        $allDone = true;
        foreach (SetupStep::cases() as $step) {
            if ($step === SetupStep::Summary) {
                continue;
            }
            $own = self::linesOf($lines, $step);
            $done = self::madeOnSettings($own) || ($own !== [] && in_array($step, $saved, true)
                && array_filter($own, static fn(SetupLine $line): bool => $line->mark === SetupMark::Todo) === []);
            $briefs = array_values(array_filter(array_map(static fn(SetupLine $line): string => $line->brief, $own), static fn(string $brief): bool => $brief !== ''));
            $underWay = implode(', ', array_filter(array_map(static fn(SetupLine $line): string => $line->progress, $own), static fn(string $progress): bool => $progress !== ''));
            // A saved step that still has a line to do names what it holds, such as None added.
            $made = implode(' ', array_filter(array_map(static fn(SetupLine $line): string => $line->made, $own), static fn(string $made): bool => $made !== ''));
            $left = match (true) {
                in_array($step, $saved, true) => implode(', ', array_map(static fn(SetupLine $line): string => $line->value, array_filter($own, static fn(SetupLine $line): bool => $line->mark === SetupMark::Todo))),
                $made !== '' => self::NOT_SAVED . ' ' . $made,
                default => '',
            };
            $states[$step->value] = ['done' => $done, 'state' => $done ? implode(', ', $briefs) : ($underWay !== '' ? $underWay : $left)];
            $allDone = $allDone && $done;
        }
        $states[SetupStep::Summary->value] = ['done' => $allDone, 'state' => $allDone ? 'Every step set' : ''];

        return $states;
    }

    /** A seeded schedule by its system key, or null when it is missing. */
    private function schedule(string $systemKey): ?Schedule
    {
        $result = $this->scheduleRepository->getBySystemKey($systemKey)->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }

    /** The Provider Language picker's name for a stored language tag. */
    private function languageLabel(string $stored): string
    {
        foreach ($this->providerLocales->languageChoice($stored)['options'] as $option) {
            if ($option['value'] === $stored) {
                return $option['label'];
            }
        }

        return $stored;
    }

    /**
     * A sentence that says how many of a thing a settings page lists, such as "Two connections
     * are listed on" followed by the page's navigation path, or "" when it lists none.
     */
    private static function listedOn(int $count, string $singular, string $plural, SettingsDestination $page): string
    {
        if ($count <= 0) {
            return '';
        }

        return (self::COUNT_WORDS[$count] ?? CountFormatter::format($count)) . ' ' . ($count === 1 ? $singular . ' is' : $plural . ' are')
            . ' listed on ' . self::settingsPage($page) . '.';
    }

    /** A settings page as every sentence of Tabularr names it, by its navigation path from {@see AppLink::text()}. */
    private static function settingsPage(SettingsDestination $page): string
    {
        return AppLink::text($page);
    }

    /**
     * Names joined for a sentence with the serial comma, such as "Plex, Sonarr, and Radarr".
     *
     * @param list<string> $items
     */
    public static function listPhrase(array $items): string
    {
        return match (count($items)) {
            0 => '',
            1 => $items[0],
            2 => $items[0] . ' and ' . $items[1],
            default => implode(', ', array_slice($items, 0, -1)) . ', and ' . $items[count($items) - 1],
        };
    }
}
