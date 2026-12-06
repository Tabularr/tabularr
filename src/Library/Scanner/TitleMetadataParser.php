<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;
use App\Library\ValueObjects\TitleMetadata;

class TitleMetadataParser
{
    /**
     * The tokens that mark the start of the release or encode suffix in a scene-style
     * filename. Everything from the first of them onward is noise rather than title, matched
     * whole-token and case-insensitively. See {@see cleanLooseFileName()}.
     *
     * A token earns its place only when it is unambiguous as a whole word. Short or
     * dictionary-word markers that scene names also use, such as `web`, `dd`, `dv`, `ts`,
     * `cam`, `multi`, `dual`, `limited` and `opus`, are left out, because truncating at one of
     * those costs a real title like `Web of Lies` or `Mr Hollands Opus` to save noise the year
     * and quality tokens already cut. A missed marker leaves a slightly long title, and a
     * false one truncates a real one where the user can see no cause.
     */
    private const array RELEASE_TOKENS = [
        // Resolution / scan
        '480p', '576p', '720p', '1080p', '1440p', '2160p', '1080i', '720i', '4k', '8k',
        // Source
        'bluray', 'blu-ray', 'bdrip', 'brrip', 'bdremux', 'web-dl', 'webdl', 'webrip',
        'hdtv', 'pdtv', 'dvdrip', 'hdrip', 'remux', 'telesync',
        // Video codec
        'x264', 'x265', 'h264', 'h265', 'hevc', 'avc', 'av1', 'xvid', 'divx', 'vp9',
        // Audio
        'dts', 'dts-hd', 'truehd', 'aac', 'ac3', 'eac3', 'ddp', 'flac', 'atmos',
        // Misc release markers
        'proper', 'repack', 'unrated', 'uncut', 'remastered',
        'hdr', 'hdr10', 'sdr', '10bit', '8bit',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * Parses the title metadata carried by a title path.
     *
     * `$filePath` is the path of the file this parse is performed for, when the caller has
     * one. It answers whether the title path is itself a file. A loose file sitting exactly at
     * title depth becomes its own title, so its `title_path` is the file's full path and the
     * name parsed here is a filename, extension and scene tokens included. Passing the file
     * path recognizes that case exactly, because the two paths name the same thing on disk,
     * rather than guessing from punctuation, which misreads an ordinary folder such as
     * `Se7en.1995` as a file.
     *
     * Omitting it, or passing a path that differs from `$titlePath`, parses the name as a
     * folder name, which is what every directory title relies on.
     */
    public function parse(string $titlePath, string $filePath = ''): TitleMetadata
    {
        $folderName = basename(rtrim($titlePath, '/'));

        if ($filePath !== '' && PathNormalizer::equalsOnDisk($titlePath, $filePath)) {
            $cleaned = self::cleanLooseFileName($folderName);
            $this->logger->debug(sprintf(
                'Title path is a loose file. Cleaned "%s" to "%s"',
                LogText::name($folderName),
                $cleaned,
            ), LogCategory::forClass(self::class));
            $folderName = $cleaned;
        } elseif (self::isReleaseName($folderName)) {
            $cleaned = self::cutReleaseSuffix($folderName);
            $this->logger->debug(sprintf(
                'Title folder is a release name. Cleaned "%s" to "%s"',
                LogText::name($folderName),
                $cleaned,
            ), LogCategory::forClass(self::class));
            $folderName = $cleaned;
        }

        $this->logger->debug('Parsing folder: ' . LogText::name($folderName), LogCategory::forClass(self::class));

        ['title' => $title, 'year' => $releaseYear] = self::splitTitleAndYear($folderName);
        $ids = FolderIdParser::parse($folderName);
        $tvdbId = $ids['tvdb'];
        $tmdbId = $ids['tmdb'];

        // The canonical kind comes from the owning library path's media type, so a new title
        // is stamped the way the migration backfilled the existing ones. A path with no kind
        // stamps null.
        $mediaKind = $this->libraryRegistry->getMediaKindForPath($titlePath);
        $kind = $mediaKind?->titleKind();

        // For a depth-2 music library the album folder is nested under the artist folder, so
        // the parent folder names the album artist. It is a fallback, because the merge layer
        // owns the canonical media_titles.artist and tags, Lidarr and Plex win.
        $artist = null;
        if ($mediaKind === MediaKind::Music && $this->libraryRegistry->getTitleDepthForPath($titlePath) >= 2) {
            $parent = basename(dirname(rtrim($titlePath, '/')));
            $artist = $parent === '' ? null : $parent;
        }

        $this->logger->debug(sprintf(
            'Parsed → title="%s" year=%s tvdb=%s tmdb=%s kind=%s artist=%s',
            LogText::name($title),
            $releaseYear ?? 'null',
            $tvdbId ?? 'null',
            $tmdbId ?? 'null',
            $kind ?? 'null',
            $artist ?? 'null',
        ), LogCategory::forClass(self::class));

        // TitleMetadata holds path-derived metadata. Sonarr and Radarr supply the slug on mediamanager_titles.
        return new TitleMetadata(
            $titlePath,
            $title,
            $releaseYear,
            $tvdbId,
            $tmdbId,
            $kind,
            $artist,
        );
    }

    /**
     * The title and year a folder name carries, as {@see parse()} reads them, with a release
     * string cleaned first. The metadata provider matcher searches by this pair, so a release
     * string also loses a trailing season or season range (S01, S01-S09), which no provider
     * title carries. The scanner's own title keeps it.
     *
     * @return array{title: string, year: ?int}
     */
    public static function folderTitleAndYear(string $folderName): array
    {
        $release = self::isReleaseName($folderName);
        $parsed = self::splitTitleAndYear($release ? self::cutReleaseSuffix($folderName) : $folderName);
        if ($release) {
            $cut = trim(preg_replace('/\s+S\d{1,2}(-S\d{1,2})?$/i', '', $parsed['title']) ?? $parsed['title']);
            $parsed['title'] = $cut === '' ? $parsed['title'] : $cut;
        }

        return $parsed;
    }

    /**
     * The title and year of a film kept loose, from its file name, cleaned as {@see parse()}
     * cleans a title path that is the file itself: the extension dropped, word spacing restored,
     * and the release suffix cut. The metadata provider matcher searches by this pair for a
     * title whose path is a file, because the folder parse would keep the extension and miss
     * the year in `Alien (1979).mkv`.
     *
     * @return array{title: string, year: ?int}
     */
    public static function looseFileTitleAndYear(string $filename): array
    {
        return self::splitTitleAndYear(self::cleanLooseFileName($filename));
    }

    /**
     * The `(YYYY)` year of a cleaned folder name, else its `[YYYY]` year of 19xx or 20xx, and the
     * title left once the year and the id tokens are stripped. A bracketed year is a year as a
     * parenthesized one is, as in `Angel's Egg [1985] 1080p`. A folder that is nothing but those
     * parts keeps its name as the title, because an empty title names nothing, groups with every
     * other empty title and cannot be searched for. cleanLooseFileName() makes the same promise
     * for the file case.
     *
     * @return array{title: string, year: ?int}
     */
    private static function splitTitleAndYear(string $folderName): array
    {
        $year = null;
        $yearPattern = '/\s*\(\d{4}\)\s*/';
        if (preg_match('/\((\d{4})\)/', $folderName, $yearMatch) === 1) {
            $year = (int) $yearMatch[1];
        } elseif (preg_match('/\[((?:19|20)\d{2})\]/', $folderName, $yearMatch) === 1) {
            $year = (int) $yearMatch[1];
            $yearPattern = '/\s*\[(?:19|20)\d{2}\]\s*/';
        }

        $title = preg_replace($yearPattern, ' ', $folderName) ?? $folderName;
        $title = FolderIdParser::stripTokens($title);
        $title = trim(preg_replace('/\s+/', ' ', $title) ?? $title);
        if ($title === '') {
            $title = trim($folderName);
        }

        return ['title' => $title, 'year' => $year];
    }

    /**
     * Whether a folder name is a release string rather than a name a person wrote.
     *
     * Two shapes qualify. A name with no space in it is one, because a person naming a folder
     * types spaces and a scene string separates its words with dots. A name carrying a
     * whole-word release marker is one too, because `1080p` and `BluRay` are never part of a
     * title, wherever they sit.
     *
     * Everything else is left alone, which is every folder Sonarr and Radarr write and every
     * spaced name a person chose. `A Letter to Momo (2012) {tmdb-100271}` carries no marker
     * and keeps every character, and `Web of Lies` is safe for the reason the token list is
     * already written for: `web` is not a marker.
     *
     * A single-word release marker on its own, such as a show called `Atmos`, is safe as well,
     * because {@see cleanLooseFileName()} refuses to cut a name down to nothing.
     */
    private static function isReleaseName(string $name): bool
    {
        if (!str_contains($name, ' ')) {
            return true;
        }

        foreach (explode(' ', $name) as $word) {
            if (self::isReleaseWord($word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns a media filename into something usable as a title.
     *
     * It drops the extension, restores word spacing, then cuts the release suffix. The result
     * is handed back to the folder-name parsing above, which is why a recognized year is
     * re-emitted in `(YYYY)` form: the year, tvdb and tmdb extraction stays in one place
     * rather than being duplicated for the file case.
     *
     * The last bare year before the release suffix is the release year, rather than the first.
     * A title can contain a year-shaped word, and `Blade.Runner.2049.2017.1080p` settles it:
     * cutting at 2049 yields "Blade Runner", and cutting at the last yields "Blade Runner
     * 2049" with release year 2017. A year in first position is the title rather than a
     * release year, as in `2012.mkv`.
     *
     * It never returns an empty string. A name that is nothing but release tokens keeps its
     * original spelling, because a blank title is worse than an ugly one.
     *
     * A folder name goes to {@see cutReleaseSuffix()} instead, which is this method without
     * the extension strip. A folder has no extension, so the strip has nothing of its own to
     * eat and eats the last word of the title instead: `Mr.Robot` ends in a dot and four
     * letters and would become `Mr`.
     */
    private static function cleanLooseFileName(string $filename): string
    {
        // Only an extension that starts with a letter counts, so `Movie.2020` keeps its
        // "2020", which a rule taking everything after the last dot would eat.
        $base = preg_replace('/\.[A-Za-z][A-Za-z0-9]{0,4}$/', '', $filename) ?? $filename;
        if (trim($base) === '') {
            $base = $filename;
        }

        return self::cutReleaseSuffix($base);
    }

    /**
     * The half of {@see cleanLooseFileName()} a folder name gets: word spacing restored, the
     * release suffix cut, and a bare year re-emitted as `(YYYY)`.
     *
     * It is separate because the other half, the extension strip, is only ever right about a
     * filename. A folder ends in whatever its name ends in, and a title whose last word is
     * four or five letters after a dot, such as `Mr.Robot`, loses that word to a rule looking
     * for `.mkv`.
     *
     * Everything the class docblock says about the cut applies here, because this is the cut.
     */
    private static function cutReleaseSuffix(string $base): string
    {
        // A scene name separates words with dots or underscores, and a real space survives.
        $spaced = str_replace(['.', '_'], ' ', $base);
        $spaced = trim(preg_replace('/\s+/', ' ', $spaced) ?? $spaced);
        if ($spaced === '') {
            return $base;
        }

        $tokens = explode(' ', $spaced);

        $releaseIndex = count($tokens);
        foreach ($tokens as $index => $word) {
            if (self::isReleaseWord($word)) {
                $releaseIndex = $index;
                break;
            }
        }

        // A year candidate is a bare 4-digit year, never in first position, and ahead of the
        // release suffix, because anything after it is already discarded.
        $yearIndex = null;
        $releaseYear = null;
        foreach ($tokens as $index => $word) {
            if ($index === 0 || $index >= $releaseIndex) {
                continue;
            }
            if (preg_match('/^(19|20)\d{2}$/', $word) === 1) {
                $yearIndex = $index;
                $releaseYear = $word;
            }
        }

        $cut = $yearIndex ?? $releaseIndex;
        if ($cut < 1) {
            // The name is nothing but release noise, so it keeps the spaced, extension-free
            // form rather than cutting to an empty title.
            return $spaced;
        }

        $title = implode(' ', array_slice($tokens, 0, $cut));
        if ($releaseYear !== null && preg_match('/\(\d{4}\)/', $title) !== 1) {
            $title .= ' (' . $releaseYear . ')';
        }

        return $title;
    }

    /**
     * Whether one word of a filename is a release marker. `SxxExx` and `SxxExxx` count,
     * because an episode ordinal is never part of a show's name and a loose episode file is
     * the shape that carries one.
     */
    private static function isReleaseWord(string $word): bool
    {
        $normalized = strtolower(trim($word, '()[]{}-'));
        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::RELEASE_TOKENS, true)) {
            return true;
        }

        return preg_match('/^s\d{1,2}e\d{1,3}$/', $normalized) === 1;
    }
}
