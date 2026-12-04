<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\AppVersion;
use App\Core\Utils\ListWords;

/**
 * The help line on folder naming that the library dialogs show, with links to Plex's own
 * naming guides. It writes only phrasing elements, so a `<p>` or a `.modal-note-text` can
 * hold it, and the Add Library and Add Library Path dialogs share its one wording.
 */
final class FolderNamingHint
{
    /** Plex's naming guide for each kind of library, in the order the line names them. */
    public const array GUIDES = [
        'movies'   => 'https://support.plex.tv/articles/naming-and-organizing-your-movie-media-files/',
        'TV shows' => 'https://support.plex.tv/articles/naming-and-organizing-your-tv-show-files/',
        'music'    => 'https://support.plex.tv/articles/200265296-adding-music-media-from-folders/',
    ];

    public static function html(): string
    {
        $links = [];
        foreach (self::GUIDES as $name => $url) {
            $links[] = '<a class="reference-link" href="' . ViewEscape::escape($url) . '" target="_blank" rel="noopener noreferrer">'
                . ViewEscape::escape($name) . '</a>';
        }

        return ViewEscape::escape(AppVersion::NAME) . ' recognizes titles best when each movie or show has its own folder named with its year, '
            . 'as Plex\'s naming guides recommend for ' . ListWords::joined($links) . '.';
    }
}
