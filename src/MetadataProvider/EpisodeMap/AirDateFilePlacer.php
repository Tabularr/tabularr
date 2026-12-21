<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\RenumberedItems;
use App\Library\Scanner\AirDateName;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\Scanner\MediaKindEntryParsers;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\Nfo\Storage\VideoNfoRejoin;

/**
 * Puts a file named by its air date, in a series no media manager manages, on the episode of that date.
 *
 * A scan places a file by the season and episode number in its name, so a daily series' file named
 * `Show - 2024-03-06 - Title.mkv` stands on no episode, and Sonarr puts such a file on its episode for
 * a series it manages, {@see \App\MediaManager\SonarrFilePlacer}. For any other series the episode is the
 * one the metadata provider lists on that date in the order Tabularr numbers the series by, TMDB's or
 * TheTVDB's, whatever order that is, so the file takes that episode's season and number, and its
 * absolute number in an absolute order.
 *
 * Where two or more episodes share the date, the episode title after the date chooses when it names one
 * of them alone. Otherwise the file stands on the first of them that holds no video yet, and the episode
 * map makes its match a review, {@see EpisodeMatchRun::dateOfName()}, so a person chooses the episode in
 * Choose Episodes. A date the order lists no episode on leaves the file where it is.
 *
 * {@see EpisodeMapBuilder} calls it for the series it rebuilds, before it reads their files, so every
 * scan and fetch that changes a series places its files, and Rebuild Episode Matches places those of
 * every series after an update. It asks no service. What belongs to the file goes along, as with any
 * file that moves to another episode: its side files, and what the NFO file beside it says. See
 * docs/METADATA_PROVIDERS.md "A file named by its air date".
 */
class AirDateFilePlacer
{
    public function __construct(
        private readonly AirDateFileRepository $repository,
        private readonly MediaKindEntryParsers $names,
        private readonly RenumberedItems $items,
        private readonly CompanionItemReclaimer $companions,
        private readonly VideoNfoRejoin $nfo,
        private readonly MetadataProviderTitlesRegistry $providers,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Places the files named by an air date of these series.
     *
     * @param list<int> $titleIds
     * @return Result<int> The files it placed.
     */
    public function place(array $titleIds): Result
    {
        $tmdb = $this->serviceOf(ExternalIdScheme::Tmdb);
        $tvdb = $this->serviceOf(ExternalIdScheme::Tvdb);
        if ($titleIds === [] || ($tmdb === '' && $tvdb === '')) {
            return Result::successWithInt(0, 'No provider numbers a series.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $read = $this->repository->filesOnNoEpisode($titleIds);
        if ($read->isFailure()) {
            return $read;
        }
        $placed = 0;
        foreach ($read->getValue() as $titleId => $title) {
            $dated = [];
            foreach ($title['files'] as $fileId => $path) {
                $date = AirDateName::of(basename($path));
                if ($date !== '' && $this->names->parse(MediaKind::Series, $path, true)->entryNumbers === []) {
                    $dated[$fileId] = [$date, basename($path)];
                }
            }
            if ($dated === []) {
                continue;
            }
            $done = $this->placeOfTitle($titleId, $title['folder'], $dated, $tmdb, $tvdb);
            if ($done->isFailure()) {
                return $done;
            }
            $placed += $done->getValue();
        }

        return Result::successWithInt($placed, 'Files named by an air date placed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param non-empty-array<int, array{string, string}> $dated The date and the file name of each file, by file.
     * @return Result<int>
     */
    private function placeOfTitle(int $titleId, string $folder, array $dated, string $tmdb, string $tvdb): Result
    {
        $read = $this->repository->episodesOn($titleId, $tmdb, $tvdb, array_values(array_unique(array_column($dated, 0))));
        if ($read->isFailure()) {
            return $read;
        }
        ['absolute' => $absolute, 'episodes' => $byDate] = $read->getValue();
        /** @var array<string, true> $taken The episodes a file of this run took, as `season:number`. */
        $taken = [];
        $moved = [];
        foreach ($dated as $fileId => [$date, $name]) {
            $episode = $this->episodeOf($titleId, $byDate[$date] ?? [], $name, $taken);
            if ($episode instanceof Result) {
                return $episode;
            }
            if ($episode === null) {
                continue;
            }
            $taken[$episode->seasonNumber . ':' . $episode->episodeNumber] = true;
            $put = $this->items->place($fileId, $episode->seasonNumber, [$episode->episodeNumber], $absolute && $episode->absoluteNumber !== null ? [$episode->absoluteNumber] : []);
            if ($put->isFailure()) {
                return $put;
            }
            $moved[] = $fileId;
        }
        if ($moved === []) {
            return Result::successWithInt(0, 'No date names an episode.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ([$this->companions->reclaim([$folder]), $this->nfo->rejoin($folder, $moved)] as $step) {
            if ($step->isFailure()) {
                return $step;
            }
        }
        $this->logger->info(sprintf(
            'Put %s of %s on the episode its air date names.',
            CountFormatter::withNoun(count($moved), 'file', 'files'),
            LogText::name(basename($folder)),
        ), LogCategory::forClass(self::class));

        return Result::successWithInt(count($moved), 'Files placed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The episode of the date a file stands on: the one episode of the date, or of several the one the
     * title after the date names alone, else the first that holds no video and that no other file of
     * this run took, else the first. Null where the order lists no episode on the date.
     *
     * @param list<MetadataProviderEpisode> $episodes
     * @param array<string, true> $taken
     * @return MetadataProviderEpisode|Result<never>|null
     */
    private function episodeOf(int $titleId, array $episodes, string $name, array $taken): MetadataProviderEpisode|Result|null
    {
        if (count($episodes) < 2) {
            return $episodes[0] ?? null;
        }
        $title = EpisodeMatchRun::titleText($name);
        $named = $title === '' ? [] : array_values(array_filter($episodes, static fn(MetadataProviderEpisode $episode): bool => EpisodeMatchRun::sameEpisodeName($title, $episode->name)));
        if (count($named) === 1) {
            return $named[0];
        }
        $free = [];
        foreach ($episodes as $episode) {
            $held = $this->repository->numbersHoldingAVideo($titleId, $episode->seasonNumber, [$episode->episodeNumber]);
            if ($held->isFailure()) {
                return $held;
            }
            if ($held->getValue() === [] && !isset($taken[$episode->seasonNumber . ':' . $episode->episodeNumber])) {
                $free[] = $episode;
            }
        }

        return $free[0] ?? $episodes[0];
    }

    /** The connection type of the installed provider whose ids follow `$scheme`, or ''. */
    private function serviceOf(ExternalIdScheme $scheme): string
    {
        return array_find($this->providers->types(), fn(string $type): bool => $this->providers->forType($type)?->idScheme() === $scheme) ?? '';
    }
}
