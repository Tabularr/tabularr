<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * Every part of a screen a help page can claim that is neither a page nor a dialog.
 *
 * A subject is help that several screens share, such as how the three scans differ, which the
 * Libraries help tip and the Library Scans group on Settings → System Schedules both open. A help tip
 * or a group names it through `LearnMore::html()`, and the page that explains it claims it in
 * its `help` header. `tools/export-site-names.php` writes the ids and names into
 * `site/data/app-names.json`.
 */
enum HelpSubject: string
{
    /** How Scan, Scan & Update and Deep Scan & Update differ. */
    case ScanKinds = 'scan-kinds';

    /** What the app sends over the internet, when, and how to turn it off. */
    case Privacy = 'privacy';

    /** What a Plex agent is, and what each way of putting Tabularr into one changes. */
    case PlexAgents = 'plex-agents';

    /** What the Tabularr Metadata Provider needs before it can fill anything in. */
    case PlexProviderNeeds = 'plex-provider-needs';

    /** Why a change of a series' episode order in Plex can move watch marks, which the Set Episode Order in Media Servers dialog asks about. */
    case EpisodeOrderWatchHistory = 'episode-order-watch-history';

    /** Why Plex lists only some of TMDB's orders of a series, which the Set Episode Order in Media Servers dialog asks about. */
    case EpisodeOrderNotOffered = 'episode-order-not-offered';

    /** Why the watch history of some accounts can be neither saved nor put back, which the Set Episode Order in Media Servers dialog asks about. */
    case EpisodeOrderUnreadAccounts = 'episode-order-unread-accounts';

    /** What an order change does to a series that Plex holds in two libraries, which the Set Episode Order in Media Servers dialog asks about. */
    case EpisodeOrderTwoLibraries = 'episode-order-two-libraries';

    /** Why Rename Files to Episode Order keeps watch history, which its Keep Watch History option asks about. */
    case RenameKeepsWatchHistory = 'rename-keeps-watch-history';

    /** Why Write .plexmatch Files keeps watch history, which its Keep Watch History option asks about. */
    case WritePlexmatchKeepsWatchHistory = 'write-plexmatch-keeps-watch-history';

    /** Why Remove .plexmatch Files keeps watch history, which its Keep Watch History option asks about. */
    case RemovePlexmatchKeepsWatchHistory = 'remove-plexmatch-keeps-watch-history';

    /** Why a watched mark Plex is given back shows as watched today, which the Restore Watch History dialog asks about. */
    case WatchMarkDatedToday = 'watch-mark-dated-today';

    /** What each permission of a media server connection lets Tabularr change, which the connection's dialog asks about. */
    case ConnectionPermissions = 'connection-permissions';

    /** Why a subtitle checked on New Subtitles waits for a check again, which the review strip of Edit Subtitles asks about. */
    case NewSubtitleWaitsAgain = 'new-subtitle-waits-again';

    /** Why script tasks are off on a new install and what turning them on allows, which the Turn on Script Tasks section asks about. */
    case ScriptTasksOff = 'script-tasks-off';

    /** What each state of a script task means, which the list on Settings → Script Tasks shows. */
    case ScriptTaskStates = 'script-task-states';

    /** How to write a script task and where to put it, which Settings → Script Tasks asks while it lists none. */
    case WritingAScriptTask = 'writing-a-script-task';

    /** Which way of signing in to choose, which the Authentication section on Settings → Security asks. */
    case SignInMethods = 'sign-in-methods';

    /** Which proxies, networks, and certificates Tabularr trusts, which the Network and Certificates section on Settings → Security asks. */
    case NetworkAndCertificates = 'network-and-certificates';

    /** How a path on the server maps to the path the browsing computer reaches it by, which the Client Path Translation section on Settings → Media Table asks. */
    case ClientPathTranslation = 'client-path-translation';

    /** How each check tells that a file is in use, which the File Use Checks section on Settings → Tasks asks. */
    case FileUseChecks = 'file-use-checks';

    /** When a scan stops because it would mark too many files missing, which the Safety section on Settings → Scanning asks. */
    case ScanSafety = 'scan-safety';

    /** What a trigger does and how an app is set up to call one, which the list on Settings → Triggers asks. */
    case TriggersFromOtherApps = 'triggers-from-other-apps';

    /** Which time display and which timezone to choose, which the Date and Time section on Settings → General asks. */
    case DateAndTime = 'date-and-time';

    /** What an extension group is and how a field names one, which the Extension Groups section on Settings → Scanning asks. */
    case ExtensionGroups = 'extension-groups';

    /** The kind a `help` topic names a subject with, as in `subject:scan-kinds`. */
    public const string TOPIC_KIND = 'subject';

    /** The topic a help page claims the subject with. */
    public function topic(): string
    {
        return self::TOPIC_KIND . ':' . $this->value;
    }

    /** A noun phrase naming what the subject explains, for the names file and the coverage list. */
    public function title(): string
    {
        return match ($this) {
            self::ScanKinds => 'Which scan to run',
            self::Privacy   => 'What Tabularr sends',
            self::PlexAgents => "How Plex's agents work",
            self::PlexProviderNeeds => 'What the Tabularr Metadata Provider needs',
            self::EpisodeOrderWatchHistory => 'Why an episode order change can move watch history',
            self::EpisodeOrderNotOffered => 'Why Plex does not offer an episode order',
            self::EpisodeOrderUnreadAccounts => 'Why the watch history of some accounts cannot be put back',
            self::EpisodeOrderTwoLibraries => 'What an episode order change does to a series in two libraries',
            self::RenameKeepsWatchHistory => 'Why Rename Files to Episode Order keeps watch history',
            self::WritePlexmatchKeepsWatchHistory => 'Why Write .plexmatch Files keeps watch history',
            self::RemovePlexmatchKeepsWatchHistory => 'Why Remove .plexmatch Files keeps watch history',
            self::WatchMarkDatedToday => 'Why a watched mark put back shows as watched today',
            self::ConnectionPermissions => 'What each permission of a media server changes',
            self::NewSubtitleWaitsAgain => 'Why a checked subtitle waits for a check again',
            self::ScriptTasksOff => 'Why script tasks are off, and what turning them on allows',
            self::ScriptTaskStates => 'What each state of a script task means',
            self::WritingAScriptTask => 'How to write a script task',
            self::SignInMethods => 'Which way of signing in to choose',
            self::NetworkAndCertificates => 'Which proxies, networks, and certificates to trust',
            self::ClientPathTranslation => 'How server paths map to client paths',
            self::FileUseChecks => 'How Tabularr tells that a file is in use',
            self::ScanSafety => 'When a scan stops to protect the library',
            self::TriggersFromOtherApps => 'How another app starts a task through a trigger',
            self::DateAndTime => 'Which time display and timezone to choose',
            self::ExtensionGroups => 'What an extension group is',
        };
    }
}
