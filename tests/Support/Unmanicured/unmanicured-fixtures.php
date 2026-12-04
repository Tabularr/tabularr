<?php

declare(strict_types=1);

/**
 * The fixture catalog of the unmanicured library tree, libraries no media manager named.
 *
 * It is one list of names, and it has two readers. The maintainer's lab generator, which is not
 * part of this repository, creates the tree from it and writes `MANIFEST.json` from the counts
 * derived here, and
 * `Tests\Unit\Library\Unmanicured\*` asserts the app's parsers against the per-file
 * verdicts recorded here. The file-count gate is that those two agree, and they agree because
 * neither holds a second copy of the list.
 *
 * Every verdict below is what the code does at 2026-09-16, not what it ought to do. A name
 * whose season is null because `1x01` is not a notation the app reads records null, and the
 * lost second episode of `S01E16E17` records one episode. A parser fix that ships flips the
 * verdict here in the same commit that changes the parser, so the drift this
 * file exists to catch is drift nobody intended.
 *
 * The file is listed under `scanFiles` in phpstan.neon rather than `paths`, the arrangement
 * `tools/mutate-resolve.php` and `tools/comment-diff.php` already use: the test require_once's it,
 * so the symbols have to be known, and the architecture rules written for application code do
 * not apply to a test fixture.
 *
 * Roles name what bytes a fixture needs, never a source filename, because the source files are
 * a curated subset of a real library, and their episode names are that library's.
 * The generator resolves a role to a real file by extension and records any substitution.
 */

/** One fixture file: where it goes, what bytes it needs, and what today's parsers say about it. */
final class UnmanicuredFile
{
    /**
     * @param string $path Relative to the family root, forward slashes.
     * @param string $role One of the ROLE_* constants, naming the bytes the fixture needs.
     * @param bool $distinctBytes True when the fixture must not share an inode with any other,
     *        because the row that uses it measures rename detection, which reads size and edge
     *        hash. Everything else hardlinks, which is what keeps the clone cheap.
     * @param int|null $season `EpisodeParser`'s season for this basename, null when it parsed none.
     * @param list<int> $episodes `EpisodeParser`'s episodes for this basename.
     * @param int $partNumber `MediaPartParser`'s verdict under the family's media type, which for
     *        a movie is the file's stack among the videos of its folder.
     * @param list<string>|null $splitSegments The names the split task's output segments get,
     *        from `SplitSegmentNamer` over the strict episodes above, and null when the file
     *        holds fewer than two episodes and is therefore never split.
     * @param string|null $seasonFolder `TitlePathResolver::extractSeasonFolder()` over the path.
     * @param int|null $extendedSeason `EpisodeParser`'s season under the extended notations,
     *        given the season folder above. Null where extended reads the same as strict, which
     *        is every name outside F6.
     * @param list<int>|null $extendedEpisodes The same for the episodes. Null means unchanged,
     *        and an empty list means extended read the name and still found nothing, which is
     *        the answer for a date, an absolute number and a bare `101`.
     * @param string $filmRole `FilmFileRoleParser`'s verdict over the path below the title path,
     *        as the role's value. It is read for every family, because a series folder named
     *        `Extras` is worth knowing about too.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $role,
        public readonly bool $distinctBytes,
        public readonly ?int $season,
        public readonly array $episodes,
        public readonly int $partNumber,
        public readonly ?array $splitSegments,
        public readonly ?string $seasonFolder,
        public readonly ?int $extendedSeason = null,
        public readonly ?array $extendedEpisodes = null,
        public readonly string $filmRole = 'feature',
    ) {}

    /** The season the extended notations give this file, which is the strict one unless it moved. */
    public function extendedSeason(): ?int
    {
        return $this->extendedEpisodes === null ? $this->season : $this->extendedSeason;
    }

    /**
     * The episodes the extended notations give this file.
     *
     * @return list<int>
     */
    public function extendedEpisodes(): array
    {
        return $this->extendedEpisodes ?? $this->episodes;
    }
}

/** One title the family is expected to produce, and what `TitleMetadataParser` makes of it. */
final class UnmanicuredTitle
{
    /**
     * @param string $path Relative to the family root. For a loose file at title depth it is
     *        the file's own path, which is what makes the title a file rather than a folder.
     * @param bool $looseFile True when $path names a file, so the parser runs its loose-file
     *        cleaner over the basename before the year and id extraction.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $title,
        public readonly ?int $releaseYear,
        public readonly ?int $tvdbId,
        public readonly ?int $tmdbId,
        public readonly ?string $artist,
        public readonly bool $looseFile,
    ) {}
}

/** One family, which is one library root with its own media type and title depth. */
final class UnmanicuredFamily
{
    /**
     * @param string $key The family key, `F1` through `F15`.
     * @param string $root The directory under the generated tree that is added as a library.
     * @param string $mediaType movie, series, music or unknown, as configured for the library.
     * @param list<UnmanicuredFile> $files
     * @param list<UnmanicuredTitle> $titles
     * @param array{titles: int, unreachable_files: list<string>, reason: string}|null $onFoldingFilesystem
     *        What this family yields where the filesystem shows one directory under two
     *        spellings, which is Windows and macOS for every family but is only a different
     *        answer for one. Null means the family reads the same on every filesystem.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $root,
        public readonly string $mediaType,
        public readonly int $titleDepth,
        public readonly string $purpose,
        public readonly array $files,
        public readonly array $titles,
        public readonly ?array $onFoldingFilesystem = null,
    ) {}
}

final class UnmanicuredFixtures
{
    /** An episode-length video from the series half of the subset. */
    public const string ROLE_EPISODE = 'episode.mkv';
    /** A feature-length video from the film half of the subset. */
    public const string ROLE_FILM_MKV = 'film.mkv';
    /** The same, in an mp4 container, because one family names an mp4. */
    public const string ROLE_FILM_MP4 = 'film.mp4';
    public const string ROLE_FLAC = 'track.flac';
    public const string ROLE_MP3 = 'track.mp3';
    public const string ROLE_SUBTITLE = 'text.srt';
    public const string ROLE_SUBTITLE_IDX = 'text.idx';
    public const string ROLE_SUBTITLE_SUB = 'text.sub';
    public const string ROLE_TEXT = 'text.txt';
    public const string ROLE_NFO = 'text.nfo';
    public const string ROLE_INI = 'text.ini';
    public const string ROLE_IMAGE = 'image.jpg';
    /** Bytes that are neither media nor text: a Windows thumbnail cache, a mac resource, an exe. */
    public const string ROLE_BLOB = 'blob.bin';
    /** A Blu-ray clip, which is an MPEG transport stream holding real video and audio. */
    public const string ROLE_M2TS = 'stream.m2ts';
    /** A Blu-ray navigation file: `index.bdmv`, `MovieObject.bdmv`, a playlist or clip info. */
    public const string ROLE_DISC_NAVIGATION = 'navigation.bin';
    /** A DVD video object, which is an MPEG program stream holding real video and audio. */
    public const string ROLE_VOB = 'stream.vob';
    /**
     * A whole disc in one image. Its bytes are random, because the app reads an `.iso` by its
     * extension alone and the lab media holds no image to link.
     */
    public const string ROLE_ISO = 'image.iso';

    /**
     * The extensions the app counts as primary media, which is the split that decides whether a
     * file without an entry gets an item of its own or joins the title's.
     *
     * It mirrors {@see \App\Library\Extensions\FileTypeService::isPrimaryMediaExtension()} for the
     * extensions this catalog uses, and `UnmanicuredManifestTest` asserts the two agree, so a
     * category moving in the app fails here rather than silently changing a manifest count.
     */
    private const array PRIMARY_MEDIA_EXTENSIONS = ['mkv', 'mp4', 'flac', 'mp3', 'm2ts', 'vob'];

    /** @return list<UnmanicuredFamily> */
    public static function families(): array
    {
        return [
            self::f1Control(),
            self::f2TagLess(),
            self::f3TorrentFolder(),
            self::f4LooseEpisodes(),
            self::f5Movies(),
            self::f6Notations(),
            self::f7SeasonFolders(),
            self::f8aMusicDepthTwo(),
            self::f8bMusicDepthOne(),
            self::f9Junk(),
            self::f10Characters(),
            self::f11Preparer(),
            self::f12MixedRoot(),
            self::f13LooseFilms(),
            self::f14TagLessFilms(),
            self::f15FilmShapes(),
        ];
    }

    /**
     * F1, the control. Everything parses, so every other family's numbers are read as a difference
     * from this one. Exercises the parser rules "Title name from a folder" and "A file that
     * parsed".
     *
     * The multi-episode file carries its tag block before the titles, which is the shape
     * `SplitSegmentNamer` keeps in the middle rather than reading as the first episode's title.
     * Sonarr's own multi-episode name puts the titles first, and the lab's multi-episode row
     * measures that difference.
     */
    private static function f1Control(): UnmanicuredFamily
    {
        $title = '56 Days (2026) {tvdb-443312}';
        $files = [];
        foreach (self::EPISODE_WORDS as $number => $word) {
            if ($number > 8) {
                continue;
            }
            $files[] = self::file(
                sprintf('%s/Season 01/56 Days (2026) - S01E%02d - Episode %s [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv', $title, $number, $word),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'seasonFolder' => 'Season 01'],
            );
        }
        $files[] = self::file(
            $title . '/Season 01/56 Days (2026) - S01E09-E10 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Nine and Episode Ten -GROUP.mkv',
            self::ROLE_EPISODE,
            ['season' => 1, 'episodes' => [9, 10], 'seasonFolder' => 'Season 01', 'splitSegments' => [
                '56 Days (2026) - S01E09 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Nine -GROUP',
                '56 Days (2026) - S01E10 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Ten -GROUP',
            ]],
        );
        $files[] = self::file(
            $title . '/Season 01/56 Days (2026) - S01E01 - Episode One [WEBDL-1080p][EAC3 5.1][h264]-GROUP.en.srt',
            self::ROLE_SUBTITLE,
            ['season' => 1, 'episodes' => [1], 'seasonFolder' => 'Season 01'],
        );

        return new UnmanicuredFamily(
            'F1',
            'F1-control',
            'series',
            1,
            'The Servarr-named control every other family is compared against.',
            $files,
            [new UnmanicuredTitle($title, '56 Days', 2026, 443312, null, null, false)],
        );
    }

    /**
     * F2, the same shows without ids. Exercises the id extraction by its absence, and is what the
     * lab's Sonarr rows point Sonarr at.
     */
    private static function f2TagLess(): UnmanicuredFamily
    {
        $files = [];
        foreach ([1, 2, 3, 4, 5] as $number) {
            $files[] = self::file(
                sprintf('56 Days (2026)/Season 1/56 Days - S01E%02d - Episode %s.mkv', $number, self::EPISODE_WORDS[$number]),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'seasonFolder' => 'Season 1'],
            );
        }
        foreach ([1, 2, 3] as $number) {
            $files[] = self::file(
                sprintf('28 Days Haunted/Season 1/28 Days Haunted - S01E%02d.mkv', $number),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'seasonFolder' => 'Season 1'],
            );
        }

        return new UnmanicuredFamily(
            'F2',
            'F2-tagless',
            'series',
            1,
            'Title and year without ids, and one title with neither.',
            $files,
            [
                new UnmanicuredTitle('56 Days (2026)', '56 Days', 2026, null, null, null, false),
                new UnmanicuredTitle('28 Days Haunted', '28 Days Haunted', null, null, null, null, false),
            ],
        );
    }

    /**
     * F3, a torrent folder dropped in unchanged. The title is the whole scene string, the sample
     * and the sidecar carry the episode's own `SxxExx` and land on its item, and the `.txt` and
     * `.nfo` join the title. Exercises the parser rules "Title name from a folder", "A file that
     * parsed" and "Junk beside media".
     *
     * Its videos are byte-distinct because a rename row renames them and asserts the rename was
     * read as a rename, which is a size and edge-hash comparison.
     */
    private static function f3TorrentFolder(): UnmanicuredFamily
    {
        $title = '56.Days.S01.1080p.WEB-DL.DDP5.1.H.264-GROUP';
        $files = [];
        foreach ([1, 2, 3, 4, 5] as $number) {
            $files[] = self::file(
                sprintf('%s/56.Days.S01E%02d.1080p.WEB-DL.DDP5.1.H.264-GROUP.mkv', $title, $number),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'distinct' => true],
            );
        }
        $files[] = self::file($title . '/RARBG.txt', self::ROLE_TEXT);
        $files[] = self::file($title . '/56.Days.S01.nfo', self::ROLE_NFO);
        $files[] = self::file($title . '/www.Site.org.txt', self::ROLE_TEXT);
        $files[] = self::file(
            $title . '/Sample/56.Days.S01E01.sample.mkv',
            self::ROLE_EPISODE,
            ['season' => 1, 'episodes' => [1], 'distinct' => true],
        );
        $files[] = self::file(
            $title . '/Subs/56.Days.S01E01.English.srt',
            self::ROLE_SUBTITLE,
            ['season' => 1, 'episodes' => [1]],
        );

        return new UnmanicuredFamily(
            'F3',
            'F3-torrent-folder',
            'series',
            1,
            'A scene string as the title, with the sample and the sidecar on the episode.',
            $files,
            [new UnmanicuredTitle($title, '56 Days S01', null, null, null, null, false)],
        );
    }

    /**
     * F4, a show delivered as loose files at title depth. Each file is its own title, each title
     * cleans to the same name, and the library page shows ten of them. Exercises the parser rules
     * "Title name from a loose file".
     */
    private static function f4LooseEpisodes(): UnmanicuredFamily
    {
        $files = [];
        $titles = [];
        foreach (self::EPISODE_WORDS as $number => $_word) {
            $path = sprintf('56.Days.S01E%02d.1080p.WEB-DL-GROUP.mkv', $number);
            $files[] = self::file($path, self::ROLE_EPISODE, ['season' => 1, 'episodes' => [$number]]);
            $titles[] = new UnmanicuredTitle($path, '56 Days', null, null, null, null, true);
        }

        return new UnmanicuredFamily(
            'F4',
            'F4-loose-episodes',
            'series',
            1,
            'Ten loose episodes at title depth, which is ten titles all named the same.',
            $files,
            $titles,
        );
    }

    /**
     * F5, films by four naming habits. A scene folder keeps its whole name, a loose scene file
     * cleans to a readable one, `[1985]` is a year as `(1985)` is, and a Radarr-named folder is
     * the control. The `CD1` and `CD2` pair is the only place `MediaPartParser`'s movie branch is
     * exercised, and the two files take separate title items because the part number is part of
     * the item key.
     */
    private static function f5Movies(): UnmanicuredFamily
    {
        $scene = '5.Centimeters.Per.Second.2007.1080p.BluRay.x264-GROUP';
        $momoLoose = 'A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT.mp4';
        $momoCd = 'A.Letter.to.Momo.2012.1080p.BluRay.x264-GROUP';
        $momoRadarr = 'A Letter to Momo (2012) {tmdb-100271}';
        $yts = '[YTS.MX] Angels Egg (1985) [1080p]';
        $brackets = "Angel's Egg [1985] 1080p";

        $files = [
            self::file($scene . '/' . $scene . '.mkv', self::ROLE_FILM_MKV),
            self::file($momoLoose, self::ROLE_FILM_MP4),
            self::file($momoCd . '/' . $momoCd . '.CD1.mkv', self::ROLE_FILM_MKV, ['part' => 1]),
            self::file($momoCd . '/' . $momoCd . '.CD2.mkv', self::ROLE_FILM_MKV, ['part' => 2]),
            self::file($momoRadarr . '/A Letter to Momo (2012) - [Bluray-1080p][x264].mkv', self::ROLE_FILM_MKV),
            self::file($yts . '/Angels.Egg.1985.1080p.mkv', self::ROLE_FILM_MKV),
            self::file($brackets . '/' . $brackets . '.mkv', self::ROLE_FILM_MKV),
        ];

        return new UnmanicuredFamily(
            'F5',
            'F5-movies',
            'movie',
            1,
            'Scene folders, a loose scene file, a bracketed year and a Radarr-named control.',
            $files,
            [
                new UnmanicuredTitle($scene, '5 Centimeters Per Second', 2007, null, null, null, false),
                new UnmanicuredTitle($momoLoose, 'A Letter to Momo', 2012, null, null, null, true),
                new UnmanicuredTitle($momoCd, 'A Letter to Momo', 2012, null, null, null, false),
                new UnmanicuredTitle($momoRadarr, 'A Letter to Momo', 2012, null, 100271, null, false),
                new UnmanicuredTitle($yts, '[YTS MX] Angels Egg', 1985, null, null, null, false),
                new UnmanicuredTitle($brackets, "Angel's Egg", 1985, null, null, null, false),
            ],
        );
    }

    /**
     * F6, one file per episode notation. The verdicts here are the lab's notation row in unit form:
     * the app reads `SxxExx` and a `SxxExx-Eyy` range and nothing else, so `1x01`, `Ep06`, an
     * absolute number and a date all record a null season, and `S01E16E17` and `S01E18-19` record
     * the one episode the fallback pattern found with the second lost.
     *
     * A space, a dot or an underscore between the season and the episode defeats the pattern,
     * which is why `S1 E12`, `s01.e13` and `S01_E14` sit beside `S1E15`.
     *
     * Its videos are byte-distinct because a rename row renames one and asserts the row survived.
     */
    private static function f6Notations(): UnmanicuredFamily
    {
        $dir = '56 Days/Season 1/';
        // Each name with the episode the extended notations read from it, or an empty list
        // where extended reads it and still finds nothing. Strict finds nothing in any of
        // them, which is what makes this family the measurement for the extended notations.
        //
        // The empty ones are the design rather than a gap. `- 104` and `- 010` are three
        // digits, which the ` - 01 ` notation refuses because a three-digit form there reads
        // an absolute number as an episode. A date, a bare `11` and `Episode 5` name no
        // notation the app reads. `S01_E14` separates with an underscore, which is a word
        // character, so `E14` is not at a word boundary and the `E01` notation declines it.
        $unparsed = [
            ['56 Days 1x01.mkv', [1]],
            ['56 Days 1x02-1x03.mkv', [2]],
            ['56 Days - 104.mkv', []],
            ['Episode 5.mkv', []],
            ['56 Days Ep06.mkv', [6]],
            ['56 Days E07.mkv', [7]],
            ['56 Days - 08 - Name.mkv', [8]],
            ['[Group] 56 Days - 09 [1080p][ABCD1234].mkv', [9]],
            ['56 Days - 010.mkv', []],
            ['56 Days 2026-01-15.mkv', []],
            ['11.mkv', []],
            ['56 Days S1 E12.mkv', [12]],
            ['56 Days s01.e13.mkv', [13]],
            ['56 Days S01_E14.mkv', []],
        ];

        $files = [];
        foreach ($unparsed as [$name, $extendedEpisodes]) {
            $files[] = self::file($dir . $name, self::ROLE_EPISODE, [
                'distinct' => true,
                'seasonFolder' => 'Season 1',
                'extendedSeason' => $extendedEpisodes === [] ? null : 1,
                'extendedEpisodes' => $extendedEpisodes,
            ]);
        }
        $files[] = self::file($dir . '56 Days S1E15.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [15], 'distinct' => true, 'seasonFolder' => 'Season 1']);
        $files[] = self::file($dir . '56 Days S01E16E17.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [16], 'distinct' => true, 'seasonFolder' => 'Season 1']);
        $files[] = self::file($dir . '56 Days S01E18-19.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [18], 'distinct' => true, 'seasonFolder' => 'Season 1']);
        $files[] = self::file($dir . '56 Days S01E20-E21.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [20, 21], 'distinct' => true, 'seasonFolder' => 'Season 1', 'splitSegments' => ['56 Days S01E20', '56 Days S01E21']]);

        return new UnmanicuredFamily(
            'F6',
            'F6-notations',
            'series',
            1,
            'One file per episode notation, and the verdict today\'s parser gives each.',
            $files,
            [new UnmanicuredTitle('56 Days', '56 Days', null, null, null, null, false)],
        );
    }

    /**
     * F7, one title whose episodes are spread over every season-folder spelling people use.
     * Identity comes from the filenames, which all parse, so the family isolates what the
     * season folder does and does not decide: it groups a batch and nothing else. `Season1`
     * without a space matches, because the pattern's `\s*` allows none.
     *
     * The `pt1` and `pt2` pair is `MediaPartParser`'s series branch, which reads a part only
     * after the last `SxxExx`.
     */
    private static function f7SeasonFolders(): UnmanicuredFamily
    {
        $title = '28 Days Haunted';
        $files = [
            self::file($title . '/Season 01/28 Days Haunted S01E01.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [1], 'seasonFolder' => 'Season 01']),
            self::file($title . '/Season1/28 Days Haunted S01E02.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [2], 'seasonFolder' => 'Season1']),
            self::file($title . '/S01/28 Days Haunted S01E03.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [3], 'seasonFolder' => 'S01']),
            self::file($title . '/S01/28 Days Haunted S01E04 pt1.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [4], 'part' => 1, 'seasonFolder' => 'S01']),
            self::file($title . '/S01/28 Days Haunted S01E04 pt2.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [4], 'part' => 2, 'seasonFolder' => 'S01']),
            self::file($title . '/Series 1/28 Days Haunted S01E05.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [5], 'seasonFolder' => 'Series 1']),
            self::file($title . '/Staffel 1/28 Days Haunted S01E06.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [6], 'seasonFolder' => 'Staffel 1']),
            self::file($title . '/Specials/28 Days Haunted S00E01.mkv', self::ROLE_EPISODE, ['season' => 0, 'episodes' => [1], 'seasonFolder' => 'Specials']),
            self::file($title . '/Season 0/28 Days Haunted S00E02.mkv', self::ROLE_EPISODE, ['season' => 0, 'episodes' => [2], 'seasonFolder' => 'Season 0']),
            self::file($title . '/Extras/28 Days Haunted Behind the Scenes.mkv', self::ROLE_EPISODE, ['filmRole' => 'other']),
            self::file($title . '/Featurettes/28 Days Haunted Making Of.mkv', self::ROLE_EPISODE, ['filmRole' => 'featurette']),
            self::file($title . '/28 Days Haunted S01E07.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [7]]),
        ];

        return new UnmanicuredFamily(
            'F7',
            'F7-season-folders',
            'series',
            1,
            'One title across nine season-folder spellings, plus two files with no episode.',
            $files,
            [new UnmanicuredTitle($title, $title, null, null, null, null, false)],
        );
    }

    /**
     * F8a, music at title depth 2, where the album folder's parent names the artist. No track is
     * read from a music name, so every file sits on a dedicated item until the mediainfo tags
     * link it, whatever the spelling. The family's point is that the tags decide.
     */
    private static function f8aMusicDepthTwo(): UnmanicuredFamily
    {
        $artist = 'Artist Name';
        $files = [
            self::file($artist . '/Album One/01 - Track One.flac', self::ROLE_FLAC),
            self::file($artist . '/Album One/02 - Track Two.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Two/01. Track One.mp3', self::ROLE_MP3),
            self::file($artist . '/Album Two/02_Track Two.mp3', self::ROLE_MP3),
            self::file($artist . '/Album Two/Track 3.mp3', self::ROLE_MP3),
            self::file($artist . '/Album Two/A4 Track Four.mp3', self::ROLE_MP3),
            self::file($artist . '/Album Two/Track Five.mp3', self::ROLE_MP3),
            self::file($artist . '/Album Three/1-01 Track One.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Three/1-02 Track Two.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Three/201 Track One.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Four/CD1/01 - Track One.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Four/Disc 2/01 - Track One.flac', self::ROLE_FLAC),
            self::file($artist . '/Album Four/cover.jpg', self::ROLE_IMAGE),
        ];

        return new UnmanicuredFamily(
            'F8a',
            'F8a-music-depth2',
            'music',
            2,
            'Nine track spellings under an artist folder, which is where the artist fallback lives.',
            $files,
            [
                new UnmanicuredTitle($artist . '/Album One', 'Album One', null, null, null, $artist, false),
                new UnmanicuredTitle($artist . '/Album Two', 'Album Two', null, null, null, $artist, false),
                new UnmanicuredTitle($artist . '/Album Three', 'Album Three', null, null, null, $artist, false),
                new UnmanicuredTitle($artist . '/Album Four', 'Album Four', null, null, null, $artist, false),
            ],
        );
    }

    /**
     * F8b, the same spellings at title depth 1, where no parent names an artist. The
     * discography folder is the point: at depth 1 it is one album, and its two real albums'
     * track 1 files stay on two items because no track is read from a name.
     */
    private static function f8bMusicDepthOne(): UnmanicuredFamily
    {
        $album = 'Artist Name - Album One (2020) [FLAC]';
        $various = 'VA - Compilation';
        $discography = 'Artist.Discography.320kbps-GROUP';
        $files = [
            self::file($album . '/01 - Track One.flac', self::ROLE_FLAC),
            self::file($album . '/02 - Track Two.flac', self::ROLE_FLAC),
            self::file($various . '/01 - Track One.mp3', self::ROLE_MP3),
            self::file($various . '/02 - Track Two.mp3', self::ROLE_MP3),
            self::file($discography . '/Album (2001)/01 - Track One.mp3', self::ROLE_MP3),
            self::file($discography . '/Album (2001)/02 - Track Two.mp3', self::ROLE_MP3),
            self::file($discography . '/Album (2005)/01 - Track One.mp3', self::ROLE_MP3),
            self::file($discography . '/Album (2005)/02 - Track Two.mp3', self::ROLE_MP3),
        ];

        return new UnmanicuredFamily(
            'F8b',
            'F8b-music-depth1',
            'music',
            1,
            'The same albums with no artist folder, and a discography folder that is one album.',
            $files,
            [
                new UnmanicuredTitle($album, 'Artist Name - Album One', 2020, null, null, null, false),
                new UnmanicuredTitle($various, $various, null, null, null, null, false),
                new UnmanicuredTitle($discography, 'Artist Discography 320kbps-GROUP', null, null, null, null, false),
            ],
        );
    }

    /**
     * F9, the control tree with everything a download leaves beside it. Every default exclusion
     * is empty, so all of it indexes, and the family's question is which of it lands on an
     * episode's identity rather than the title's.
     *
     * The three partial downloads are the sharp edge. Their basenames carry `SxxExx`, and the
     * series branch of the identity resolver parses a basename before it looks at the
     * extension, so a `.part` file mints episodes 11, 12 and 13 for a show that has ten.
     *
     * `episode.mkv.part` and `episode.mkv.!qB` would carry no episode number and find nothing. A
     * downloader names its incomplete file after the finished one and appends its own suffix, so
     * `56 Days (2026) - S01E11 - Episode Eleven.mkv.part` is what qBittorrent, aria2 and Chrome
     * actually leave in a library folder, and it is the realistic name rather than the generic one
     * that carries the fault.
     */
    private static function f9Junk(): UnmanicuredFamily
    {
        $title = '56 Days (2026) {tvdb-443312}';
        $files = [];
        foreach (self::EPISODE_WORDS as $number => $word) {
            if ($number > 8) {
                continue;
            }
            $files[] = self::file(
                sprintf('%s/Season 01/56 Days (2026) - S01E%02d - Episode %s [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv', $title, $number, $word),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'seasonFolder' => 'Season 01'],
            );
        }
        $files[] = self::file(
            $title . '/Season 01/56 Days (2026) - S01E09-E10 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Nine and Episode Ten -GROUP.mkv',
            self::ROLE_EPISODE,
            ['season' => 1, 'episodes' => [9, 10], 'seasonFolder' => 'Season 01', 'splitSegments' => [
                '56 Days (2026) - S01E09 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Nine -GROUP',
                '56 Days (2026) - S01E10 - [WEBDL-1080p][EAC3 5.1][h264] - Episode Ten -GROUP',
            ]],
        );

        $junk = [
            [$title . '/RARBG.txt', self::ROLE_TEXT, []],
            [$title . '/RARBG_DO_NOT_MIRROR.exe', self::ROLE_BLOB, []],
            [$title . '/poster.jpg', self::ROLE_IMAGE, []],
            [$title . '/folder.jpg', self::ROLE_IMAGE, []],
            [$title . '/Thumbs.db', self::ROLE_BLOB, []],
            [$title . '/.DS_Store', self::ROLE_BLOB, []],
            [$title . '/desktop.ini', self::ROLE_INI, []],
            [$title . '/@eaDir/SYNO_thumb.jpg', self::ROLE_IMAGE, []],
            [$title . '/Proof/proof.jpg', self::ROLE_IMAGE, []],
            [$title . '/Season 01/Subs/2_English.srt', self::ROLE_SUBTITLE, ['seasonFolder' => 'Season 01']],
            [
                $title . '/Season 01/56 Days (2026) - S01E02 - Episode Two [WEBDL-1080p][EAC3 5.1][h264]-GROUP.en.srt',
                self::ROLE_SUBTITLE,
                ['season' => 1, 'episodes' => [2], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E03 - Episode Three [WEBDL-1080p][EAC3 5.1][h264]-GROUP.eng.forced.srt',
                self::ROLE_SUBTITLE,
                ['season' => 1, 'episodes' => [3], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E04 - Episode Four [WEBDL-1080p][EAC3 5.1][h264]-GROUP.idx',
                self::ROLE_SUBTITLE_IDX,
                ['season' => 1, 'episodes' => [4], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E04 - Episode Four [WEBDL-1080p][EAC3 5.1][h264]-GROUP.sub',
                self::ROLE_SUBTITLE_SUB,
                ['season' => 1, 'episodes' => [4], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/sample-56.days.s01e01.mkv',
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [1], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E11 - Episode Eleven.mkv.part',
                self::ROLE_BLOB,
                ['season' => 1, 'episodes' => [11], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E12 - Episode Twelve.mkv.!qB',
                self::ROLE_BLOB,
                ['season' => 1, 'episodes' => [12], 'seasonFolder' => 'Season 01'],
            ],
            [
                $title . '/Season 01/56 Days (2026) - S01E13 - Episode Thirteen.mkv.crdownload',
                self::ROLE_BLOB,
                ['season' => 1, 'episodes' => [13], 'seasonFolder' => 'Season 01'],
            ],
        ];
        foreach ($junk as [$path, $role, $overrides]) {
            $files[] = self::file($path, $role, $overrides);
        }

        return new UnmanicuredFamily(
            'F9',
            'F9-junk',
            'series',
            1,
            'The control tree plus everything a download leaves beside it.',
            $files,
            [new UnmanicuredTitle($title, '56 Days', 2026, 443312, null, null, false)],
        );
    }

    /**
     * F10, names Linux keeps and Windows does not. Every episode number is distinct, so a file
     * that goes missing over SMB shows up as a missing row rather than as two spellings
     * sharing an item.
     *
     * The `Löwe` pair is one name in two Unicode normalizations, NFC then NFD. They are
     * different bytes and the same rendering, which is why the lab counts rows rather
     * than reading the page.
     */
    private static function f10Characters(): UnmanicuredFamily
    {
        $dir = '56 Days/Season 1/';
        $lowerDir = '56 days/Season 1/';
        $nfc = "L\u{00F6}we";
        $nfd = "Lo\u{0308}we";
        $files = [
            self::file($dir . "56 Days - S01E01 - It's & 100% Real!.mkv", self::ROLE_EPISODE, ['season' => 1, 'episodes' => [1], 'seasonFolder' => 'Season 1']),
            self::file($dir . "\u{00C9}t\u{00E9} S01E02.mkv", self::ROLE_EPISODE, ['season' => 1, 'episodes' => [2], 'seasonFolder' => 'Season 1']),
            self::file($dir . "\u{6771}\u{4EAC} S01E03.mkv", self::ROLE_EPISODE, ['season' => 1, 'episodes' => [3], 'seasonFolder' => 'Season 1']),
            self::file($dir . $nfc . ' S01E04.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [4], 'seasonFolder' => 'Season 1']),
            self::file($dir . $nfd . ' S01E05.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [5], 'seasonFolder' => 'Season 1']),
            self::file($dir . '56 Days  S01E06.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [6], 'seasonFolder' => 'Season 1']),
            self::file($dir . '56 Days S01E07 .mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [7], 'seasonFolder' => 'Season 1']),
            self::file($dir . '56 Days S01E08..mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [8], 'seasonFolder' => 'Season 1']),
            self::file($dir . 'Who: Am I? S01E09.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [9], 'seasonFolder' => 'Season 1']),
            self::file($dir . '56 DAYS S01E10.MKV', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [10], 'seasonFolder' => 'Season 1']),
            self::file($lowerDir . '56 days - S01E11.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [11], 'seasonFolder' => 'Season 1']),
        ];

        return new UnmanicuredFamily(
            'F10',
            'F10-characters',
            'series',
            1,
            'Names Linux keeps, including two that Windows cannot spell and a case-only sibling.',
            $files,
            [
                new UnmanicuredTitle('56 Days', '56 Days', null, null, null, null, false),
                new UnmanicuredTitle('56 days', '56 days', null, null, null, null, false),
            ],
            // The one family whose answer depends on the filesystem. A mount that folds case
            // shows `56 Days` and `56 days` as one directory under two names, and both list
            // exactly `Season 1`, so the walk reads the second as the first seen again. It
            // indexes the first spelling, skips the second and counts it unreadable, so the
            // family is one title and the file under the skipped spelling is unreachable. The
            // walk takes the spellings in byte order, which puts `56 Days` before `56 days`.
            [
                'titles' => 1,
                'unreachable_files' => ['56 days/Season 1/56 days - S01E11.mkv'],
                'reason' => 'The filesystem lists one directory under two spellings, so the second is the first seen again.',
            ],
        );
    }

    /**
     * F11, the preparer: a working folder configured as a library of unknown type, which is the
     * shape of a download directory. No episode is parsed, because only a series library
     * parses episodes, and no library reads a track from a name.
     *
     * These folders sit under no `complete/` level, because one family is one library root at title
     * depth 1, and a `complete/` between the root and the release folders would make `complete` the
     * only title.
     */
    private static function f11Preparer(): UnmanicuredFamily
    {
        $show = '56.Days.S01.1080p.WEB-DL-GROUP';
        $film = 'A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT';
        $discography = 'Artist.Discography.320kbps-GROUP';

        $files = [];
        foreach (self::EPISODE_WORDS as $number => $_word) {
            $files[] = self::file(
                sprintf('%s/56.Days.S01E%02d.1080p.WEB-DL-GROUP.mkv', $show, $number),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number]],
            );
        }
        $files[] = self::file($show . '/56.Days.S01.nfo', self::ROLE_NFO);
        $files[] = self::file($show . '/RARBG.txt', self::ROLE_TEXT);
        $files[] = self::file($show . '/Sample/56.Days.S01E01.sample.mkv', self::ROLE_EPISODE, ['season' => 1, 'episodes' => [1]]);
        $files[] = self::file($film . '/' . $film . '.mp4', self::ROLE_FILM_MP4);
        $files[] = self::file($film . '/' . $film . '.nfo', self::ROLE_NFO);
        $files[] = self::file($film . '/Sample/sample.mkv', self::ROLE_FILM_MKV);
        $files[] = self::file($discography . '/Album (2001)/01 - Track One.mp3', self::ROLE_MP3);
        $files[] = self::file($discography . '/Album (2001)/02 - Track Two.mp3', self::ROLE_MP3);
        $files[] = self::file($discography . '/Album (2005)/01 - Track One.mp3', self::ROLE_MP3);
        $files[] = self::file($discography . '/Album (2005)/02 - Track Two.mp3', self::ROLE_MP3);
        $files[] = self::file($discography . '/Artist.Discography.nfo', self::ROLE_NFO);
        $files[] = self::file($discography . '/folder.jpg', self::ROLE_IMAGE);

        return new UnmanicuredFamily(
            'F11',
            'F11-preparer',
            'unknown',
            1,
            'A download folder as a library of unknown type, which is the mediainfo-browser case.',
            $files,
            [
                new UnmanicuredTitle($show, '56 Days S01', null, null, null, null, false),
                new UnmanicuredTitle($film, 'A Letter to Momo', 2012, null, null, null, false),
                new UnmanicuredTitle($discography, 'Artist Discography 320kbps-GROUP', null, null, null, null, false),
            ],
        );
    }

    /**
     * F12, films and shows under one series root. The loose film cleans to a readable title
     * because the loose-file cleaner runs on it, the film folder keeps its scene string because
     * the cleaner never runs on a folder, and neither has an episode.
     */
    private static function f12MixedRoot(): UnmanicuredFamily
    {
        $show = '56 Days (2026)';
        $filmFolder = '5.Centimeters.Per.Second.2007.1080p.BluRay.x264-GROUP';
        $filmLoose = 'A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT.mp4';

        $files = [];
        foreach ([1, 2, 3] as $number) {
            $files[] = self::file(
                sprintf('%s/Season 1/56 Days - S01E%02d.mkv', $show, $number),
                self::ROLE_EPISODE,
                ['season' => 1, 'episodes' => [$number], 'seasonFolder' => 'Season 1'],
            );
        }
        $files[] = self::file($filmFolder . '/' . $filmFolder . '.mkv', self::ROLE_FILM_MKV);
        $files[] = self::file($filmLoose, self::ROLE_FILM_MP4);

        return new UnmanicuredFamily(
            'F12',
            'F12-mixed-root',
            'series',
            1,
            'A film folder and a loose film in a series library, beside a show that parses.',
            $files,
            [
                new UnmanicuredTitle($show, '56 Days', 2026, null, null, null, false),
                new UnmanicuredTitle($filmFolder, '5 Centimeters Per Second', 2007, null, null, null, false),
                new UnmanicuredTitle($filmLoose, 'A Letter to Momo', 2012, null, null, null, true),
            ],
        );
    }

    /**
     * F13, a movie root of nothing but loose films. Exercises the parser rule "Which folder is the
     * title" row at its edge: every file sits at title depth, so every file is its own title and no
     * two of them share one.
     *
     * It is the shape a hand-curated film folder has, and the one the scan's title-path memo
     * merged. The memo was keyed on the parent directory with no exclusion, so all five films
     * took the first one's path as their `title_path` and the root read as a single title
     * named after whichever film the sorted walk reached first. F4 measures the same defect
     * over episodes, where the per-file episode parse hid it behind ten entries on one title.
     * Here there are no entries to hide behind, and the count is titles.
     *
     * The five names are distinct after `cleanLooseFileName()` runs, including the two that are the
     * same film under two release names, which is what a folder assembled by hand actually holds. A
     * repeated display name would make the lab's split query fire on a family that has not split,
     * and the row asserts titles rather than names for the same reason.
     */
    private static function f13LooseFilms(): UnmanicuredFamily
    {
        /** @var list<array{0: string, 1: string, 2: string, 3: int}> $films */
        $films = [
            ['5.Centimeters.Per.Second.2007.1080p.BluRay.x264-GROUP.mkv', self::ROLE_FILM_MKV, '5 Centimeters Per Second', 2007],
            ['Byousoku.5.Centimeter.2007.1080p.BluRay.x265-QxR.mp4', self::ROLE_FILM_MP4, 'Byousoku 5 Centimeter', 2007],
            ['A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT.mp4', self::ROLE_FILM_MP4, 'A Letter to Momo', 2012],
            ['Angels.Egg.1985.1080p.BluRay.FLAC.x264-GROUP.mkv', self::ROLE_FILM_MKV, 'Angels Egg', 1985],
            ['Angels.Egg.AKA.Tenshi.no.Tamago.1985.REMASTERED.1080p.BluRay.x265-RARBG.mp4', self::ROLE_FILM_MP4, 'Angels Egg AKA Tenshi no Tamago', 1985],
        ];

        $files = [];
        $titles = [];
        foreach ($films as [$name, $role, $title, $year]) {
            $files[] = self::file($name, $role);
            $titles[] = new UnmanicuredTitle($name, $title, $year, null, null, null, true);
        }

        return new UnmanicuredFamily(
            'F13',
            'F13-loose-films',
            'movie',
            1,
            'A movie root holding nothing but loose films, where every file is its own title.',
            $files,
            $titles,
        );
    }

    /**
     * F14, films named as Radarr names them, without the `{tmdb-N}`. It is F2's counterpart
     * for Radarr: each folder reads its title and year and carries no id, so Radarr holds it by
     * path alone. None of the three is in the lab media, so Radarr adds each at this path.
     */
    private static function f14TagLessFilms(): UnmanicuredFamily
    {
        /** @var list<array{0: string, 1: string, 2: int}> $films */
        $films = [
            ['Casablanca (1942)', 'Casablanca', 1942],
            ['Seven Samurai (1954)', 'Seven Samurai', 1954],
            ['The Third Man (1949)', 'The Third Man', 1949],
        ];

        $files = [];
        $titles = [];
        foreach ($films as [$folder, $title, $year]) {
            $files[] = self::file($folder . '/' . $folder . ' - [Bluray-1080p][x264].mkv', self::ROLE_FILM_MKV);
            $titles[] = new UnmanicuredTitle($folder, $title, $year, null, null, null, false);
        }

        return new UnmanicuredFamily(
            'F14',
            'F14-tagless-films',
            'movie',
            1,
            'Radarr-named film folders without ids, which Radarr holds by path alone.',
            $files,
            $titles,
        );
    }

    /**
     * F15, one film folder per shape a film's other videos take. Exercises the parser rule "A
     * non-series, non-music file" and "Part number": a movie library puts every file of a folder on
     * the title item for its part number, so only the `cd1` and `cd2` pair gets two items.
     *
     * The shapes are Plex's and Jellyfin's naming conventions. Extras by suffix are
     * `-trailer`, `-behindthescenes` and `-deleted`, extras by subfolder are `Featurettes`,
     * `Behind The Scenes`, `Extras` and `Trailers`, two versions differ only in the text after
     * ` - `, and the Blu-ray folder is the disc's own tree with a short clip and a larger
     * feature clip. The DVD folder is a `VIDEO_TS` tree whose title spans two video objects,
     * and the last film is one `.iso`. The seven films are none of F14's and are not in the lab
     * media, so Radarr adds each at this path.
     */
    private static function f15FilmShapes(): UnmanicuredFamily
    {
        $suffix = 'Metropolis (1927)';
        $subfolder = 'Nosferatu (1922)';
        $versions = 'The General (1926)';
        $split = 'Sherlock Jr. (1924)';
        $bluRay = 'The Kid (1921)';
        $dvd = 'The Gold Rush (1925)';
        $image = 'The Cabinet of Dr. Caligari (1920)';
        $bluRayFile = static fn(string $path, string $role): UnmanicuredFile
            => self::file($bluRay . '/BDMV/' . $path, $role, ['filmRole' => 'disc']);
        $dvdFile = static fn(string $name, string $role): UnmanicuredFile
            => self::file($dvd . '/VIDEO_TS/' . $name, $role, ['filmRole' => 'disc']);

        $files = [
            self::file($suffix . '/' . $suffix . '.mkv', self::ROLE_FILM_MKV),
            self::file($suffix . '/' . $suffix . '-trailer.mkv', self::ROLE_EPISODE, ['filmRole' => 'trailer']),
            self::file($suffix . '/' . $suffix . '-behindthescenes.mkv', self::ROLE_EPISODE, ['filmRole' => 'behindthescenes']),
            self::file($suffix . '/' . $suffix . '-deleted.mkv', self::ROLE_EPISODE, ['filmRole' => 'deleted']),
            self::file($suffix . '/' . $suffix . '.en.srt', self::ROLE_SUBTITLE),
            self::file($subfolder . '/' . $subfolder . '.mkv', self::ROLE_FILM_MKV),
            self::file($subfolder . '/Featurettes/The Restoration.mkv', self::ROLE_EPISODE, ['filmRole' => 'featurette']),
            self::file($subfolder . '/Behind The Scenes/On Set.mkv', self::ROLE_EPISODE, ['filmRole' => 'behindthescenes']),
            self::file($subfolder . '/Extras/Interview with the Restorer.mkv', self::ROLE_EPISODE, ['filmRole' => 'other']),
            self::file($subfolder . '/Trailers/Theatrical Trailer.mkv', self::ROLE_EPISODE, ['filmRole' => 'trailer']),
            self::file($versions . '/' . $versions . ' - 1080p.mkv', self::ROLE_FILM_MKV),
            self::file($versions . '/' . $versions . ' - 2160p.mkv', self::ROLE_FILM_MKV),
            self::file($split . '/' . $split . ' - cd1.mkv', self::ROLE_FILM_MKV),
            self::file($split . '/' . $split . ' - cd2.mkv', self::ROLE_FILM_MKV, ['part' => 2]),
            $bluRayFile('index.bdmv', self::ROLE_DISC_NAVIGATION),
            $bluRayFile('MovieObject.bdmv', self::ROLE_DISC_NAVIGATION),
            $bluRayFile('PLAYLIST/00000.mpls', self::ROLE_DISC_NAVIGATION),
            $bluRayFile('CLIPINF/00000.clpi', self::ROLE_DISC_NAVIGATION),
            $bluRayFile('CLIPINF/00800.clpi', self::ROLE_DISC_NAVIGATION),
            $bluRayFile('STREAM/00000.m2ts', self::ROLE_M2TS),
            $bluRayFile('STREAM/00800.m2ts', self::ROLE_M2TS),
            $dvdFile('VIDEO_TS.IFO', self::ROLE_DISC_NAVIGATION),
            $dvdFile('VIDEO_TS.BUP', self::ROLE_DISC_NAVIGATION),
            $dvdFile('VTS_01_0.IFO', self::ROLE_DISC_NAVIGATION),
            $dvdFile('VTS_01_0.BUP', self::ROLE_DISC_NAVIGATION),
            $dvdFile('VTS_01_1.VOB', self::ROLE_VOB),
            $dvdFile('VTS_01_2.VOB', self::ROLE_VOB),
            self::file($image . '/' . $image . '.iso', self::ROLE_ISO),
        ];

        return new UnmanicuredFamily(
            'F15',
            'F15-film-shapes',
            'movie',
            1,
            'Film folders holding extras, two versions, a split film, a Blu-ray tree, a DVD tree and a disc image.',
            $files,
            [
                new UnmanicuredTitle($suffix, 'Metropolis', 1927, null, null, null, false),
                new UnmanicuredTitle($subfolder, 'Nosferatu', 1922, null, null, null, false),
                new UnmanicuredTitle($versions, 'The General', 1926, null, null, null, false),
                new UnmanicuredTitle($split, 'Sherlock Jr.', 1924, null, null, null, false),
                new UnmanicuredTitle($bluRay, 'The Kid', 1921, null, null, null, false),
                new UnmanicuredTitle($dvd, 'The Gold Rush', 1925, null, null, null, false),
                new UnmanicuredTitle($image, 'The Cabinet of Dr. Caligari', 1920, null, null, null, false),
            ],
        );
    }

    /** The words the control families spell episode numbers with, which also fixes their count. */
    private const array EPISODE_WORDS = [
        1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five',
        6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine', 10 => 'Ten',
    ];

    /**
     * @param array{season?: int|null, episodes?: list<int>, part?: int,
     *              split?: list<string>|null, seasonFolder?: string|null,
     *              distinct?: bool, filmRole?: string} $overrides
     */
    private static function file(string $path, string $role, array $overrides = []): UnmanicuredFile
    {
        return new UnmanicuredFile(
            $path,
            $role,
            $overrides['distinct'] ?? false,
            $overrides['season'] ?? null,
            $overrides['episodes'] ?? [],
            $overrides['part'] ?? 1,
            $overrides['splitSegments'] ?? null,
            $overrides['seasonFolder'] ?? null,
            $overrides['extendedSeason'] ?? null,
            $overrides['extendedEpisodes'] ?? null,
            $overrides['filmRole'] ?? 'feature',
        );
    }

    /**
     * The numbers a scan of the generated tree has to produce, per family.
     *
     * They are derived from the list above by the parser rules, so they state what the code does
     * rather than what it should do. `media_items` follows the branches of {@see
     * \App\Library\Identity\MediaItemIdentityResolver}: a movie library puts an extra's video on an
     * item of its own keyed by its path, a companion whose key extends that key on the same item,
     * and every other file on a title item keyed by part; a series or music file that carries media
     * and has a volume and an entry set takes the item for that exact ordered set; a companion file
     * joins that item when it already exists and the title item when it does not; and media with no
     * entry gets an item of its own.
     *
     * Media-carrying files are counted first, because they are the only ones that create a
     * volume, an entry or an entry item, so the second pass can ask whether the item a
     * companion names exists. `files_with_entry` counts the files that land on an entry item
     * rather than the files whose name parsed one: a `.part` parses an episode and joins the
     * title.
     *
     * Two keys are optional and present on one family each, because they state what that
     * family produces somewhere a default install does not go: `on_folding_filesystem` for a
     * mount that shows one directory under two spellings, and `on_extended_notations` for a
     * library path that reads more episode numberings than `SxxExx`.
     *
     * @return array<string, array{
     *     root: string, media_type: string, title_depth: int, purpose: string,
     *     files: int, titles: int, files_with_entry: int, files_on_title_item: int,
     *     files_on_dedicated_item: int, files_on_extra_item: int, media_volumes: int,
     *     media_entries: int, media_items: int,
     *     on_folding_filesystem?: array{titles: int, unreachable_files: list<string>, reason: string},
     *     on_extended_notations?: array{files_with_entry: int, files_on_title_item: int,
     *         files_on_dedicated_item: int, files_on_extra_item: int, media_volumes: int,
     *         media_entries: int, media_items: int, reason: string}
     * }>
     */
    public static function manifest(): array
    {
        $manifest = [];

        foreach (self::families() as $family) {
            $manifest[$family->key] = [
                'root' => $family->root,
                'media_type' => $family->mediaType,
                'title_depth' => $family->titleDepth,
                'purpose' => $family->purpose,
                'files' => count($family->files),
                'titles' => count($family->titles),
            ] + self::countsFor($family, false);

            if ($family->onFoldingFilesystem !== null) {
                $manifest[$family->key]['on_folding_filesystem'] = $family->onFoldingFilesystem;
            }

            $extended = self::countsFor($family, true);
            if ($extended !== self::countsFor($family, false)) {
                // The one family whose numbers move when its library path opts into the
                // extended episode notations. Recorded beside the row rather than replacing
                // it, because the row states what a default install produces and both are
                // true of the same tree.
                $manifest[$family->key]['on_extended_notations'] = $extended + [
                    'reason' => 'The library path reads 1x01, E01, Ep01 and - 01 - as well.',
                ];
            }
        }

        return $manifest;
    }

    /**
     * The seven counters a scan of one family produces, under one reading of its names.
     *
     * `$extended` picks which verdict each file is read by, so the two readings share this
     * loop rather than agreeing by hand. Everything below the verdict is identical, which is
     * the point: what changes between them is what a name parses to and nothing else.
     *
     * @return array{files_with_entry: int, files_on_title_item: int, files_on_dedicated_item: int,
     *     files_on_extra_item: int, media_volumes: int, media_entries: int, media_items: int}
     */
    private static function countsFor(UnmanicuredFamily $family, bool $extended): array
    {
        $withEntry = 0;
        $onTitleItem = 0;
        $onDedicatedItem = 0;
        $onExtraItem = 0;
        $extraItems = [];
        $volumes = [];
        $entries = [];
        $items = [];
        $entryItems = [];
        $companions = [];

        foreach ($family->files as $file) {
            $titlePath = self::titlePathFor($family, $file->path);
            [$volume, $entryNumbers] = self::entriesFor($family, $file, $extended);

            if ($family->mediaType === 'movie' && self::isPrimaryMedia($file->path)
                && !in_array($file->filmRole, ['feature', 'disc'], true)) {
                $onExtraItem++;
                $key = 'extra:' . $titlePath . ':' . self::extraKeyFor($family, $file->path);
                $items[$key] = true;
                $extraItems[$key] = true;
                continue;
            }

            if ($family->mediaType === 'movie' && self::isPrimaryMedia($file->path)) {
                $onTitleItem++;
                $items['title:' . $titlePath . ':' . $file->partNumber] = true;
                continue;
            }

            if (!self::isPrimaryMedia($file->path)) {
                $companions[] = $file;
                continue;
            }

            if ($volume !== null && $entryNumbers !== []) {
                $withEntry++;
                $volumes[$titlePath . ':' . $volume] = true;
                foreach ($entryNumbers as $entryNumber) {
                    $entries[$titlePath . ':' . $volume . ':' . $entryNumber] = true;
                }
                $key = self::entryItemKey($titlePath, $volume, $entryNumbers, $file->partNumber);
                $items[$key] = true;
                $entryItems[$key] = true;
                continue;
            }

            $onDedicatedItem++;
            $items['dedicated:' . $file->path] = true;
        }

        foreach ($companions as $file) {
            $titlePath = self::titlePathFor($family, $file->path);
            if ($family->mediaType === 'movie') {
                $companionKey = self::extraKeyFor($family, $file->path);
                foreach (array_keys($extraItems) as $extraItem) {
                    $prefix = substr($extraItem, strlen('extra:' . $titlePath . ':')) . '.';
                    if (str_starts_with($extraItem, 'extra:' . $titlePath . ':') && str_starts_with($companionKey, $prefix)) {
                        $onExtraItem++;
                        continue 2;
                    }
                }
                $onTitleItem++;
                $items['title:' . $titlePath . ':' . $file->partNumber] = true;
                continue;
            }

            [$volume, $entryNumbers] = self::entriesFor($family, $file, $extended);
            $key = self::entryItemKey($titlePath, $volume, $entryNumbers, $file->partNumber);

            if ($volume !== null && $entryNumbers !== [] && isset($entryItems[$key])) {
                $withEntry++;
                continue;
            }

            $onTitleItem++;
            $items['title:' . $titlePath . ':' . $file->partNumber] = true;
        }

        return [
            'files_with_entry' => $withEntry,
            'files_on_title_item' => $onTitleItem,
            'files_on_dedicated_item' => $onDedicatedItem,
            'files_on_extra_item' => $onExtraItem,
            'media_volumes' => count($volumes),
            'media_entries' => count($entries),
            'media_items' => count($items),
        ];
    }
    /**
     * The key an item takes from the exact ordered entry set it links to, which is what makes
     * two files share an item and what a companion looks itself up by.
     *
     * @param list<int> $entryNumbers
     */
    private static function entryItemKey(string $titlePath, ?int $volume, array $entryNumbers, int $partNumber): string
    {
        return 'entry:' . $titlePath . ':' . ($volume ?? '') . ':' . implode(',', $entryNumbers) . ':' . $partNumber;
    }

    /**
     * The volume and entry numbers a file resolves to, which is the season and episodes for a
     * series library and nothing anywhere else. A music file's entries come from its tags,
     * which this manifest does not model.
     *
     * @return array{0: int|null, 1: list<int>}
     */
    private static function entriesFor(UnmanicuredFamily $family, UnmanicuredFile $file, bool $extended = false): array
    {
        if ($family->mediaType === 'series') {
            return $extended
                ? [$file->extendedSeason(), $file->extendedEpisodes()]
                : [$file->season, $file->episodes];
        }

        return [null, []];
    }

    /**
     * The key a film extra's item takes, which is `FilmFileRoleParser::extraKey()` spelled for
     * a relative path: the components below the title, lowercased, without the extension.
     */
    private static function extraKeyFor(UnmanicuredFamily $family, string $relativePath): string
    {
        $components = array_slice(explode('/', $relativePath), $family->titleDepth);
        $last = array_pop($components);
        $components[] = pathinfo((string) $last, PATHINFO_FILENAME);

        return mb_strtolower(implode('/', $components));
    }

    /** The title path a file belongs to, which is arithmetic on the path and nothing else. */
    private static function titlePathFor(UnmanicuredFamily $family, string $relativePath): string
    {
        $components = explode('/', $relativePath);

        return implode('/', array_slice($components, 0, $family->titleDepth));
    }

    /** Whether a path's extension is one the app counts as carrying media of its own. */
    public static function isPrimaryMedia(string $path): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, self::PRIMARY_MEDIA_EXTENSIONS, true);
    }

    /** @return list<string> The extensions {@see isPrimaryMedia()} answers true for. */
    public static function primaryMediaExtensions(): array
    {
        return self::PRIMARY_MEDIA_EXTENSIONS;
    }

    /** @return list<string> Every extension this catalog uses, for the primary-media check. */
    public static function allExtensions(): array
    {
        $extensions = [];
        foreach (self::families() as $family) {
            foreach ($family->files as $file) {
                $extension = strtolower(pathinfo($file->path, PATHINFO_EXTENSION));
                if ($extension !== '') {
                    $extensions[$extension] = true;
                }
            }
        }

        return array_keys($extensions);
    }
}
