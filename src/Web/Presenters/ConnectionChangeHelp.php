<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionChange;
use App\Core\Utils\SettingsPath;

/**
 * What a connection's permission lets Tabularr do, under its switch in the connection's dialog and
 * in Setup, with the tasks it names marked, because a person finds each task by that name.
 */
final class ConnectionChangeHelp
{
    public static function sentenceHtml(ConnectionChange $change): string
    {
        return match ($change) {
            ConnectionChange::WatchHistory => 'Lets ' . OptionName::html('Restore Watch History') . ', and the .plexmatch tasks that put it back, change what people have watched. '
                . OptionName::html('Save Watch History') . ' only reads, so it needs none.',
            ConnectionChange::EpisodeOrders => 'Lets ' . OptionName::html('Set Episode Order in Media Servers') . ' and ' . OptionName::html('Pin to TVDB')
                . ' change which order a series follows, and ask for its refresh.',
            ConnectionChange::LibraryAgents => 'Lets ' . OptionName::html('Add to Plex') . ', in ' . ViewEscape::escape(SettingsPath::Metadata->value)
                . ', give the libraries you check another agent and refresh them.',
            ConnectionChange::MetadataLocks => 'Lets ' . OptionName::html('Lock Titles and Summaries in Media Servers') . ' and ' . OptionName::html('Unlock Titles and Summaries in Media Servers')
                . ' lock and unlock titles and summaries. Neither writes any text.',
        };
    }
}
