<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\CountFormatter;

/**
 * Main app pages outside Settings and their visible navigation labels.
 *
 * A page of Tabularr's own that a person works through, such as Staged Files, is an alert page,
 * which {@see self::waitingName()} names with its count. The top bar reads every alert page from
 * {@see self::alertPages()}: the bar shows its link only while its count is above zero, and the
 * Pages menu lists it at any count and lists no other page. A new page of its own is therefore
 * added here, with an arm in each match below and one in the private `countOf()` of
 * {@see \App\Web\Services\TopbarCounts}, and nowhere else.
 */
enum AppDestination: string
{
    case Tasks = '/tasks';
    case Staged = '/staged';
    case ReviewMatches = '/metadata-matches';
    case NewSubtitles = '/new-subtitles';
    case Setup = '/setup';
    case Help = '/help';

    /** The page name used in navigation and inline references. */
    public function label(): string
    {
        return match ($this) {
            self::Tasks => 'Task Dashboard',
            self::Staged => 'Staged Files',
            self::ReviewMatches => 'Metadata Matches',
            self::NewSubtitles => 'New Subtitles',
            self::Setup => 'Setup',
            self::Help => 'Help',
        };
    }

    /** The name on the top bar's button, where the desktop app's window buttons need the room. */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Tasks => 'Tasks',
            self::Staged => 'Staged',
            self::ReviewMatches => 'Matches',
            self::NewSubtitles => 'Subtitles',
            self::Setup => 'Setup',
            self::Help => 'Help',
        };
    }

    /** The controller's activeNav value, written as body data-page. */
    public function pageId(): string
    {
        return match ($this) {
            self::Tasks => 'dashboard',
            self::Staged => 'staged',
            self::ReviewMatches => 'review-matches',
            self::NewSubtitles => 'new-subtitles',
            self::Setup => 'setup',
            self::Help => 'help',
        };
    }

    /** The icon the top bar draws on the page's button, which the website's guides draw too. */
    public function icon(): Icon
    {
        return match ($this) {
            self::Tasks => Icon::Tasks,
            self::Staged => Icon::StagedFiles,
            self::ReviewMatches => Icon::ReviewMatches,
            self::NewSubtitles => Icon::NewSubtitles,
            self::Setup => Icon::Setup,
            self::Help => Icon::Help,
        };
    }

    /**
     * The alert pages, in the order the top bar and the Pages menu draw them.
     *
     * @return list<self>
     */
    public static function alertPages(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn(self $page): bool => $page->waitingName(0) !== null,
        ));
    }

    /**
     * The page's name and how much waits in it, such as "New Subtitles, 16 waiting" or
     * "Staged Files, none waiting", which is the accessible name and the tooltip of the page's
     * link in the top bar and of its row in the Pages menu. It names the page once and the count
     * alone, because a sentence such as "16 subtitles are waiting in New Subtitles" after the
     * page's name made a screen reader say the page twice. It is null for a page that is not an
     * alert page.
     */
    public function waitingName(int $count): ?string
    {
        return match ($this) {
            self::Staged, self::ReviewMatches, self::NewSubtitles => $this->label() . ', ' . ($count > 0 ? CountFormatter::format($count) : 'none') . ' waiting',
            self::Tasks, self::Setup, self::Help => null,
        };
    }

    /**
     * The events on the page's body after which this page's count may have changed, written as
     * an `hx-trigger` list. mercure.js raises them when the server says so. It is empty for a
     * page that is not an alert page.
     */
    public function countEvents(): string
    {
        return match ($this) {
            self::Staged => 'staged-outputs-changed from:body delay:150ms',
            self::ReviewMatches => 'provider-matches-changed from:body delay:150ms, scan-state-changed from:body delay:500ms',
            self::NewSubtitles => 'new-subtitles-changed from:body delay:150ms, scan-state-changed from:body delay:500ms',
            self::Tasks, self::Setup, self::Help => '',
        };
    }
}
