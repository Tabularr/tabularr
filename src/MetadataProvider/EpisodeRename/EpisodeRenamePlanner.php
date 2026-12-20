<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNameMode;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\EpisodeNumberRewriter;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\RenameTurns;
use App\Library\Rename\SeasonFolderNames;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\EntryNumbers;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\SearchMatchHolds;

/**
 * Plans the rename of one series to an episode order. It reads the library, the episode map, and
 * the folders, and changes nothing.
 *
 * A series is renamed whole or not at all. One file the order does not place stops it, unless the
 * run renames in part, and then that file and every file that would take its number stay as they
 * are. See docs/METADATA_PROVIDERS.md "Renaming to an order".
 *
 * Two files that would take one number stop the series, unless a person chose them as the parts of
 * that episode in Reorder Files. Those are named as its parts: the first keeps a part
 * ending it has, such as ` pt1`, or takes ` - part1`, and every later part is named from the first
 * one's new name with the same ending and its own index, so Plex stacks them.
 *
 * A series whose only match is a search match nobody confirmed is not renamed at all, as
 * {@see \App\MetadataProvider\Support\SearchMatchHold} decides, and its plan says so in its stop.
 * The plan is what both the task's run and the Files on Disk panel of an Episode Matching card
 * read, so the panel never offers a rename the run refuses.
 */
class EpisodeRenamePlanner
{
    public function __construct(
        private readonly EpisodeRenameRepository $repository,
        private readonly EpisodeRenameOrders $orders,
        private readonly EpisodeMapRepository $map,
        private readonly SeriesEntryParser $parser,
        private readonly RenamedNameFitter $nameFitter,
        private readonly FileTransfer $fileTransfer,
        private readonly SearchMatchHolds $searchMatchHolds,
    ) {}

    /**
     * @param string $order An `EpisodeOrder` value, or {@see EpisodeRenameOrders::EACH_SERIES}.
     * @param bool $seasonFolders Whether a file whose season changes moves to that season's folder.
     * @param bool $inPart Whether a series is renamed without the files that stop it.
     * @param list<string>|null $runPaths The files the run holds, null where it holds them all.
     * @param list<list<int>> $parts The library ids of each group of files a person chose as the parts of one episode, part 1 first.
     * @return Result<SeriesRenamePlan>
     */
    public function plan(int $titleId, string $order, bool $seasonFolders, bool $inPart, ?array $runPaths = null, ?LongNameMode $longNames = null, array $parts = []): Result
    {
        $title = $this->repository->title($titleId);
        if ($title->isFailure()) {
            return $title;
        }
        $managers = $this->repository->managersOf([$titleId]);
        if ($managers->isFailure()) {
            return $managers;
        }
        $found = $this->orders->of($titleId, $order);
        if ($found->isFailure()) {
            return $found;
        }
        ['label' => $label, 'members' => $members, 'reason' => $reason, 'service' => $service] = $found->getValue();
        $name = $title->getValue()['title'] ?? '';
        $titlePath = $title->getValue()['titlePath'] ?? '';
        $manager = $managers->getValue()[$titleId][0] ?? '';
        $series = ($title->getValue()['kind'] ?? '') === MediaKind::Series->titleKind();
        // The order and the episode titles come from the series' match, which a search match
        // nobody confirmed must not write into file names.
        $held = $series ? $this->searchMatchHolds->heldBy($titleId) : Result::successWithArray([]);
        if ($held->isFailure()) {
            return $held;
        }
        $left = match (true) {
            !$series          => SeriesRenameStop::withoutOrder('It is not a series'),
            $held->getValue() !== [] => SeriesRenameStop::matchNotConfirmed($held->getValue()),
            $manager !== ''   => SeriesRenameStop::namedBy(ConnectionTypes::find($manager)->label ?? $manager),
            $members === null => SeriesRenameStop::withoutOrder($reason),
            default           => null,
        };
        if ($left !== null || $members === null) {
            return Result::successWithObject(new SeriesRenamePlan($titleId, $name, $titlePath, $label, $left, service: $service), 'Series left.', LogLevel::Debug);
        }
        $files = $this->repository->files($titleId);
        if ($files->isFailure()) {
            return $files;
        }
        // The map matches the files with the episodes of the provider the order is of, TMDB or TVDB.
        $matches = $this->map->matches($titleId, $service);
        if ($matches->isFailure()) {
            return Result::databaseFailure('The episode map could not be read.')->withCause($matches)->withCategory(LogCategory::forClass(self::class));
        }

        $placed = $this->placed($files->getValue(), $matches->getValue(), $members);
        $placed = self::asParts($placed, $parts);
        $placed = $this->named($placed, $titlePath, $members, $seasonFolders, $longNames);
        $run = $runPaths === null ? null : array_fill_keys($runPaths, true);
        foreach ($placed as $path => $file) {
            if ($file->state === EpisodeRenameState::Rename && $run !== null && !isset($run[$path])) {
                $placed[$path] = $file->as(EpisodeRenameState::NotInRun);
            }
        }

        // Each file left in place can keep another from its number, so this ends when none does.
        while (true) {
            $clashes = $this->clashes($placed);
            $placed = [...$placed, ...$clashes];
            if ($clashes === []) {
                break;
            }
        }
        $stopping = array_values(array_filter($placed, static fn(EpisodeRenameFile $file): bool => $file->state->stops()));
        if ($stopping !== [] && !$inPart) {
            return Result::successWithObject(
                new SeriesRenamePlan($titleId, $name, $titlePath, $label, SeriesRenameStop::files(self::firstCause($stopping)), $placed, service: $service),
                'Series left whole.',
                LogLevel::Debug,
            );
        }
        [$moves, $after, $rings] = self::ordered($placed);

        return Result::successWithObject(new SeriesRenamePlan($titleId, $name, $titlePath, $label, null, $placed, $moves, $after, $service, $rings), 'Series planned.', LogLevel::Debug);
    }

    /**
     * The files that may not take the numbers their new names hold, with the number. Another file of
     * the series would have it once all are renamed, as a file that was added since, or one that
     * stays itself. A series that cannot be read keeps none back.
     *
     * @param list<int> $titleIds
     * @param array<string, string> $newPaths By path.
     * @return array<string, string> The number by path, such as S02E01.
     */
    public function keptByNumber(array $titleIds, array $newPaths): array
    {
        $files = [];
        foreach ($titleIds as $titleId) {
            $read = $this->repository->files($titleId);
            foreach ($read->isSuccess() ? $read->getValue() : [] as $file) {
                $numbers = isset($newPaths[$file->path]) ? $this->parser->parse($newPaths[$file->path]) : null;
                $files[$titleId][$file->path] = $numbers?->volumeNumber === null || $numbers->entryNumbers === []
                    ? $file->as(EpisodeRenameState::Same)
                    : $file->to($numbers->volumeNumber, $numbers->entryNumbers, EpisodeRenameState::Rename);
            }
        }
        $kept = [];
        foreach ($files as $ofTitle) {
            while (true) {
                $clashing = self::sharingNumbers($ofTitle);
                foreach ($clashing as $path) {
                    $kept[$path] = $ofTitle[$path]->newNumber();
                    $ofTitle[$path] = $ofTitle[$path]->as(EpisodeRenameState::Same);
                }
                if ($clashing === []) {
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * The files with the numbers the order gives them.
     *
     * @param list<EpisodeRenameFile> $files
     * @param array<int, EpisodeMatch> $matches By entry.
     * @return array<string, EpisodeRenameFile> By path.
     */
    private function placed(array $files, array $matches, EpisodeOrderMembers $members): array
    {
        $places = $members->places();
        $placed = [];
        foreach ($files as $file) {
            $placed[$file->path] = self::place($file, $matches, $places);
        }

        return $this->withVersionsLeftBehind($placed);
    }

    /**
     * The files of each group a person chose as the parts of one episode, marked as its parts in the
     * group's order, where the order places every file of the group on that one episode. A part
     * that already has the number is renamed too, because it takes a part ending. A group the order
     * places otherwise, or one whose files the series does not hold, stays as it is, so its files
     * keep each other from the number as any two files of one number do.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @param list<list<int>> $parts
     * @return array<string, EpisodeRenameFile>
     */
    private static function asParts(array $files, array $parts): array
    {
        $byId = [];
        foreach ($files as $path => $file) {
            $byId[$file->mediaFileId][] = (string) $path;
        }
        foreach ($parts as $group) {
            $paths = array_values(array_map(static fn(array $found): string => $found[0], array_filter(
                array_map(static fn(int $id): array => $byId[$id] ?? [], $group),
                static fn(array $found): bool => count($found) === 1,
            )));
            $placed = array_all($paths, static fn(string $path): bool => in_array($files[$path]->state, [EpisodeRenameState::Same, EpisodeRenameState::Rename], true));
            $places = array_unique(array_map(static fn(string $path): string => implode(',', $files[$path]->placesAfter()), $paths));
            if (count($paths) < 2 || count($paths) !== count($group) || !$placed || count($places) !== 1) {
                continue;
            }
            $key = 'parts:' . implode(',', $group);
            foreach ($paths as $index => $path) {
                $file = $files[$path];
                $files[$path] = $file->to($file->toSeason, $file->toEpisodes === [] ? $file->episodes : $file->toEpisodes, EpisodeRenameState::Rename)->asPart($key, $index + 1);
            }
        }

        return $files;
    }

    /**
     * Versions of an episode share its item, which takes the new number with the first one that is
     * renamed. A run that ended before the second left it a name with the old number, which is the
     * one to write over.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @return array<string, EpisodeRenameFile>
     */
    private function withVersionsLeftBehind(array $files): array
    {
        $versions = [];
        foreach ($files as $path => $file) {
            if ($file->state === EpisodeRenameState::Same || $file->state === EpisodeRenameState::Rename) {
                $versions[$file->holds()][] = $path;
            }
        }
        foreach ($versions as $paths) {
            $read = count($paths) < 2 ? [] : array_combine($paths, array_map($this->parser->parse(...), $paths));
            $behind = array_filter($read, static fn(EntryNumbers $numbers, string $path): bool => $numbers->volumeNumber !== $files[$path]->season || $numbers->entryNumbers !== $files[$path]->episodes, ARRAY_FILTER_USE_BOTH);
            foreach (count($behind) < count($read) ? $behind : [] as $path => $numbers) {
                if ($numbers->volumeNumber !== null && $numbers->entryNumbers !== [] && $files[$path]->toEpisodes !== []) {
                    $files[$path] = $files[$path]->named($numbers->volumeNumber, $numbers->entryNumbers);
                }
            }
        }

        return $files;
    }

    /**
     * @param array<int, EpisodeMatch> $matches
     * @param array<string, list<string>> $places
     */
    private static function place(EpisodeRenameFile $file, array $matches, array $places): EpisodeRenameFile
    {
        $left = $file->season > 0 ? null : EpisodeRenameState::KeptSpecial;
        $now = $file->placesNow();
        $to = [];
        foreach ($file->entryIds as $index => $entryId) {
            $match = $matches[$entryId] ?? null;
            if ($match === null || $match->state === EpisodeMatchState::None || $match->providerIds === []) {
                return $file->as($left ?? EpisodeRenameState::NotHeld);
            }
            foreach ($match->providerIds as $id) {
                $at = array_map(self::plain(...), $places[$id] ?? []);
                if ($at === []) {
                    return $file->as($left ?? EpisodeRenameState::NotHeld);
                }
                // An order may list an episode twice, and the file's own number is one of them then.
                $place = in_array($now[$index], $at, true) ? $now[$index] : $at[0];
                if ($match->state === EpisodeMatchState::Review && !($place === $now[$index] && $match->joins())) {
                    return $file->as($left ?? EpisodeRenameState::Review);
                }
                if (!in_array($place, $to, true)) {
                    $to[] = $place;
                }
            }
        }
        $numbers = array_map(static fn(string $place): array => array_map(intval(...), explode(':', $place)), $to);
        $season = $numbers[0][0] ?? $file->season;
        $episodes = array_map(static fn(array $number): int => $number[1] ?? 0, $numbers);
        foreach ($numbers as $index => $number) {
            if ($number !== [$season, $episodes[0] + $index]) {
                return $file->as($left ?? EpisodeRenameState::Apart);
            }
        }
        if ($episodes === []) {
            return $file->as($left ?? EpisodeRenameState::NotHeld);
        }
        $same = $season === $file->season && $episodes === $file->episodes;

        return $file->to($season, $episodes, $same ? EpisodeRenameState::Same : EpisodeRenameState::Rename);
    }

    /** A place as `season:episode`. An absolute order is one season, as a media server plays it. */
    private static function plain(string $place): string
    {
        return str_starts_with($place, 'a') ? '1:' . substr($place, 1) : $place;
    }

    /**
     * The files to rename with their new paths.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @return array<string, EpisodeRenameFile>
     */
    private function named(array $files, string $titlePath, EpisodeOrderMembers $members, bool $seasonFolders, ?LongNameMode $longNames): array
    {
        $folders = $seasonFolders ? self::seasonFolders($files, $titlePath) : null;
        $listing = new SidecarFolderListing();
        foreach ($files as $path => $file) {
            if ($file->state === EpisodeRenameState::Rename && $file->part < 2) {
                $files[$path] = $this->renamed($file, $titlePath, $members, $folders, $longNames, $listing);
            }
        }
        foreach ($files as $path => $file) {
            $first = $file->part > 1 ? array_find($files, static fn(EpisodeRenameFile $other): bool => $other->partsOf === $file->partsOf && $other->part === 1) : null;
            if ($first !== null && $file->state === EpisodeRenameState::Rename) {
                $files[$path] = $this->namedAfter($file, $first, $longNames, $listing);
            }
        }
        // A part whose name already is the one it gets keeps it.
        foreach ($files as $path => $file) {
            if ($file->part > 0 && $file->state === EpisodeRenameState::Rename && $file->newPath === $file->path) {
                $files[$path] = $file->as(EpisodeRenameState::Same);
            }
        }

        return $files;
    }

    /**
     * A later part of an episode, named from the first part's new name with its own part ending and
     * its own extension, in the first part's folder. It keeps the first part's state where that one
     * cannot be renamed.
     */
    private function namedAfter(EpisodeRenameFile $file, EpisodeRenameFile $first, ?LongNameMode $longNames, SidecarFolderListing $listing): EpisodeRenameFile
    {
        if ($first->state !== EpisodeRenameState::Rename || $first->newPath === '') {
            return $file->as($first->state, $first->detail);
        }
        $extension = pathinfo($file->path, PATHINFO_EXTENSION);
        $stem = pathinfo($first->newPath, PATHINFO_FILENAME);
        $newPath = dirname($first->newPath) . '/' . MediaPartParser::withoutPartEnding($stem)
            . MediaPartParser::endingOfPart($file->part, MediaPartParser::partEnding($stem)) . ($extension === '' ? '' : '.' . $extension);
        $episodes = $file->toEpisodes;
        $read = $this->parser->parse($newPath);
        if ($episodes === [] || $read->volumeNumber !== $file->toSeason || $read->entryNumbers !== $episodes) {
            return $file->as(EpisodeRenameState::NoNumber);
        }
        $fitted = $this->nameFitter->fit($file->path, $newPath, true, $longNames, $listing);
        if ($fitted->isFailure()) {
            return $file->as(EpisodeRenameState::TooLong, $fitted->getMessage());
        }
        // A name cut short differs from the first part's by more than its ending, so Plex would not stack them.
        if ($fitted->getValue() !== $newPath) {
            return $file->as(EpisodeRenameState::TooLong);
        }

        return $file->to($file->toSeason, $episodes, EpisodeRenameState::Rename, $newPath);
    }

    private function renamed(EpisodeRenameFile $file, string $titlePath, EpisodeOrderMembers $members, ?SeasonFolderNames $folders, ?LongNameMode $longNames, SidecarFolderListing $listing): EpisodeRenameFile
    {
        $episodes = $file->toEpisodes;
        $from = $file->episodes;
        if ($episodes === []) {
            return $file->as(EpisodeRenameState::NoNumber);
        }
        $name = EpisodeNumberRewriter::rewrite(basename($file->path), $file->season, $from, $file->toSeason, $episodes, $members->absolute ? $episodes : []);
        if ($name === null) {
            return $file->as(EpisodeRenameState::NoNumber);
        }
        $folder = dirname($file->path);
        if ($folders !== null && $file->season !== $file->toSeason) {
            $folder = self::folderIn($folder, $titlePath, $folders->nameFor($file->toSeason));
            if ($folder === null) {
                return $file->as(EpisodeRenameState::FolderNumber);
            }
        }
        $newPath = $folder . '/' . $name;
        // The first part of an episode a person chose files for as its parts keeps its part ending or takes one.
        if ($file->part === 1) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $newPath = $folder . '/' . MediaPartParser::withoutPartEnding($stem) . MediaPartParser::endingOfPart(1, MediaPartParser::partEnding($stem)) . ($extension === '' ? '' : '.' . $extension);
        }
        // What the scan will read decides, because a notation may take its season from the folder.
        $read = $this->parser->parse($newPath);
        if ($read->volumeNumber !== $file->toSeason || $read->entryNumbers !== $episodes) {
            return $file->as(EpisodeRenameState::NoNumber);
        }
        $fitted = $this->nameFitter->fit($file->path, $newPath, true, $longNames, $listing);
        if ($fitted->isFailure()) {
            return $file->as(EpisodeRenameState::TooLong, $fitted->getMessage());
        }

        return $file->to($file->toSeason, $episodes, EpisodeRenameState::Rename, $fitted->getValue());
    }

    /**
     * The folder with its season folder named otherwise, the folder itself where the file is in no
     * season folder, or null where a folder below it is named after an episode.
     */
    private static function folderIn(string $folder, string $titlePath, string $seasonFolder): ?string
    {
        $parts = explode('/', substr(PathNormalizer::normalize($folder), strlen(PathNormalizer::normalize($titlePath))));
        $at = array_find_key(array_reverse($parts, true), static fn(string $part): bool => TitlePathResolver::isSeasonFolder($part));
        if ($at === null) {
            return $folder;
        }
        foreach (array_slice($parts, $at + 1) as $below) {
            if (preg_match('/S\d{1,4}E\d{1,4}/i', $below) === 1) {
                return null;
            }
        }
        $parts[$at] = $seasonFolder;

        return PathNormalizer::normalize($titlePath) . implode('/', $parts);
    }

    /**
     * The series' season folders, those with the most files first and then those on disk.
     *
     * @param array<string, EpisodeRenameFile> $files
     */
    private static function seasonFolders(array $files, string $titlePath): SeasonFolderNames
    {
        $counts = [];
        $length = strlen(PathNormalizer::normalize($titlePath));
        foreach ($files as $file) {
            foreach (explode('/', substr(PathNormalizer::normalize(dirname($file->path)), $length)) as $part) {
                if (TitlePathResolver::isSeasonFolder($part)) {
                    $counts[$part] = ($counts[$part] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        $onDisk = array_filter(
            @FolderListing::scan(WindowsLongPath::forPhp($titlePath)) ?: [],
            static fn(string $entry): bool => TitlePathResolver::isSeasonFolder($entry) && is_dir(WindowsLongPath::forPhp(PathNormalizer::join($titlePath, $entry))),
        );

        return SeasonFolderNames::of(array_values(array_unique([...array_map(strval(...), array_keys($counts)), ...$onDisk])));
    }

    /**
     * The files that cannot be renamed beside the others as they stand now. Files that hold the
     * same episodes today are versions of one and may share a number.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @return array<string, EpisodeRenameFile> By path, each in the state that keeps its name, empty when every rename is free.
     */
    private function clashes(array $files): array
    {
        $targets = [];
        foreach ($files as $path => $file) {
            if ($file->state === EpisodeRenameState::Rename) {
                $targets[PathNormalizer::onDiskKey($file->newPath)][] = $path;
            }
        }
        $clashes = array_fill_keys(self::sharingNumbers($files), EpisodeRenameState::Conflict);
        $leaving = [];
        $staying = [];
        $numbers = [];
        $keptBy = [];
        foreach ($files as $path => $file) {
            if ($file->state === EpisodeRenameState::Rename) {
                $leaving[PathNormalizer::onDiskKey($path)] = true;
            } elseif ($file->state->stops()) {
                $staying[PathNormalizer::onDiskKey($path)] = (string) $path;
                $numbers += array_fill_keys($file->placesNow(), (string) $path);
            }
        }
        foreach (array_keys($clashes) as $path) {
            $keptBy[$path] = array_find(array_map(static fn(string $place): string => $numbers[$place] ?? '', $files[$path]->placesAfter()), static fn(string $holder): bool => $holder !== '') ?? '';
        }
        foreach ($targets as $key => $paths) {
            foreach ($paths as $path) {
                if (isset($clashes[$path])) {
                    continue;
                }
                $taken = count($paths) > 1 || (!isset($leaving[$key]) && $this->isTaken($path, $files[$path]->newPath));
                if ($taken) {
                    $clashes[$path] = EpisodeRenameState::NameTaken;
                    $keptBy[$path] = $staying[$key] ?? '';
                }
            }
        }

        return array_map(
            static fn(string $path): EpisodeRenameFile => $files[$path]->as($clashes[$path], $keptBy[$path] ?? ''),
            array_combine(array_keys($clashes), array_map(strval(...), array_keys($clashes))),
        );
    }

    /**
     * The files to rename whose number a file of another episode would have too. A version of the same
     * episode that took the number in an earlier run, which then stopped, is no other episode's.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @return list<string>
     */
    private static function sharingNumbers(array $files): array
    {
        $holders = [];
        foreach ($files as $path => $file) {
            foreach ($file->placesAfter() as $place) {
                $holders[$place][$file->holds()][] = $path;
            }
        }
        $sharing = [];
        foreach ($holders as $byEpisode) {
            $paths = array_merge(...array_values($byEpisode));
            foreach (count($byEpisode) > 1 ? $paths : [] as $path) {
                $others = array_filter($paths, static fn(string $other): bool => $files[$other]->holds() !== $files[$path]->holds() && !$files[$other]->wentBefore($files[$path]));
                if ($files[$path]->state === EpisodeRenameState::Rename && $others !== []) {
                    $sharing[$path] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($sharing));
    }

    private function isTaken(string $path, string $newPath): bool
    {
        $target = WindowsLongPath::forPhp($newPath);

        return (file_exists($target) || is_link($target)) && !$this->fileTransfer->sameFileUnderAnotherCase($path, $newPath);
    }

    /**
     * The renames in an order in which each name is free when its turn comes, and each number too
     * where the numbers allow it, with the files each of them waits for, and the files that trade
     * names. No order frees the first name of those, so they go one after the other as one step, and
     * each of them waits for what any of them waits for.
     *
     * @param array<string, EpisodeRenameFile> $files
     * @return array{0: list<string>, 1: array<string, list<string>>, 2: list<non-empty-list<string>>}
     */
    private static function ordered(array $files): array
    {
        $open = array_filter($files, static fn(EpisodeRenameFile $file): bool => $file->state === EpisodeRenameState::Rename);
        $rings = RenameTurns::of(array_map(static fn(EpisodeRenameFile $file): string => $file->newPath, $open))->rings;
        $together = [];
        foreach ($rings as $ring) {
            $together += array_fill_keys($ring, $ring);
        }
        $byName = [];
        $byPlace = [];
        foreach ($open as $path => $file) {
            $byName[PathNormalizer::onDiskKey($path)] = $path;
            foreach ($file->placesNow() as $place) {
                $byPlace[$place][] = $path;
            }
        }
        /** @var array<string, array<string, bool>> $waits By path, the paths it waits for and whether for the name. */
        $waits = [];
        foreach ($open as $path => $file) {
            foreach ($file->placesAfter() as $place) {
                foreach ($byPlace[$place] ?? [] as $other) {
                    if ($files[$other]->holds() !== $file->holds()) {
                        $waits[$path][$other] = false;
                    }
                }
            }
            $holder = $byName[PathNormalizer::onDiskKey($file->newPath)] ?? $path;
            if ($holder !== $path) {
                $waits[$path][$holder] = true;
            }
        }
        foreach ($rings as $ring) {
            $ofAll = [];
            foreach ($ring as $path) {
                foreach (array_diff_key($waits[$path] ?? [], array_fill_keys($ring, true)) as $other => $forName) {
                    $ofAll[$other] = $forName || ($ofAll[$other] ?? false);
                }
            }
            $waits = [...$waits, ...array_fill_keys($ring, $ofAll)];
        }
        $moves = [];
        while ($open !== []) {
            $held = static fn(string $path): array => array_intersect_key($waits[$path] ?? [], $open);
            $paths = array_map(strval(...), array_keys($open));
            $next = array_find($paths, static fn(string $path): bool => $held($path) === [])
                ?? array_find($paths, static fn(string $path): bool => !in_array(true, $held($path), true))
                ?? $paths[0];
            $step = $together[$next] ?? [$next];
            array_push($moves, ...$step);
            $open = array_diff_key($open, array_fill_keys($step, true));
        }
        $turns = array_flip($moves);
        $after = [];
        foreach ($waits as $path => $others) {
            foreach (array_map(strval(...), array_keys($others)) as $other) {
                if ($turns[$other] < $turns[$path]) {
                    $after[$path][] = $other;
                }
            }
        }

        return [$moves, $after, $rings];
    }

    /**
     * The cause a series is skipped for, the first of these any file has. A file that only waits for
     * another one which keeps its number or name is no cause, see {@see EpisodeRenameFile::$detail}.
     *
     * @param non-empty-list<EpisodeRenameFile> $files
     */
    private static function firstCause(array $files): EpisodeRenameState
    {
        $states = array_map(static fn(EpisodeRenameFile $file): EpisodeRenameState => $file->state, array_filter($files, static fn(EpisodeRenameFile $file): bool => !$file->waits()));

        return array_find([
            EpisodeRenameState::NotHeld,
            EpisodeRenameState::Review,
            EpisodeRenameState::Apart,
            EpisodeRenameState::Conflict,
            EpisodeRenameState::NotInRun,
            EpisodeRenameState::NoNumber,
            EpisodeRenameState::FolderNumber,
            EpisodeRenameState::TooLong,
        ], static fn(EpisodeRenameState $state): bool => in_array($state, $states, true)) ?? EpisodeRenameState::NameTaken;
    }
}
