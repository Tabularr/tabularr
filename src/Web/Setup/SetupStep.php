<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;

/**
 * The places of the guided setup in rail order: Welcome, seven numbered steps and Summary.
 *
 * A numbered step carries the name of the settings place it edits, so the setup and the
 * settings pages share one name per thing. Features comes right before First Scan, because the
 * first scan is the first work that its features do, so a feature turned off there never
 * starts.
 */
enum SetupStep: string
{
    case Welcome = 'welcome';
    case Connections = 'connections';
    case Libraries = 'libraries';
    case Security = 'security';
    case Safety = 'safety';
    case Automation = 'automation';
    case Features = 'features';
    case FirstScan = 'first-scan';
    case Summary = 'summary';

    /** The query that marks a first run, which every link inside it carries. */
    public const string FIRST_RUN_QUERY = 'run';

    /** The value of {@see FIRST_RUN_QUERY} on a first run. */
    public const string FIRST_RUN_VALUE = 'first';

    /** The query that names the page Setup was opened from, which {@see SetupReturn} reads. */
    public const string RETURN_QUERY = 'from';

    /** The part of a Setup page that {@see self::liveUrl()} draws again: the step rail. */
    public const string LIVE_RAIL = 'rail';

    /** The part of a Setup page that {@see self::liveUrl()} draws again: the Summary's own content. */
    public const string LIVE_SUMMARY = 'summary';

    /**
     * The `hx-trigger` of each part of a Setup page that shows the first scan: a scan started or
     * ended, which Mercure says with `scan-state-changed`, or the page's live connection opened,
     * which setup.js says with `setup-stream-open`, because a scan that ended before the
     * connection opened sent its last update to nobody.
     */
    public const string SCAN_TRIGGER = 'scan-state-changed from:body, setup-stream-open from:body';

    /** The name the rail and the step's own heading show. */
    public function label(): string
    {
        return match ($this) {
            self::FirstScan => 'First Scan',
            default => ucfirst($this->value),
        };
    }

    /**
     * The step's address: `/setup` for Summary and `/setup/{step}` for every other place, with
     * the first run's query on a first run and the page Setup was opened from when there is one,
     * so every link inside Setup carries both on.
     *
     * @param string $returnTo The page Setup was opened from, as {@see SetupReturn::accepted()} took it, or '' for the media page.
     */
    public function url(bool $firstRun = false, string $returnTo = ''): string
    {
        $base = AppLink::url(AppDestination::Setup);
        $path = $this === self::Summary ? $base : $base . '/' . $this->value;
        $query = array_filter([
            self::FIRST_RUN_QUERY => $firstRun ? self::FIRST_RUN_VALUE : '',
            self::RETURN_QUERY    => $returnTo,
        ], static fn(string $value): bool => $value !== '');

        return $query === [] ? $path : $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The address that draws `$part` of this step's page again, {@see self::LIVE_RAIL} or
     * {@see self::LIVE_SUMMARY}, with the first run and the page that opened Setup carried on, so
     * the links it draws keep them.
     */
    public function liveUrl(string $part, bool $firstRun = false, string $returnTo = ''): string
    {
        $query = array_filter([
            'step'                => $this->value,
            'part'                => $part,
            self::FIRST_RUN_QUERY => $firstRun ? self::FIRST_RUN_VALUE : '',
            self::RETURN_QUERY    => $returnTo,
        ], static fn(string $value): bool => $value !== '');

        return AppLink::url(AppDestination::Setup) . '/live?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** The step's number from 1 to {@see self::numberedCount()}, or null for Welcome and Summary. */
    public function number(): ?int
    {
        return match ($this) {
            self::Welcome, self::Summary => null,
            self::Connections => 1,
            self::Libraries => 2,
            self::Security => 3,
            self::Safety => 4,
            self::Automation => 5,
            self::Features => 6,
            self::FirstScan => 7,
        };
    }

    /** How many numbered steps the setup has, which each step's "Step 3 of 7" line names. */
    public static function numberedCount(): int
    {
        return count(array_filter(self::cases(), static fn(self $step): bool => $step->number() !== null));
    }

    /** The line above a numbered step's heading, such as "Step 3 of 7", or '' for Welcome and Summary. */
    public function countLine(): string
    {
        $number = $this->number();

        return $number === null ? '' : 'Step ' . $number . ' of ' . self::numberedCount();
    }

    /** The icon the rail draws in place of a number, for Welcome and Summary. */
    public function icon(): ?Icon
    {
        return match ($this) {
            self::Welcome => Icon::SetupWelcome,
            self::Summary => Icon::SetupSummary,
            default => null,
        };
    }

    /** The question a numbered step asks, which is its heading. */
    public function question(): string
    {
        return match ($this) {
            self::Welcome => "Let's set up Tabularr",
            self::Connections => 'Connect your apps',
            self::Libraries => 'Choose your libraries',
            self::Security => 'Who can open Tabularr?',
            self::Safety => 'What may Tabularr change?',
            self::Automation => 'How should Tabularr keep up?',
            self::Features => 'Which features do you want?',
            self::FirstScan => 'Run the first scan',
            self::Summary => 'Your Setup',
        };
    }

    /**
     * The one line under a numbered step's heading, with the choice it names marked. With no
     * media manager or media server, `$withApps` is false and the steps that would speak of the
     * person's apps say what they do without one, because only TMDB and TheTVDB may be connected.
     */
    public function stepLeadHtml(bool $withApps = true): string
    {
        return match ($this) {
            self::Connections => $withApps
                ? 'Tabularr reads titles, folders, and artwork from the apps you already run. It looks for them on this computer.'
                : 'Tabularr can read titles, folders, and artwork from apps such as Plex and Sonarr, and it looks for them on this computer.',
            self::Libraries => $withApps
                ? 'A library is a set of folders Tabularr scans, linked to the apps that know them.'
                : 'A library is a set of folders that Tabularr scans.',
            self::Security => 'A username and password keep other people on your network out.',
            self::Safety => 'Tabularr starts read only. Tasks that rename, convert, or clean up files need ' . OptionName::html('Read and Write') . '.',
            self::Automation => $withApps ? 'Scans, folder watching, and messages from your apps keep the library current.' : 'Scans and folder watching keep the library current.',
            self::Features => 'Some people want these and others do not. A feature that is off does no work and shows no page in the top bar, and you can turn it on later.',
            self::FirstScan => 'The first scan reads every file once. Later scans read only what changed.',
            self::Welcome, self::Summary => '',
        };
    }

    /** @return list<SettingsDestination> The settings pages that hold the same values afterward. */
    public function laterPlaces(): array
    {
        return match ($this) {
            self::Connections => [SettingsDestination::Connections, SettingsDestination::Metadata],
            self::Libraries => [SettingsDestination::Libraries],
            self::Security => [SettingsDestination::Security],
            self::Safety => [SettingsDestination::General, SettingsDestination::Tools, SettingsDestination::Trash],
            self::Automation => [SettingsDestination::SystemSchedules, SettingsDestination::Triggers, SettingsDestination::Libraries, SettingsDestination::General],
            self::Features => array_values(array_unique(array_map(static fn(Feature $feature): SettingsDestination => $feature->settingsPage(), Feature::cases()), SORT_REGULAR)),
            default => [],
        };
    }

    /** The place before this one in the rail, or null for Welcome. */
    public function previous(): ?self
    {
        $cases = self::cases();
        $at = array_search($this, $cases, true);

        return $at === false || $at === 0 ? null : $cases[$at - 1];
    }

    /**
     * Where a save of this place moves on to: the first numbered step after it that is not set
     * up, or Summary when every one is, so a step that a settings page set is passed by.
     *
     * @param array<string, array{done: bool, state: string}> $states Each place's state, from {@see SetupChecklist::stepStates()}.
     */
    public function onward(array $states): self
    {
        for ($place = $this->next(); $place !== null && $place !== self::Summary; $place = $place->next()) {
            if (!($states[$place->value]['done'] ?? false)) {
                return $place;
            }
        }

        return self::Summary;
    }

    /** The place after this one in the rail, or null for Summary. */
    public function next(): ?self
    {
        $cases = self::cases();
        $at = array_search($this, $cases, true);

        return $at === false ? null : ($cases[$at + 1] ?? null);
    }
}
