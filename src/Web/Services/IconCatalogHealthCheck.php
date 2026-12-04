<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\ImageCache\IconCacheStore;

/**
 * Reports that an icon a style names is not reaching the rows that show it.
 *
 * Every icon the Style Builder offers beyond Font Awesome comes from an online catalog,
 * is fetched once and then served from the data root forever. An install that picks its
 * icons while it has a connection never meets this. An install with no outbound network
 * meets it the moment a new icon is chosen, and so does one whose catalog is briefly
 * unreachable.
 *
 * The row exists because the rendered page cannot tell the user anything. A mask that
 * cannot load paints nothing and raises no event, so {@see \App\Web\Presenters\MediaRowPresenter} falls the
 * row back to its own file-type icon. That is the right thing for the row and it is
 * silent: the user picked an icon, sees a different one, and has nowhere to learn why.
 * The health list is where that is said.
 *
 * It reads one marker file that {@see \App\Web\Controllers\IconProxyController} writes
 * whenever it answers an icon request with no icon. The condition is that a page asked and
 * got nothing, rather than that the network is down, because an install that never picked
 * a catalog icon has nothing to fix and is told nothing. A {@see HealthCheck} runs on the
 * request path behind the topbar badge, and one `stat` is what that budget affords.
 *
 * It is a warning rather than an error, for the reason
 * {@see \App\Tools\Provisioning\ExternalToolHealthCheck} gives: the app browses, scans and runs
 * tasks as before, and one decoration is not what the user chose.
 */
final class IconCatalogHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'icons.undelivered';

    public function __construct(
        private readonly IconCacheStore $store,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if (!$this->store->hadUndeliveredIcon(SettingsRegistry::ICON_UNDELIVERED_TTL_SECONDS)) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'An icon from the online catalog could not be loaded',
                // Names what the user is looking at rather than the catalog's HTTP status.
                // The visible symptom is a row wearing the wrong icon, and someone who has
                // not read this list has no way to connect that to a network problem.
                message: 'A style names an icon this install has never downloaded and cannot '
                . 'reach, so rows matching that style show the file-type icon in the '
                . 'Filename column and no icon at all in other columns. Icons downloaded '
                . 'earlier are unaffected. Give Tabularr access to the internet, or pick a '
                . 'Font Awesome icon in the style, which is built in and needs none.',
                actionUrl: '/media',
                actionLabel: 'Open the Media Table',
            ),
        ];
    }
}
