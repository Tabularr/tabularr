<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Library\Cleanup\TitleNfoFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A deleted title takes every NFO file of a folder in which no video stays, each with a video it
 * moved from that folder or from below it, and from a folder that holds another title's video only
 * the NFO files named for a video it moved.
 */
final class TitleNfoFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('title-nfo-files');
    }

    /** @param list<string> $names */
    private function files(string $folder, array $names): string
    {
        $path = $this->root . '/' . $folder;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }
        foreach ($names as $name) {
            file_put_contents($path . '/' . $name, $name);
        }

        return $path;
    }

    /**
     * @param list<array{string, string}> $taken
     * @return list<array{string, string}>
     */
    private function relative(array $taken): array
    {
        $cut = strlen($this->root) + 1;

        return array_map(static fn(array $pair): array => [substr($pair[0], $cut), substr($pair[1], $cut)], $taken);
    }

    public function testASeriesTakesItsShowSeasonAndEpisodeNfoFiles(): void
    {
        $show = $this->files('Show', ['tvshow.nfo', 'poster.jpg']);
        $one = $this->files('Show/Season 01', ['season.nfo', 'Show - S01E01.nfo', 'Show - S01E02.nfo']);
        $two = $this->files('Show/Season 02', ['season.nfo', 'Show - S02E01.nfo']);
        $videos = [$one . '/Show - S01E01.mkv', $one . '/Show - S01E02.mkv', $two . '/Show - S02E01.mkv'];

        $taken = TitleNfoFiles::leftBy($videos, [$one, $show, $two, $show]);

        self::assertSame([
            ['Show/Season 01/Show - S01E01.nfo', 'Show/Season 01/Show - S01E01.mkv'],
            ['Show/Season 01/Show - S01E02.nfo', 'Show/Season 01/Show - S01E02.mkv'],
            ['Show/Season 01/season.nfo', 'Show/Season 01/Show - S01E01.mkv'],
            ['Show/tvshow.nfo', 'Show/Season 01/Show - S01E01.mkv'],
            ['Show/Season 02/Show - S02E01.nfo', 'Show/Season 02/Show - S02E01.mkv'],
            ['Show/Season 02/season.nfo', 'Show/Season 02/Show - S02E01.mkv'],
        ], $this->relative($taken));
    }

    public function testAFilmTakesItsMovieNfoAndTheNfoNamedForItsVideo(): void
    {
        $film = $this->files('Sintel (2010)', ['movie.nfo', 'Sintel (2010).nfo', 'fanart.jpg']);

        $taken = TitleNfoFiles::leftBy([$film . '/Sintel (2010).mkv'], [$film]);

        self::assertSame([
            ['Sintel (2010)/Sintel (2010).nfo', 'Sintel (2010)/Sintel (2010).mkv'],
            ['Sintel (2010)/movie.nfo', 'Sintel (2010)/Sintel (2010).mkv'],
        ], $this->relative($taken));
    }

    public function testAFolderThatHoldsAnotherTitleKeepsThatTitlesNfoFiles(): void
    {
        $shared = $this->files('Films', ['Film A (2001).nfo', 'Film B (2002).mkv', 'Film B (2002).nfo', 'movie.nfo']);

        $taken = TitleNfoFiles::leftBy([$shared . '/Film A (2001).mkv'], [$shared]);

        self::assertSame([['Films/Film A (2001).nfo', 'Films/Film A (2001).mkv']], $this->relative($taken));
    }

    public function testAVideoBelowAFolderKeepsTheFoldersNfoFiles(): void
    {
        $film = $this->files('Film (2010)', ['movie.nfo', 'Film (2010).nfo']);
        $this->files('Film (2010)/Featurettes', ['Making Of.mkv']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010).mkv'], [$film]);

        self::assertSame([['Film (2010)/Film (2010).nfo', 'Film (2010)/Film (2010).mkv']], $this->relative($taken));
    }

    public function testEachVersionKeepsTheNfoNamedForIt(): void
    {
        $film = $this->files('Film (2010)', ['Film (2010) - 1080p.nfo', 'Film (2010) - 2160p.nfo', 'Film (2010) - 2160p.mkv', 'movie.nfo']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010) - 1080p.mkv'], [$film]);

        self::assertSame([['Film (2010)/Film (2010) - 1080p.nfo', 'Film (2010)/Film (2010) - 1080p.mkv']], $this->relative($taken), 'The version that stays keeps its NFO and movie.nfo.');
    }

    public function testTwoVersionsMovedTogetherEachTakeTheirOwnNfo(): void
    {
        $film = $this->files('Film (2010)', ['Film (2010).nfo', 'Film (2010) - 2160p.nfo']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010).mkv', $film . '/Film (2010) - 2160p.mkv'], [$film]);

        self::assertSame([
            ['Film (2010)/Film (2010) - 2160p.nfo', 'Film (2010)/Film (2010) - 2160p.mkv'],
            ['Film (2010)/Film (2010).nfo', 'Film (2010)/Film (2010).mkv'],
        ], $this->relative($taken));
    }

    public function testTheTrashFolderAndTrashedCopiesAreNoVideoThatStays(): void
    {
        $film = $this->files('Film (2010)', ['movie.nfo']);
        $this->files('Film (2010)/.trash/DeleteTitle', ['Film (2010).mkv.trashed', 'Other.mkv']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010).mkv'], [$film]);

        self::assertSame([['Film (2010)/movie.nfo', 'Film (2010)/Film (2010).mkv']], $this->relative($taken));
    }

    public function testAnAlbumTakesItsAlbumNfoAndLeavesTheArtistNfoToTheAlbumThatStays(): void
    {
        $artist = $this->files('Artist', ['artist.nfo']);
        $album = $this->files('Artist/Album (2001)', ['album.nfo', 'cover.jpg']);
        $this->files('Artist/Other (2003)', ['01 - Other.flac']);

        $taken = TitleNfoFiles::leftBy([$album . '/01 - Track.mp3', $album . '/02 - Track.mp3'], [$album, $artist]);

        self::assertSame([['Artist/Album (2001)/album.nfo', 'Artist/Album (2001)/01 - Track.mp3']], $this->relative($taken));
    }

    public function testASubtitleAloneTakesNoNfoFile(): void
    {
        $film = $this->files('Film (2010)', ['movie.nfo']);

        self::assertSame([], TitleNfoFiles::leftBy([$film . '/Film (2010).en.srt'], [$film]));
    }

    public function testADiscImageThatStaysKeepsTheFoldersNfoFiles(): void
    {
        $film = $this->files('Film (2010)', ['Film (2010) - 1080p.nfo', 'Film (2010) - DVD.iso', 'Film (2010) - DVD.nfo', 'movie.nfo']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010) - 1080p.mkv'], [$film]);

        self::assertSame([['Film (2010)/Film (2010) - 1080p.nfo', 'Film (2010)/Film (2010) - 1080p.mkv']], $this->relative($taken), 'The disc image that stays keeps its NFO file and movie.nfo.');
    }

    public function testADiscImageTakesItsNfoFiles(): void
    {
        $film = $this->files('Film (2010)', ['Film (2010).nfo', 'movie.nfo']);

        $taken = TitleNfoFiles::leftBy([$film . '/Film (2010).img'], [$film]);

        self::assertSame([
            ['Film (2010)/Film (2010).nfo', 'Film (2010)/Film (2010).img'],
            ['Film (2010)/movie.nfo', 'Film (2010)/Film (2010).img'],
        ], $this->relative($taken));
    }

    public function testALinkedFolderBelowKeepsTheFoldersNfoFiles(): void
    {
        $show = $this->files('Show', ['tvshow.nfo']);
        $one = $this->files('Show/Season 01', ['Show - S01E01.nfo']);
        $elsewhere = $this->files('Elsewhere/Season 02', ['Show - S02E01.mkv']);
        if (!@symlink($elsewhere, $show . '/Season 02')) {
            self::markTestSkipped('This system does not let the test make a symbolic link.');
        }

        $taken = TitleNfoFiles::leftBy([$one . '/Show - S01E01.mkv'], [$one, $show]);

        self::assertSame([
            ['Show/Season 01/Show - S01E01.nfo', 'Show/Season 01/Show - S01E01.mkv'],
        ], $this->relative($taken), 'A linked folder is not looked into, so it counts as one in which a video stays.');
    }

    public function testAFileInTheLibrarysOwnFolderTakesOnlyTheNfoNamedForIt(): void
    {
        $library = $this->files('Movies', ['Film (2010).nfo', 'Film (2010) - Part 2.mkv', 'Film (2010) - Part 2.nfo', 'Other (2011).nfo', 'movie.nfo']);

        $taken = TitleNfoFiles::leftBy([$library . '/Film (2010).mkv'], []);

        self::assertSame([['Movies/Film (2010).nfo', 'Movies/Film (2010).mkv']], $this->relative($taken));
    }
}
