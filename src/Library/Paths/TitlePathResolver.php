<?php

declare(strict_types=1);

namespace App\Library\Paths;

use App\Config\LibraryPathMatcher;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;

/**
 * Resolves a path to its title folder, and answers where a path sits relative to that title
 * folder.
 *
 * A title folder is the directory representing one show, film or album. Where it sits below
 * its configured library root or work folder comes from configuration rather than from the
 * shape of the path, and {@see \App\Config\Model\TitleFolderLayout} answers it.
 *
 * {@see PathNormalizer} is the single path-normalization authority and nothing here
 * re-implements it.
 */
class TitlePathResolver
{
    /**
     * A one-entry memo for {@see getTitlePath()}.
     *
     * The batch pipeline resolves the same file path several times in a row, for group
     * stamping, identity registration and relative-path derivation, so remembering the last
     * answer removes most of the repeated normalize and match work. It is keyed on the raw
     * input string, so a config change mid-flight is stale for at most one repeated path.
     */
    private ?string $lastRealPath = null;
    private string $lastTitlePath = '';

    /**
     * A one-entry directory memo.
     *
     * A batch run visits files folder by folder, and a file's title path is independent of its
     * filename whenever the title folder lies at or above the file's parent directory. Every
     * sibling then shares the answer, so consecutive files skip the normalize, mount-map and
     * library-match pipeline, measured at about 90 µs per call on a 34k-file run and paid
     * twice per file. A file sitting exactly at title depth resolves a title path containing
     * its own filename, and the prefix check at the write site keeps those out of the memo.
     * Siblings below the root share their first component, so a title folder exception
     * never gives two of them different layouts. The config-change staleness bound is one
     * directory.
     */
    private ?string $lastDirKey = null;
    private ?string $lastDirTitlePath = null;

    public function __construct(
        private readonly LibraryRegistry  $libraryRegistry,
        private readonly MountMapResolver $mountMapResolver,
    ) {}

    public function getTitlePath(string $realPath): string
    {
        if ($realPath === $this->lastRealPath) {
            return $this->lastTitlePath;
        }

        $dirKey = dirname($realPath);
        if ($dirKey === $this->lastDirKey && $this->lastDirTitlePath !== null) {
            $this->lastRealPath = $realPath;
            $this->lastTitlePath = $this->lastDirTitlePath;

            return $this->lastDirTitlePath;
        }

        $titlePath = $this->resolveTitlePath($realPath);
        $this->lastRealPath = $realPath;
        $this->lastTitlePath = $titlePath;

        // The directory memo is sound only when the filename played no part in the answer.
        // That holds when no library matched, because matching is prefix-based and a library
        // root never extends past the parent directory into a filename, so every sibling
        // fails identically, and when the title folder sits at or above the parent directory.
        // A title path that includes the filename, from a file exactly at title depth, is
        // re-resolved per sibling and leaves the memo empty for this directory.
        //
        // The containment test is the on-disk one, because the two sides can be spelled
        // differently and still name the same folder. $titlePath is built on the configured
        // library spelling while $dirKey carries whatever spelling the walk produced, so a
        // byte-wise compare answers "not contained" for every file of a case-differing
        // library and disables the memo.
        $this->lastDirKey = $dirKey;
        $normalizedDir = PathNormalizer::normalize($dirKey);
        $this->lastDirTitlePath = ($titlePath === ''
            || PathNormalizer::isAncestorOrEqualOnDisk($titlePath, $normalizedDir))
            ? $titlePath
            : null;

        return $titlePath;
    }

    private function resolveTitlePath(string $realPath): string
    {
        $normalizedPath = PathNormalizer::normalize($realPath);
        if ($normalizedPath === '') {
            return '';
        }

        $match = $this->findLibraryPathMatch($normalizedPath);
        if ($match === null) {
            return '';
        }

        $libraryPath = $match->path;
        $libraryLength = strlen($libraryPath);

        // The matcher answered on a case-folded comparison, and the fold does not preserve
        // byte length. See {@see PathNormalizer::onDiskKey()}. Cutting on a length that does
        // not correspond would mint a title_path from the middle of a component, and
        // title_path is the identity key every media row hangs off. The prefix is verified on
        // the unfolded strings, and a path that cannot be cut cleanly is treated as owned by
        // nobody, which the scan pipeline refuses recoverably.
        if (($normalizedPath[$libraryLength] ?? '') !== '/'
            || !PathNormalizer::equalsOnDisk(substr($normalizedPath, 0, $libraryLength), $libraryPath)
        ) {
            return '';
        }

        // Descend from the library path rather than ascending from the file. For
        // library=/media/ANIME and file=/media/ANIME/Show/Season 01/ep.mkv, depth 1 gives
        // /media/ANIME/Show and depth 2 gives /media/ANIME/Show/Season 01.
        $relative = substr($normalizedPath, $libraryLength + 1); // strip library prefix + '/'
        $components = explode('/', $relative);
        $titleComponents = array_slice($components, 0, $match->titleFolderLayout()->titleComponentCount($components));

        return $libraryPath . '/' . implode('/', $titleComponents);
    }

    /**
     * The title path below its library root or work folder, as `Artist/Album` for a music
     * library at depth 2, or '' when no library owns the path.
     *
     * The title path is built on the matched root's own spelling, so the cut is a plain
     * offset into it.
     */
    public function getTitlePathBelowRoot(string $realPath): string
    {
        $titlePath = $this->getTitlePath($realPath);
        if ($titlePath === '') {
            return '';
        }
        $match = $this->findLibraryPathMatch(PathNormalizer::normalize($realPath));
        if ($match === null || !str_starts_with($titlePath, $match->path . '/')) {
            return '';
        }

        return substr($titlePath, strlen($match->path) + 1);
    }

    public function getTitleFolderName(string $realPath): string
    {
        $normalized = PathNormalizer::normalize($realPath);

        // A file path resolves to its title path first. It counts as a file only when the
        // basename ends with an extension, a dot followed by non-space and non-slash
        // characters, such as ".mkv".
        $basename = basename($normalized);
        if (preg_match('/\.[^\/\s]+$/', $basename)) {
            $normalized = PathNormalizer::normalize($this->getTitlePath($normalized));
        }

        return basename($normalized);
    }

    /**
     * The part of $realPath below its title folder.
     *
     * Only the comparison is case-folded, and only on a case-insensitive filesystem. The title
     * path is built on the configured library spelling while $realPath carries whatever
     * spelling its caller holds, so on Windows the two differ in case and name the same
     * folder, and a byte-wise prefix test falls through to the fallback and returns the whole
     * absolute path as a relative one.
     *
     * The cut is measured on the unfolded title path and the prefix is verified with
     * {@see PathNormalizer::equalsOnDisk()}, so no offset depends on the fold being
     * length-preserving, which it is not. See {@see PathNormalizer::onDiskKey()}. The tail is
     * returned as spelled.
     */
    public function getRelativePath(string $realPath): string
    {
        $titlePath = PathNormalizer::normalize($this->getTitlePath($realPath));
        $realPath = PathNormalizer::normalize($realPath);
        $titleLength = strlen($titlePath);

        if ($titlePath !== ''
            && ($realPath[$titleLength] ?? '') === '/'
            && PathNormalizer::equalsOnDisk(substr($realPath, 0, $titleLength), $titlePath)
        ) {
            return substr($realPath, $titleLength + 1);
        }

        // The fallback for a path that is not under the expected title path.
        return ltrim($realPath, '/');
    }

    /**
     * Whether $path is itself a title folder, sitting exactly where the matching library
     * path's {@see \App\Config\Model\TitleFolderLayout} puts it.
     *
     * It is arithmetic over path components relative to the library, compared against the
     * configured depth, and it does not cross-check the media_titles table. A caller needing
     * semantic confirmation does that itself.
     *
     * For a library at /media/TV with title_depth 2, /media/TV is false at 0 components,
     * /media/TV/Drama is false at 1, /media/TV/Drama/The Bear is true at 2, and
     * /media/TV/Drama/The Bear/S02 is false at 3.
     */
    public function isTitlePath(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return false;
        }

        $match = $this->findLibraryPathMatch($normalized);
        if ($match === null) {
            return false;
        }

        $libraryPath = $match->path;

        // Must be strictly inside the library, not the library root itself.
        if ($normalized === $libraryPath || !str_starts_with($normalized, $libraryPath . '/')) {
            return false;
        }

        $relative = substr($normalized, strlen($libraryPath) + 1);
        $components = explode('/', $relative);

        return count($components) === $match->titleFolderLayout()->titleComponentCount($components);
    }

    /** Whether $path is the root folder of a configured library or work folder itself. */
    public function isLibraryRoot(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return false;
        }
        $match = $this->findLibraryPathMatch($normalized);

        return $match !== null && PathNormalizer::equalsOnDisk($normalized, $match->path);
    }

    /**
     * Whether $path is a title folder or anything nested beneath one, sitting at or below
     * the title level the matching library path's layout gives.
     *
     * It is the scope in which a per-file operation that fans out a whole folder, such as the
     * Edit Tracks modal, is safe: a title, a season or a deeper sub-folder, and never the
     * library root or a category folder above the title level.
     *
     * For a library at /media/TV with title_depth 2, /media/TV and /media/TV/Drama are false,
     * and /media/TV/Drama/The Bear and /media/TV/Drama/The Bear/S02 are true.
     */
    public function isTitleOrBelowPath(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return false;
        }

        $match = $this->findLibraryPathMatch($normalized);
        if ($match === null) {
            return false;
        }

        $libraryPath = $match->path;

        // Must be strictly inside the library, not the library root itself.
        if ($normalized === $libraryPath || !str_starts_with($normalized, $libraryPath . '/')) {
            return false;
        }

        $relative = substr($normalized, strlen($libraryPath) + 1);
        $components = explode('/', $relative);

        return count($components) >= $match->titleFolderLayout()->titleComponentCount($components);
    }

    /**
     * The path components that read as a season folder.
     *
     * `Season <n>` and `Specials` are the Servarr spellings, and the space is optional so
     * `Season1` and `season02` match. `S01`, `Series 1` and `Staffel 1` are the three a
     * hand-curated library uses instead. On an unmanicured library they were five of the eight
     * files a batch task grouped as `Unknown Season`.
     *
     * Each alternative is a whole component, because the pattern demands a slash before it
     * and one after, so `S01E01` is not an `S01` folder and the `Series` in
     * `/media/Series/Show` is not a `Series 1` one. A digit-less word is no component
     * either: `Series` and `Staffel` on their own are ordinary folder names and stay that
     * way.
     *
     * The trailing slash is a lookahead rather than a match, so two season folders in a row
     * are both found. Consuming it would hide the second one behind the first.
     */
    private const string SEASON_FOLDER_PATTERN = '/\/(Season\s*\d+|Series\s*\d+|Staffel\s*\d+|S\d+|Specials)(?=\/)/i';

    /** Recognizes a complete season folder name using the scanner's folder vocabulary. */
    public static function isSeasonFolder(string $name): bool
    {
        return preg_match(self::SEASON_FOLDER_PATTERN, '/' . $name . '/', $matches) === 1
            && $matches[1] === $name;
    }

    /**
     * Extracts the season-folder token from a path, such as "Season 1" or "Specials", and
     * returns null when the path is not inside a recognized season folder. It matches the
     * forward-slash separated paths the scanner produces.
     *
     * The deepest matching component wins. A season folder is the file's own parent or close
     * to it, while anything shallower that matches is a library root or a category folder
     * that happens to be spelled like one, such as a library at `/mnt/S3`. Reading the first
     * match instead would answer `S3` for every file in that library.
     *
     * The answer groups a batch task's files and nothing else. Identity, meaning the season a
     * file belongs to and the entry it resolves to, comes from the name through
     * {@see \App\Library\Scanner\EpisodeParser} and never from the folder, so
     * widening this pattern cannot move a file between seasons.
     */
    public function extractSeasonFolder(string $path): ?string
    {
        if (preg_match_all(self::SEASON_FOLDER_PATTERN, $path, $matches) < 1) {
            return null;
        }

        return (string) end($matches[1]);
    }

    /**
     * The season number the season folder above a file states, or null when there is none.
     *
     * `Specials` is season 0, which is the number Servarr, Plex and this app all give it, and
     * every other spelling carries its digits. A path with no season folder has no season, and
     * null is that rather than a zero.
     *
     * It exists for the extended episode notations, none of which names a season: the folder
     * is the only thing that can, and a file without one is left unparsed rather than assigned
     * a season nothing states. See
     * {@see \App\Library\Scanner\EpisodeParser::parse()}.
     */
    public function extractSeasonNumber(string $path): ?int
    {
        return self::seasonFolderNumber($path);
    }

    /** {@see extractSeasonNumber()}, for a caller that holds no resolver, because the rule reads the path alone. */
    public static function seasonFolderNumber(string $path): ?int
    {
        if (preg_match_all(self::SEASON_FOLDER_PATTERN, $path, $matches) < 1) {
            return null;
        }
        if (preg_match('/(\d+)/', (string) end($matches[1]), $digits) === 1) {
            return (int) $digits[1];
        }

        return 0;
    }

    /**
     * The library path or work folder path owning $normalizedPath.
     *
     * A work folder file resolves a title path inside its work folder, so every consumer of a
     * title path, identity and trash first, treats it as it treats a library file.
     */
    private function findLibraryPathMatch(string $normalizedPath): ?LibraryPath
    {
        return LibraryPathMatcher::match(
            $this->libraryRegistry->getLibrariesAndWorkFolders(),
            $this->mountMapResolver->resolveForMatch($normalizedPath),
        );
    }
}
