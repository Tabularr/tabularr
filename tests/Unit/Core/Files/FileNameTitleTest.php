<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileNameTitle;
use App\Core\Files\FileNameTitleKind;
use App\Core\Files\ReleaseNameWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see FileNameTitle} finds the title a cut may shorten, and leaves outside it every part of a
 * name that is not the title: the episode number or air date, the year, the quality and source,
 * the codec, and the release group. The names here are made by the naming formats Sonarr,
 * Radarr, and Lidarr ship and by scene releases joined by dots, with every quality name those
 * three ship, because a quality without brackets, such as "WEBDL-1080p" or "Bluray-1080p", was
 * taken as part of the title or as the whole title.
 */
final class FileNameTitleTest extends TestCase
{
    /** Sonarr's default Standard and Anime Episode Format. */
    private const string SONARR_STANDARD = '{Series Title} - S{season:00}E{episode:00} - {Episode Title} {Quality Full}';

    /** Sonarr's default Daily Episode Format. */
    private const string SONARR_DAILY = '{Series Title} - {Air-Date} - {Episode Title} {Quality Full}';

    /** Radarr's default Standard Movie Format. */
    private const string RADARR_STANDARD = '{Movie Title} ({Release Year}) {Quality Full}';

    /**
     * What `{Quality Full}` adds after a quality name, which Sonarr and Radarr write as the
     * quality, then "Proper", "v2", or nothing, then "REAL" or nothing.
     */
    private const array REVISIONS = ['', ' Proper', ' v2', ' REAL', ' Proper REAL'];

    /** @return iterable<string, array{string, string, string}> */
    public static function sonarrNames(): iterable
    {
        foreach (ReleaseNameWords::SONARR_QUALITIES as $quality) {
            foreach (self::REVISIONS as $revision) {
                $full = $quality . $revision;
                yield "standard, {$full}" => ['The Show - S01E01 - A Long Episode Title ' . $full . '.mkv', 'A Long Episode Title', ' ' . $full . '.mkv'];
            }
            yield "daily, {$quality}" => ['The Show - 2024-03-15 - A Long Episode Title ' . $quality . '.mkv', 'A Long Episode Title', ' ' . $quality . '.mkv'];
            yield "a one-word title, {$quality}" => ['The Show - S01E01 - Pilot ' . $quality . '.mkv', 'Pilot', ' ' . $quality . '.mkv'];
        }
    }

    #[DataProvider('sonarrNames')]
    public function testSonarrsDefaultNamesKeepTheQualityOutsideTheTitle(string $name, string $title, string $after): void
    {
        foreach (['', self::SONARR_STANDARD, self::SONARR_DAILY] as $format) {
            $found = FileNameTitle::fromName($name, $format);

            self::assertSame($title, $found->title, "format '{$format}'");
            self::assertSame($after, $found->after, "format '{$format}'");
            self::assertSame($name, $found->before . $found->title . $found->after);
            self::assertSame(FileNameTitleKind::Episode, $found->kind);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function radarrNames(): iterable
    {
        foreach (ReleaseNameWords::RADARR_QUALITIES as $quality) {
            foreach (self::REVISIONS as $revision) {
                $full = $quality . $revision;
                yield "a short title, {$full}" => ['Up (2009) ' . $full . '.mkv', 'Up'];
                yield "a long title, {$full}" => ['The Very Long Title of a Movie (2009) ' . $full . '.mkv', 'The Very Long Title of a Movie'];
            }
        }
    }

    #[DataProvider('radarrNames')]
    public function testRadarrsDefaultNamesNeverTakeTheQualityAsTheTitle(string $name, string $title): void
    {
        foreach (['', self::RADARR_STANDARD] as $format) {
            $found = FileNameTitle::fromName($name, $format);

            self::assertSame($title, $found->title, "format '{$format}'");
            self::assertSame(FileNameTitleKind::Movie, $found->kind);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lidarrQualities(): iterable
    {
        foreach (ReleaseNameWords::LIDARR_QUALITIES as $quality) {
            yield $quality => [$quality];
        }
    }

    /**
     * Lidarr's default track format has no quality, and a person who adds `{Quality Title}` to it
     * keeps the quality outside the title too.
     */
    #[DataProvider('lidarrQualities')]
    public function testLidarrsTrackNamesKeepTheQualityOutsideTheTitle(string $quality): void
    {
        self::assertSame('A Long Track Title', FileNameTitle::fromName('The Artist - The Album - 01 - A Long Track Title.flac', '')->title);
        self::assertSame('A Long Track Title', FileNameTitle::fromName('The Artist - The Album - 01 - A Long Track Title ' . $quality . '.flac', '')->title);
    }

    /**
     * A scene name keeps its episode number, its air date, its year, its quality and source, its
     * codec, its audio, and its release group after the last hyphen outside the title, so only
     * the title's words, joined by dots, are left to cut.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function sceneNames(): iterable
    {
        yield 'an episode' => ['Show.S01E01.The.Very.Long.Title.1080p.WEB.x264-GRP.mkv', 'The.Very.Long.Title.', '1080p.WEB.x264-GRP.mkv'];
        yield 'an episode with a service and audio' => ['Show.S01E01.The.Very.Long.Title.1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv', 'The.Very.Long.Title.', '1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb.mkv'];
        yield 'an episode marked PROPER' => ['Show.S01E01.The.Long.Title.PROPER.720p.HDTV.x264-GRP.mkv', 'The.Long.Title.', 'PROPER.720p.HDTV.x264-GRP.mkv'];
        yield 'an episode in a language' => ['Show.S01E01.Der.Lange.Titel.GERMAN.DL.1080p.WEB.h264-GRP.mkv', 'Der.Lange.Titel.', 'GERMAN.DL.1080p.WEB.h264-GRP.mkv'];
        yield 'a daily episode' => ['Show.2024.03.15.The.Long.Title.720p.HDTV.x264-GRP.mkv', 'The.Long.Title.', '720p.HDTV.x264-GRP.mkv'];
        yield 'a movie' => ['The.Very.Long.Movie.Title.2019.1080p.BluRay.x264-GRP.mkv', 'The.Very.Long.Movie.Title.', '2019.1080p.BluRay.x264-GRP.mkv'];
        yield 'a movie in 2160p' => ['Movie.Title.Goes.Here.2019.2160p.UHD.BluRay.REMUX.HDR.HEVC.Atmos-GRP.mkv', 'Movie.Title.Goes.Here.', '2019.2160p.UHD.BluRay.REMUX.HDR.HEVC.Atmos-GRP.mkv'];
        yield 'a movie whose title holds a year' => ['Blade.Runner.2049.2017.1080p.BluRay.x264-GRP.mkv', 'Blade.Runner.', '2049.2017.1080p.BluRay.x264-GRP.mkv'];
        yield 'an episode with only a group' => ['Show.S01E01.The.Long.Title-GRP.mkv', 'The.Long.Title', '-GRP.mkv'];
        yield 'a name joined by underscores' => ['Some_Long_Show_Name_S01E01_The_Episode_Title_1080p_WEB_x264-GRP.mkv', 'The_Episode_Title', '_1080p_WEB_x264-GRP.mkv'];
        yield 'a name joined by spaces' => ['Show S01E01 The Long Title 1080p WEB x264-GRP.mkv', 'The Long Title', ' 1080p WEB x264-GRP.mkv'];
    }

    #[DataProvider('sceneNames')]
    public function testASceneNameKeepsEveryPartThatIsNotTheTitle(string $name, string $title, string $after): void
    {
        $found = FileNameTitle::fromName($name, '');

        self::assertSame($title, $found->title);
        self::assertSame($after, $found->after);
        self::assertSame($name, $found->before . $found->title . $found->after);
    }

    /** A scene name's year and the release tail after it make it a movie's name. */
    public function testASceneMovieIsAMovie(): void
    {
        self::assertSame(FileNameTitleKind::Movie, FileNameTitle::fromName('The.Movie.Title.2019.1080p.BluRay.x264-GRP.mkv', '')->kind);
    }

    /** The show's title before a scene episode's number keeps the year that follows it. */
    public function testTheShowTitleOfASceneNameKeepsItsYear(): void
    {
        $name = 'The.Long.Show.Name.2019.S01E01.The.Title.1080p.WEB.x264-GRP.mkv';

        $show = FileNameTitle::beforeIdentity($name, FileNameTitle::fromName($name, ''));

        self::assertNotNull($show);
        self::assertSame('The.Long.Show.Name.', $show->title);
    }

    /**
     * A word a title may hold, such as "Web", "Proper", "Real", or "Unknown" inside a title, is
     * not taken for a release word, because scene names write those in capitals and Sonarr and
     * Radarr write "Unknown" only as the last word.
     */
    public function testEnglishWordsInATitleStayInTheTitle(): void
    {
        self::assertSame('The Web of Proper Real Unknown Lies', FileNameTitle::fromName('Show - S01E01 - The Web of Proper Real Unknown Lies [x264].mkv', '')->title);
        self::assertSame('A Long Title', FileNameTitle::fromName('Show - S01E01 - A Long Title Unknown.mkv', '')->title);
    }
}
