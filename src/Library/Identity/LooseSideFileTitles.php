<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Scanner\MediaPartParser;

/**
 * The title of a film or a video kept loose that a side file beside it joins, on a Movie path, an Other
 * path, or in a work folder.
 *
 * A file that sits where a path keeps its title folders is a title of its own, which suits a
 * film kept loose. Its subtitle, NFO file, or poster sits there too, and would be a title of its
 * own, `Alien (1979).en.srt` the title "Alien en" beside "Alien". So on a Movie path a file that is
 * neither video nor audio takes the title path of the film whose name it starts with, and a
 * scan, a task, and the adopter of files without a title all give it that title. One that pairs
 * with no film keeps its own title path and makes no title, as {@see TitleMakingFileRule} decides.
 * A work folder and an Other path keep each video loose there as a title of its own too, so a side
 * file kept loose beside it joins its title in the same way, because the name says which files belong
 * together there as it does beside a film, which puts a subtitle on its video's line. A side file
 * there that pairs with no video keeps a title of its own, and a Series path puts an episode's side
 * file on its episode by its name. See docs/MEDIA_IDENTITY.md "A side file of a film kept loose".
 *
 * The film's name ends where the side file's name goes on with a dot, a hyphen, or an underscore,
 * which is how Plex and Kodi name a subtitle, an NFO file, and artwork: `Alien (1979).en.srt`,
 * `Alien (1979).nfo`, and `Alien (1979)-poster.jpg`. The longest such name that a film title of the
 * folder holds wins, so `Aliens (1986).en.srt` never joins `Alien (1979).mkv`, and the comparison
 * is exact, as the name a player pairs by is. The film is read from the titles the library holds,
 * which a scan makes before it reaches the side files of the same folder, because it walks a
 * folder's videos first.
 *
 * A film kept loose in parts, `Dune (1984) - cd1.mkv` and `Dune (1984) - cd2.mkv`, is one film, as
 * Plex, Jellyfin, and Emby stack it. Each part takes the title of the lowest part of its stack that
 * a title holds, its own included, so a film whose first part is missing is one title too, and a
 * part that arrives later joins the title the film already has. A side file pairs with that title
 * by the name of any of its parts or by the name the parts share without their index, so
 * `Dune (1984).en.srt` and `Dune (1984) - cd2.en.srt` both join it. The parts' own part numbers
 * then follow {@see FilmPartStacks}. See docs/MEDIA_IDENTITY.md "A film kept loose in parts".
 */
class LooseSideFileTitles
{
    /** The characters a side file's name may go on with after its film's name. */
    private const string NAME_ENDS = '.-_';

    public function __construct(
        private readonly LibraryRegistry         $libraryRegistry,
        private readonly AudioVideoExtensions    $audioVideoExtensions,
        private readonly MediaIdentityRepository $repository,
        private readonly LoggerInterface         $logger,
        private readonly MediaPartParser         $mediaPartParser,
    ) {}

    /**
     * The title path `$filePath` takes: its film's title path when it is a side file of a film
     * kept loose on a Movie path, an Other path, or in a work folder, or a part of such a film on a
     * Movie path, and
     * `$titlePath` otherwise.
     */
    public function titlePathOf(string $filePath, string $titlePath): string
    {
        $answered = $this->titlePathFor($filePath, $titlePath);

        return $answered->isSuccess() ? $answered->getValue() : $titlePath;
    }

    /**
     * {@see titlePathOf()}, or a failure when the database did not answer which film the side file
     * or the part joins. A caller that writes the file's row asks this, because a side file taken
     * for one that pairs with no film would leave its film, and a read that failed says nothing
     * about that.
     *
     * @return Result<string>
     */
    public function titlePathFor(string $filePath, string $titlePath): Result
    {
        if ($this->isLooseFilm($filePath, $titlePath)) {
            return $this->stackTitlePath($titlePath);
        }
        if (!$this->isLooseSideFile($filePath, $titlePath)) {
            return Result::successWithString($titlePath);
        }
        $film = $this->filmTitlePath($titlePath);
        if ($film->isFailure()) {
            return $film;
        }

        return Result::successWithString($film->getValue() !== '' ? $film->getValue() : $titlePath);
    }

    /**
     * Whether `$filePath` sits at its own title path on a Movie path, an Other path, or in a work
     * folder and is neither video nor audio, so it joins a film's title, or on a Movie path makes none.
     */
    public function isLooseSideFile(string $filePath, string $titlePath): bool
    {
        $normalized = PathNormalizer::normalize($filePath);
        if ($titlePath === '' || $normalized !== $titlePath) {
            return false;
        }
        if ($this->audioVideoExtensions->contains((string) pathinfo($normalized, PATHINFO_EXTENSION))) {
            return false;
        }

        return $this->keepsFilmsLoose($normalized);
    }

    /**
     * The names below `$filmTitlePath`'s folder whose side files may join it, as the prefix their
     * paths start with, or null when the title path is no loose film's file. The adopter reads the
     * files without a title that start with it and asks {@see titlePathOf()} about each. The
     * prefix of a film in parts is what its name shares with the name of the whole film, so the
     * side files of every part and of the whole film are read.
     */
    public function sideFilePrefix(string $filmTitlePath): ?string
    {
        $extension = (string) pathinfo($filmTitlePath, PATHINFO_EXTENSION);
        if ($extension === '' || !$this->audioVideoExtensions->contains($extension) || !$this->keepsFilmsLoose($filmTitlePath)) {
            return null;
        }

        $stem = substr($filmTitlePath, 0, -strlen($extension) - 1);
        $folder = dirname($stem) . '/';
        foreach ($this->mediaPartParser->stemsWithoutPart(basename($filmTitlePath), MediaKind::Movie) as $whole) {
            $stem = substr($stem, 0, strlen($folder) + strspn(basename($stem) ^ $whole, "\0"));
        }

        return $stem;
    }

    /**
     * Whether `$path` lies on a Movie path, an Other path, or in a work folder, whose videos kept loose
     * take the side files beside them. An Other path and a work folder have no kind, so a path of a
     * library or a work folder with no kind is one of them, and a path outside them all is neither.
     */
    private function keepsFilmsLoose(string $path): bool
    {
        $owner = $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($path);

        return $owner !== null && ($owner->kind() === MediaKind::Movie || $owner->kind() === null);
    }

    /**
     * Whether `$filePath` sits at its own title path on a Movie path, is a video or audio file,
     * and holds a part index, so it may be a part of a film kept loose.
     */
    private function isLooseFilm(string $filePath, string $titlePath): bool
    {
        $normalized = PathNormalizer::normalize($filePath);
        if ($titlePath === '' || $normalized !== $titlePath
            || !$this->audioVideoExtensions->contains((string) pathinfo($normalized, PATHINFO_EXTENSION))
            || $this->mediaPartParser->stackPrefixes(basename($normalized), MediaKind::Movie) === []) {
            return false;
        }

        return $this->libraryRegistry->getMediaKindForPath($normalized) === MediaKind::Movie;
    }

    /**
     * The title path of the lowest part of `$titlePath`'s stack that a title holds, its own
     * included, `$titlePath` when no title holds a part, or a failure when the database did not
     * answer, which is logged. A lone `Harry Potter Part 2 (2011).mkv` therefore stays a film of its
     * own, as it does on a media server, because no title holds another part of it.
     *
     * @return Result<string>
     */
    private function stackTitlePath(string $titlePath): Result
    {
        $lowest = $this->lowestTitledPart($titlePath, dirname($titlePath), basename($titlePath), true);
        if ($lowest->isFailure()) {
            return $lowest;
        }

        return Result::successWithString($lowest->getValue() !== '' ? $lowest->getValue() : $titlePath);
    }

    /**
     * The title path of the lowest part of `$name`'s stack in `$folder` that a title holds, `$name`
     * itself included, an empty string when no title holds one, or a failure when the database did
     * not answer, which is logged.
     *
     * The lowest part wins so every part of a stack reads the same title, whichever arrived first
     * and whichever titles earlier scans made: `cd3` joins the title `cd2` holds when there is no
     * title of `cd1`, and a `cd1` that arrives later joins that title too, because its own name holds
     * none. A video's name compares with its extension, because Plex stacks parts in one container
     * only, and a side file's film name `$name` compares with the parts' names without theirs.
     *
     * @return Result<string>
     */
    private function lowestTitledPart(string $forPath, string $folder, string $name, bool $withExtension): Result
    {
        /** @var array<string, string> $titled each part's title path, keyed by the part's name */
        $titled = [];
        foreach ($this->mediaPartParser->stackPrefixes($name, MediaKind::Movie) as $prefix) {
            $found = $this->titlePathsNamed($forPath, $folder . '/' . $prefix);
            if ($found->isFailure()) {
                return $found;
            }
            foreach ($found->getValue() as $titlePath) {
                $extension = (string) pathinfo($titlePath, PATHINFO_EXTENSION);
                if (dirname($titlePath) === $folder && $this->audioVideoExtensions->contains($extension)) {
                    $titled['#' . ($withExtension ? basename($titlePath) : substr(basename($titlePath), 0, -strlen($extension) - 1))] ??= $titlePath;
                }
            }
        }
        $siblings = [];
        foreach (array_keys($titled) as $key) {
            if ($key !== '#' . $name) {
                $siblings[] = substr($key, 1);
            }
        }
        foreach ($this->mediaPartParser->stacks($name, $siblings, MediaKind::Movie) as $stack) {
            foreach ($stack->namesByPart as $names) {
                foreach ($names as $part) {
                    if (isset($titled['#' . $part])) {
                        return Result::successWithString($titled['#' . $part]);
                    }
                }
            }
        }

        return Result::successWithString($titled['#' . $name] ?? '');
    }

    /**
     * The title path of the loose film in the side file's folder whose name its name starts with,
     * an empty string when there is none, or a failure when the database did not answer, which is
     * logged.
     *
     * @return Result<string>
     */
    private function filmTitlePath(string $sideFilePath): Result
    {
        $folder = dirname($sideFilePath);
        $name = basename($sideFilePath);
        foreach (self::filmNames($name) as $filmName) {
            // A part's side file joins the title of its stack's lowest part before any title of its
            // own part, which an earlier scan may have left without a file.
            $part = $this->lowestTitledPart($sideFilePath, $folder, $filmName, false);
            if ($part->isFailure() || $part->getValue() !== '') {
                return $part;
            }
            $found = $this->titlePathsNamed($sideFilePath, $folder . '/' . $filmName . '.');
            if ($found->isFailure()) {
                return $found;
            }
            foreach ($found->getValue() as $titlePath) {
                $rest = substr($titlePath, strlen($folder) + strlen($filmName) + 2);
                if ($rest !== '' && !str_contains($rest, '.') && !str_contains($rest, '/') && $this->audioVideoExtensions->contains($rest)) {
                    return Result::successWithString($titlePath);
                }
            }

            $whole = $this->titlePathsNamed($sideFilePath, $folder . '/' . $filmName);
            if ($whole->isFailure()) {
                return $whole;
            }
            foreach ($whole->getValue() as $titlePath) {
                if ($this->isPartOf($titlePath, $folder, $filmName)) {
                    return Result::successWithString($titlePath);
                }
            }
        }

        return Result::successWithString('');
    }

    /**
     * The title paths that start with `$prefix`, or a failure when the database did not answer
     * which film `$filePath` joins, which is logged.
     *
     * @return Result<list<string>>
     */
    private function titlePathsNamed(string $filePath, string $prefix): Result
    {
        $found = $this->repository->findTitlePathsNamed($prefix);
        if ($found->isFailure()) {
            $this->logger->warning('Read no film for ' . LogText::path($filePath) . ', so its title is left as it is: ' . $found->getMessage(), LogCategory::forClass(self::class));

            return Result::databaseFailure($found->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return $found;
    }

    /** Whether `$titlePath` is a loose part, in `$folder`, of the film whose whole name is `$filmName`. */
    private function isPartOf(string $titlePath, string $folder, string $filmName): bool
    {
        if (dirname($titlePath) !== $folder || !$this->audioVideoExtensions->contains((string) pathinfo($titlePath, PATHINFO_EXTENSION))) {
            return false;
        }

        return in_array($filmName, $this->mediaPartParser->stemsWithoutPart(basename($titlePath), MediaKind::Movie), true);
    }

    /**
     * Each name a film this side file belongs to may have, longest first: the side file's name up
     * to each dot, hyphen, or underscore in it.
     *
     * @return list<string>
     */
    private static function filmNames(string $sideFileName): array
    {
        $names = [];
        for ($at = strlen($sideFileName) - 1; $at > 0; $at--) {
            if (str_contains(self::NAME_ENDS, $sideFileName[$at])) {
                $names[] = substr($sideFileName, 0, $at);
            }
        }

        return array_values(array_unique($names));
    }
}
