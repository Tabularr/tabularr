<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MetadataProvider\EpisodeText\EpisodeText;
use App\MetadataProvider\EpisodeText\LeftOut;
use App\MetadataProvider\EpisodeText\LeftOutReason;
use App\MetadataProvider\EpisodeText\SeasonText;
use App\MetadataProvider\EpisodeText\SeriesFile;
use App\MetadataProvider\EpisodeText\SeriesKey;
use App\MetadataProvider\EpisodeText\SeriesText;
use App\MetadataProvider\EpisodeText\SeriesTexts;
use App\Web\Http\Request;

/**
 * Answers Plex's metadata provider API from the app's own data, in the numbers of the files, with
 * what Tabularr shows for each field as {@see SeriesTexts} hands it on.
 *
 * A show or a movie is found by the file name Plex sends, or by a key the app gave for it, and by
 * nothing else, so a title, an id, or a guess finds none. Every order Plex names is answered as the
 * one order there is. What the app is not sure of is left out of the answer, and so is TheTVDB's text
 * that the user's own key did not fetch, which `$note` counts for the Recent Requests list.
 */
final class PlexProviderAnswers
{
    private const int TYPE_MOVIE = 1;
    private const int TYPE_SHOW = 2;
    private const int TYPE_SEASON = 3;
    private const int TYPE_EPISODE = 4;

    /** The longest file name read. */
    private const int FILENAME_LENGTH = 4096;

    /** The most children one page of a list holds. */
    private const int PAGE = 500;

    /** How many seasons the answer of every episode of a series reads at once. */
    private const int SEASONS_PER_READ = 16;

    public function __construct(
        private readonly SeriesTexts $texts,
        private readonly PlexProviderActivity $activity,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The document for this request, or null for a path the provider does not have. What was asked
     * and what was answered go into `$note`, for the Recent Requests list.
     *
     * @return array<string, mixed>|null
     */
    public function answer(Request $request, PlexProviderKey $key, ProviderRequest $note): ?array
    {
        $path = $request->secretPath()->rest ?? '';
        // The address with /movies after it is the provider of movies, which Plex knows apart.
        $movies = $path === ProviderAddress::MOVIES_PATH || str_starts_with($path, ProviderAddress::MOVIES_PATH . '/');
        $path = $movies ? (substr($path, strlen(ProviderAddress::MOVIES_PATH)) ?: '/') : $path;
        $documents = new PlexProviderDocuments($key, $movies);
        $deadline = $this->clock->now() + SettingsRegistry::PLEX_PROVIDER_ANSWER_SECONDS;
        if ($path === '/library/metadata/matches') {
            return $request->isMethod('POST') ? $this->match($request, $documents, $movies, $deadline, $note) : null;
        }
        if (!$request->isMethod('GET')) {
            return null;
        }
        if ($path === '/') {
            $note->kind = ProviderRequest::KIND_PROVIDER;
            $note->answered(1, ProviderRequestOutcome::NotFound);

            return $documents->provider($movies ? ProviderAddress::MOVIES_TITLE : ProviderAddress::SHOWS_TITLE);
        }
        if (preg_match('~\A/library/metadata/([a-z0-9-]{1,80})(?:/(children|grandchildren|images|extras))?\z~', $path, $parts) !== 1) {
            return null;
        }
        $note->kind = match ($parts[2] ?? '') {
            ''            => ProviderRequest::KIND_ITEM,
            'images'      => ProviderRequest::KIND_IMAGES,
            'extras'      => ProviderRequest::KIND_EXTRAS,
            'children'    => ProviderRequest::KIND_CHILDREN,
            default       => ProviderRequest::KIND_GRANDCHILDREN,
        };
        $item = PlexProviderItemKey::parse($parts[1]);
        $note->askedBy($item === null ? $parts[1] : $item->id());
        $title = $item === null ? null : $this->titleOf($item, $key);
        if ($item === null || $title === null) {
            return $documents->container([]);
        }
        if ($item->isMovie() !== $movies) {
            // A movie's key asked of the provider of TV shows, or a show's of the provider of movies.
            return $documents->container([]);
        }
        [$note->titleId, $note->season, $note->episode] = [$item->titleId, $item->season, $item->episode];
        if ($note->kind === ProviderRequest::KIND_IMAGES) {
            $images = $item->isMovie() ? [] : $this->imagesOf($item, $title, $deadline);
            $note->answered(count($images), $images === [] ? ProviderRequestOutcome::NothingToAdd : ProviderRequestOutcome::Answered);

            return $documents->images($images);
        }
        if ($note->kind === ProviderRequest::KIND_EXTRAS) {
            $note->answered(0, ProviderRequestOutcome::NothingToAdd);

            return $documents->container([]);
        }
        if ($item->isMovie()) {
            $found = $note->kind === ProviderRequest::KIND_ITEM ? $this->movieOf($title, $documents, $note) : [];
            $note->kind = $note->kind === ProviderRequest::KIND_ITEM ? ProviderRequest::KIND_MOVIE : $note->kind;
            $note->answered(count($found), self::nothingBecause($note));

            return $documents->container($found);
        }
        if ($note->kind === ProviderRequest::KIND_ITEM) {
            $found = $this->itemOf($item, $title, $documents, $request->getBoolQuery('includeChildren'), $deadline, $note);
            $note->answered(count($found), self::nothingBecause($note));

            return $documents->container($found);
        }

        $grandchildren = $note->kind === ProviderRequest::KIND_GRANDCHILDREN;
        $children = $this->childrenOf($item, $grandchildren, $title, $documents, $deadline, $note);
        // The children of a season and the grandchildren of a show are episodes, every one of them made
        // before the page is cut from them, so the page costs what they all do.
        $note->episodes = $grandchildren || $item->season !== null ? count($children) : 0;

        return $this->page($request, $documents, $children, $note);
    }

    /** Why a title that is known was answered with nothing. */
    private static function nothingBecause(ProviderRequest $note): ProviderRequestOutcome
    {
        return $note->leftOutOwnKey > 0 ? ProviderRequestOutcome::OwnKeyNeeded : ProviderRequestOutcome::NotSure;
    }

    /** @return array<string, mixed> */
    private function match(Request $request, PlexProviderDocuments $documents, bool $movies, float $deadline, ProviderRequest $note): array
    {
        $type = Cast::toInt($request->getBodyParam('type'));
        $note->kind = match ($type) {
            self::TYPE_MOVIE   => ProviderRequest::KIND_MATCH_MOVIE,
            self::TYPE_SHOW    => ProviderRequest::KIND_MATCH_SHOW,
            self::TYPE_SEASON  => ProviderRequest::KIND_MATCH_SEASON,
            self::TYPE_EPISODE => ProviderRequest::KIND_MATCH_EPISODE,
            default            => ProviderRequest::KIND_OTHER,
        };
        $note->named($request->getBodyParam('title'));
        $note->askedBy($request->getBodyParam('guid'));
        $filename = $request->getBodyParam('filename');
        if ($note->kind === ProviderRequest::KIND_OTHER || ($type === self::TYPE_MOVIE) !== $movies || !is_string($filename) || $filename === '' || strlen($filename) > self::FILENAME_LENGTH) {
            return $documents->container([]);
        }
        $found = $type === self::TYPE_MOVIE ? $this->texts->movieOfFile($filename) : $this->texts->seriesOfFile($filename);
        $file = self::found($found->log($this->resultHandler, __METHOD__));
        if (!$file instanceof SeriesFile) {
            return $documents->container([]);
        }
        $season = Cast::toIntOrNull($request->getBodyParam('index'));
        $note->titleId = $file->series->titleId;
        [$note->season, $note->episode] = match ($type) {
            self::TYPE_SEASON  => [$season, null],
            self::TYPE_EPISODE => [$file->episodes[0]['season'] ?? null, $file->episodes[0]['number'] ?? null],
            default            => [null, null],
        };
        $note->fileEpisodes = $type === self::TYPE_EPISODE ? array_map(static fn(array $place): array => [$place['season'], $place['number']], $file->episodes) : [];
        $title = $this->text($file->series, $type === self::TYPE_MOVIE);
        if ($title === null) {
            $note->answered(0, ProviderRequestOutcome::NotSure);

            return $documents->container([]);
        }
        $children = Cast::toBool($request->getBodyParam('includeChildren'));
        $matched = match ($type) {
            self::TYPE_MOVIE   => $this->movieOf($title, $documents, $note),
            self::TYPE_SHOW    => $this->showOf($title, $documents, $children, $note),
            self::TYPE_SEASON  => $season === null ? [] : $this->seasonOf($title, $season, $documents, $children, $deadline, $note),
            self::TYPE_EPISODE => $this->episodesOf($title, $file, $documents, $deadline, $note),
            default            => [],
        };
        $note->answered(count($matched), self::nothingBecause($note));
        $note->episodes += $type === self::TYPE_EPISODE ? count($matched) : 0;

        return $documents->container($matched);
    }

    /**
     * A movie, or nothing when no field of it is handed on.
     *
     * @return list<array<string, mixed>>
     */
    private function movieOf(SeriesText $movie, PlexProviderDocuments $documents, ProviderRequest $note): array
    {
        self::count($note, $movie->leftOut);

        return $movie->hasText() ? [$documents->movie($movie)] : [];
    }

    /**
     * A show, with its seasons when Plex asks for them.
     *
     * @return list<array<string, mixed>>
     */
    private function showOf(SeriesText $series, PlexProviderDocuments $documents, bool $children, ProviderRequest $note): array
    {
        self::count($note, $series->leftOut);
        foreach ($children ? $series->seasons : [] as $season) {
            self::count($note, $season->leftOut);
        }

        return $series->hasText() || ($children && $series->seasons !== []) ? [$documents->show($series, $children)] : [];
    }

    /** @return list<array<string, mixed>> */
    private function itemOf(PlexProviderItemKey $item, SeriesText $series, PlexProviderDocuments $documents, bool $children, float $deadline, ProviderRequest $note): array
    {
        if ($item->season === null) {
            return $this->showOf($series, $documents, $children, $note);
        }
        if ($item->episode === null) {
            return $this->seasonOf($series, $item->season, $documents, $children, $deadline, $note);
        }
        $episode = array_find($this->episodes($series->key, $item->season, $deadline), static fn(EpisodeText $episode): bool => $episode->number === $item->episode);
        if ($episode === null) {
            return [];
        }
        self::count($note, $episode->leftOut);

        return $episode->hasText() ? [$documents->episode($series, $episode)] : [];
    }

    /**
     * The pictures of an item: an episode's still, and nothing for a show or a season.
     *
     * @return list<array{type: string, url: string, alt: string}>
     */
    private function imagesOf(PlexProviderItemKey $item, SeriesText $series, float $deadline): array
    {
        if ($item->season === null || $item->episode === null) {
            return [];
        }
        $episode = array_find($this->episodes($series->key, $item->season, $deadline), static fn(EpisodeText $episode): bool => $episode->number === $item->episode);

        return $episode === null ? [] : PlexProviderDocuments::stillOf($episode);
    }

    /** @return list<array<string, mixed>> */
    private function childrenOf(PlexProviderItemKey $item, bool $grandchildren, SeriesText $series, PlexProviderDocuments $documents, float $deadline, ProviderRequest $note): array
    {
        if ($item->episode !== null || ($grandchildren && $item->season !== null)) {
            return [];
        }
        $ofEpisode = static fn(EpisodeText $episode): array => $documents->episode($series, $episode);
        if ($item->season !== null) {
            return array_map($ofEpisode, $this->answered($this->episodes($series->key, $item->season, $deadline), $note));
        }
        if (!$grandchildren) {
            foreach ($series->seasons as $season) {
                self::count($note, $season->leftOut);
            }

            return array_map(static fn(SeasonText $season): array => $documents->season($series, $season, null), $series->seasons);
        }
        $found = [];
        foreach (array_chunk(array_map(static fn(SeasonText $season): int => $season->number, $series->seasons), self::SEASONS_PER_READ) as $numbers) {
            foreach ($this->seasonsOf($series->key, $numbers, $deadline) as $episodes) {
                $found = [...$found, ...array_map($ofEpisode, $this->answered($episodes, $note))];
                if (count($found) > SettingsRegistry::PLEX_PROVIDER_EPISODES_PER_ANSWER) {
                    break 2;
                }
            }
        }

        return $found;
    }

    /**
     * The episodes of which anything is handed on, with what was left out of each counted in `$note`.
     *
     * @param list<EpisodeText> $episodes
     * @return list<EpisodeText>
     */
    private function answered(array $episodes, ProviderRequest $note): array
    {
        $found = [];
        foreach ($episodes as $episode) {
            self::count($note, $episode->leftOut);
            if ($episode->hasText()) {
                $found[] = $episode;
            }
        }

        return $found;
    }

    /**
     * A season as a match or an item, or nothing when no episode of it is answered. Its episodes,
     * when they are part of the answer, are counted in `$note` for the rate.
     *
     * @return list<array<string, mixed>>
     */
    private function seasonOf(SeriesText $series, int $season, PlexProviderDocuments $documents, bool $children, float $deadline, ProviderRequest $note): array
    {
        $episodes = $this->episodes($series->key, $season, $deadline);
        if (!array_any($episodes, static fn(EpisodeText $episode): bool => $episode->hasText())) {
            // Nothing is answered, and what was left out says why.
            foreach ($episodes as $episode) {
                self::count($note, $episode->leftOut);
            }

            return [];
        }
        $this->activity->countSeason();
        self::count($note, $series->season($season)->leftOut);
        $answered = $children ? $this->answered($episodes, $note) : null;
        $note->episodes += count($answered ?? []);

        return [$documents->season($series, $series->season($season), $answered)];
    }

    /**
     * The episodes of one file, which Plex asks for when the file name holds a date and no number.
     *
     * @return list<array<string, mixed>>
     */
    private function episodesOf(SeriesText $series, SeriesFile $file, PlexProviderDocuments $documents, float $deadline, ProviderRequest $note): array
    {
        $found = [];
        foreach ($file->episodes as $place) {
            $of = array_values(array_filter($this->episodes($series->key, $place['season'], $deadline), static fn(EpisodeText $episode): bool => $episode->number === $place['number']));
            $found = [...$found, ...array_map(static fn(EpisodeText $episode): array => $documents->episode($series, $episode), $this->answered($of, $note))];
        }

        return $found;
    }

    /**
     * A season's episodes, or none once the answer took its time. Plex keeps what it has of an
     * episode an answer leaves out.
     *
     * @return list<EpisodeText>
     */
    private function episodes(SeriesKey $series, int $season, float $deadline): array
    {
        return $this->seasonsOf($series, [$season], $deadline)[$season] ?? [];
    }

    /**
     * The episodes of these seasons by season number, or none once the answer took its time.
     *
     * @param list<int> $seasons
     * @return array<int, list<EpisodeText>>
     */
    private function seasonsOf(SeriesKey $series, array $seasons, float $deadline): array
    {
        if ($this->clock->now() > $deadline) {
            return [];
        }
        $read = $this->texts->seasons($series, $seasons)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() ? $read->getValue() : [];
    }

    /** The show or the movie a key was made for, or null when the app did not make it. */
    private function titleOf(PlexProviderItemKey $item, PlexProviderKey $key): ?SeriesText
    {
        $read = $item->isMovie() ? $this->texts->movie($item->titleId) : $this->texts->series($item->titleId);
        $title = self::found($read->log($this->resultHandler, __METHOD__));

        return $title instanceof SeriesKey && $item->isOf($title, $key) ? $this->text($title, $item->isMovie()) : null;
    }

    private function text(SeriesKey $title, bool $movie): ?SeriesText
    {
        $text = self::found($this->texts->text($title, $movie)->log($this->resultHandler, __METHOD__));

        return $text instanceof SeriesText ? $text : null;
    }

    /**
     * Counts the fields left out of an item Plex asked about, by why.
     *
     * @param list<LeftOut> $leftOut
     */
    private static function count(ProviderRequest $note, array $leftOut): void
    {
        $note->leftOutOwnKey += LeftOut::count($leftOut, LeftOutReason::OwnKey);
    }

    /** @param Result<object|null> $result */
    private static function found(Result $result): ?object
    {
        return $result->isSuccess() ? $result->getValue() : null;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function page(Request $request, PlexProviderDocuments $documents, array $items, ProviderRequest $note): array
    {
        $start = max(0, self::paging($request, 'X-Plex-Container-Start', 0));
        $size = min(self::PAGE, max(0, self::paging($request, 'X-Plex-Container-Size', self::PAGE)));
        $shown = array_slice($items, $start, $size);
        $note->answered(count($shown), self::nothingBecause($note));

        return $documents->container($shown, $start, count($items));
    }

    private static function paging(Request $request, string $name, int $default): int
    {
        return Cast::toInt($request->getQueryParam($name) ?? $request->getHeader($name), $default);
    }
}
