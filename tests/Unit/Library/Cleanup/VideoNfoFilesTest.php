<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Library\Cleanup\VideoNfoFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An NFO file named for a video belongs to it, a `movie.nfo` belongs to the last video of its
 * folder, and an NFO file beside a video that stays, or one about a series or a season, never
 * moves with a video.
 */
final class VideoNfoFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function folders(): iterable
    {
        yield 'a film takes its movie.nfo' => ['Sintel (2010).mkv', ['movie.nfo', 'poster.jpg'], ['movie.nfo']];
        yield 'a film takes its movie.nfo in any case' => ['Sintel (2010).mkv', ['Movie.NFO'], ['Movie.NFO']];
        yield 'a film takes the NFO named for it' => ['Big Buck Bunny (2008).mkv', ['Big Buck Bunny (2008).nfo'], ['Big Buck Bunny (2008).nfo']];
        yield 'a part leaves movie.nfo to the part that stays' => ['Film - cd1.mkv', ['Film - cd2.mkv', 'movie.nfo'], []];
        yield 'a version takes its own NFO and leaves movie.nfo' => ['Film [1080p].mkv', ['Film [2160p].mkv', 'Film [1080p].nfo', 'Film [2160p].nfo', 'movie.nfo'], ['Film [1080p].nfo']];
        yield 'an episode takes its own NFO' => ['Show - S01E01.mkv', ['Show - S01E01.nfo', 'Show - S01E02.mkv', 'Show - S01E02.nfo', 'season.nfo'], ['Show - S01E01.nfo']];
        yield 'the last episode leaves the series NFO files' => ['Show - S01E01.mkv', ['tvshow.nfo', 'season.nfo'], []];
        yield 'a subtitle takes no NFO file' => ['Sintel (2010).en.srt', ['movie.nfo'], []];
        yield 'a version leaves movie.nfo to a disc image that stays' => ['Film [1080p].mkv', ['Film [DVD].iso', 'Film [1080p].nfo', 'Film [DVD].nfo', 'movie.nfo'], ['Film [1080p].nfo']];
        yield 'a disc image takes its NFO files' => ['Film (2010).iso', ['Film (2010).nfo', 'movie.nfo'], ['Film (2010).nfo', 'movie.nfo']];
    }

    /**
     * @param list<string> $folder
     * @param list<string> $expected
     */
    #[DataProvider('folders')]
    public function testTheNfoFilesThatBelongToAVideo(string $video, array $folder, array $expected): void
    {
        self::assertSame($expected, VideoNfoFiles::belongingTo($video, $folder));
    }

    /** @return iterable<string, array{string, list<string>, list<string>, ?string}> */
    public static function runs(): iterable
    {
        $film = ['Zodiac (2007).mkv', 'Zodiac (2007).nfo', 'movie.nfo', 'poster.jpg'];
        yield 'a film takes its movie.nfo' => ['movie.nfo', ['Zodiac (2007).mkv'], $film, 'Zodiac (2007).mkv'];
        yield 'a film takes the NFO named for it' => ['Zodiac (2007).nfo', ['Zodiac (2007).mkv'], $film, 'Zodiac (2007).mkv'];
        $parts = ['Film - cd1.mkv', 'Film - cd2.mkv', 'movie.nfo'];
        yield 'the last part of the run takes movie.nfo' => ['movie.nfo', ['Film - cd2.mkv', 'Film - cd1.mkv'], $parts, 'Film - cd1.mkv'];
        yield 'a part that stays keeps movie.nfo' => ['movie.nfo', ['Film - cd1.mkv'], $parts, null];
        yield 'a video the folder no longer holds takes nothing' => ['movie.nfo', ['Other.mkv'], ['movie.nfo', 'Film.mkv'], null];
        $season = ['Show - S01E01.mkv', 'Show - S01E01.nfo', 'Show - S01E02.mkv', 'Show - S01E02.nfo', 'season.nfo'];
        yield 'an episode takes its own NFO' => ['Show - S01E02.nfo', ['Show - S01E01.mkv', 'Show - S01E02.mkv'], $season, 'Show - S01E02.mkv'];
        yield 'no episode takes season.nfo' => ['season.nfo', ['Show - S01E01.mkv', 'Show - S01E02.mkv'], $season, null];
    }

    /**
     * The video of a run that takes an NFO file to the trash with it, as each moves in the run's
     * order and reads its folder once it left.
     *
     * @param list<string> $videos
     * @param list<string> $folder
     */
    #[DataProvider('runs')]
    public function testTheVideoOfARunThatTakesAnNfoFile(string $nfo, array $videos, array $folder, ?string $expected): void
    {
        self::assertSame($expected, VideoNfoFiles::ownerIn($nfo, $videos, $folder));
    }

    public function testTheFolderIsReadAfterTheVideoLeftIt(): void
    {
        $folder = $this->createTemporaryDirectory('video-nfo-files');
        file_put_contents($folder . '/movie.nfo', '<movie/>');
        file_put_contents($folder . '/poster.jpg', 'jpg');
        mkdir($folder . '/extras.nfo');

        $found = VideoNfoFiles::besideMovedVideo($folder . '/Sintel (2010).mkv');

        self::assertTrue($found->isSuccess());
        self::assertSame([$folder . '/movie.nfo'], $found->getValue());
    }
}
