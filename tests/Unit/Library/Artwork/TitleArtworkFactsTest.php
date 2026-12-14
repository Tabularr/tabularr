<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Library\Artwork\ArtworkFrom;
use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use Tests\Support\Artwork\ArtworkTest;

/**
 * What every source of a title holds for its artwork, read for a list of titles at once, and the
 * one rule of which source a page's image comes from. The artwork route's walk reads the same rows,
 * so the facts name the same origin the cache does.
 */
final class TitleArtworkFactsTest extends ArtworkTest
{
    /**
     * A media manager's flags and a media server's presence and flags are read for the title they
     * belong to, and a connection that is off gives the title nothing.
     */
    public function testEachSourcesRowIsReadForItsTitleWhileItsConnectionIsOn(): void
    {
        $this->seedTitle();
        $this->link('sonarr', 1, 3, '55');
        $this->link('plex', 2, 6, '4242');

        $facts = $this->facts->forTitles([1, 2])[1];

        self::assertSame(3, $facts->mediaManager['artwork_flags'] ?? null);
        self::assertSame(['4242', 6], [$facts->mediaServers['plex']['remote_id'] ?? null, $facts->mediaServers['plex']['artwork_flags'] ?? null]);

        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0'));
        $off = $this->facts->forTitle(1);

        self::assertNull($off->mediaManager);
        self::assertSame([], $off->mediaServers);
    }

    /** Jellyfin and Emby name an item by text, so a GUID counts as present and the `0` placeholder does not. */
    public function testJellyfinAndEmbyItemsAreReadByTheirTextId(): void
    {
        $this->seedTitle();
        $this->link('jellyfin', 3, ArtworkFlags::POSTER, '0769d0280f1284aa2b709a34b4ab861f');
        $this->link('emby', 4, ArtworkFlags::FANART, '0');

        $facts = $this->facts->forTitle(1);

        self::assertSame(['jellyfin'], array_keys($facts->mediaServers));
        self::assertSame(ArtworkFrom::Sources, $facts->from(ArtworkKind::Poster));
        self::assertSame(ArtworkFrom::Nothing, $facts->from(ArtworkKind::Fanart));
    }

    /** A title no source holds has no facts, and nothing gives its images. */
    public function testATitleNoSourceHoldsGivesNothing(): void
    {
        $this->seedTitle();

        $facts = $this->facts->forTitle(1);

        self::assertNull($facts->mediaManager);
        self::assertSame([[], []], [$facts->mediaServers, $facts->providers]);
        foreach ([ArtworkKind::Poster, ArtworkKind::Banner, ArtworkKind::Fanart] as $kind) {
            self::assertSame(ArtworkFrom::Nothing, $facts->from($kind));
        }
    }

    /**
     * A media manager never proves a poster absent, because it keeps one on disk for its own UI,
     * and a media server does, so a Plex title with no thumb has no poster while a Sonarr title
     * with an empty mask still may.
     */
    public function testAMediaManagerNeverProvesAPosterAbsentWhileAMediaServerDoes(): void
    {
        $this->seedTitle();
        $this->link('plex', 1, 0);
        self::assertSame(ArtworkFrom::Nothing, $this->facts->forTitle(1)->from(ArtworkKind::Poster));
        self::assertSame(ArtworkFrom::Nothing, $this->facts->forTitle(1)->from(ArtworkKind::Fanart));

        $this->link('sonarr', 2, 0);
        self::assertSame(ArtworkFrom::Sources, $this->facts->forTitle(1)->from(ArtworkKind::Poster));
        self::assertSame(ArtworkFrom::Nothing, $this->facts->forTitle(1)->from(ArtworkKind::Fanart));
    }

    /** A Jellyfin banner keeps the banner where Plex says it has none, and its absent fanart stays absent. */
    public function testAJellyfinBannerOutvotesAPlexAbsence(): void
    {
        $this->seedTitle();
        $this->link('plex', 1, ArtworkFlags::POSTER);
        $this->link('jellyfin', 2, ArtworkFlags::POSTER | ArtworkFlags::BANNER, 'd4e5f6');

        $facts = $this->facts->forTitle(1);

        self::assertSame(ArtworkFrom::Sources, $facts->from(ArtworkKind::Banner));
        self::assertSame(ArtworkFrom::Nothing, $facts->from(ArtworkKind::Fanart));
    }

    /** A media manager the source order leaves out is never asked, so its title has no image from it. */
    public function testAMediaManagerTheOrderLeavesOutGivesNothing(): void
    {
        $this->seedTitle();
        $this->link('sonarr', 1);
        $this->precedence = ['plex', 'jellyfin', 'emby'];

        self::assertSame(ArtworkFrom::Nothing, $this->facts->forTitle(1)->from(ArtworkKind::Poster));
    }

    /** The facts name the origin the artwork route's cache names, so a page's version is the picture's. */
    public function testTheFactsNameTheOriginTheRouteCachesUnder(): void
    {
        $this->seedTitle();
        $this->link('plex', 1);
        $this->link('radarr', 2, remoteId: '77');

        self::assertSame($this->resolver->origin(1), $this->facts->forTitle(1)->origin());
        self::assertNotSame('', $this->facts->forTitle(1)->origin());
        self::assertSame('', $this->facts->forTitle(2)->origin(), 'A title no source holds has no origin.');
    }
}
