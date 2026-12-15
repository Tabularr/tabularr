<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TagEditorTitlesLine;
use App\Web\Query\TagViewLink;
use PHPUnit\Framework\TestCase;

/**
 * The tag editor's Titles line says for each connection how many titles it holds the tag on and
 * how many changes wait to be sent to it, because a removal that waits is a change, not a title.
 */
final class TagEditorTitlesLineTest extends TestCase
{
    public function testEachConnectionSaysTheTitlesItHoldsTheTagOnAndTheChangesThatWait(): void
    {
        self::assertSame(
            ['Plex holds the tag on 907 titles, and 22 changes wait to be sent', 'Sonarr holds the tag on 1 title, and 1 change waits to be sent', 'Radarr holds the tag on 8 titles'],
            TagEditorTitlesLine::sources([
                new TagViewLink(1, 5, 'Plex', 'plex', 'Overlay', 'Overlay', 'bidirectional', 900, waitingSends: 20),
                new TagViewLink(2, 5, 'Plex', 'plex', 'overlay', 'overlay', 'bidirectional', 7, waitingSends: 2),
                new TagViewLink(3, 2, 'Sonarr', 'sonarr', '1', 'x', 'bidirectional', 1, waitingSends: 1),
                new TagViewLink(4, 1, 'Radarr', 'radarr', '2', 'y', 'bidirectional', 8),
                new TagViewLink(5, 3, 'Lidarr', 'lidarr', '3', 'z', 'inbound', 0),
            ]),
        );
    }
}
