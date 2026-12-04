<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\PickedRow;
use App\Library\Merge\PickedTitle;
use App\Library\Merge\PickScope;
use App\MetadataProvider\MetadataProviderArtworkRegistry;

/**
 * The text of a show, its seasons, and its episodes, or of a movie, that Tabularr hands to another
 * program, under the numbers the files have: what Tabularr shows for each field, from whichever
 * source won it, a media manager, an NFO file, a media server, or a metadata provider.
 *
 * Each value and the source that won it come from the merge's own code run read-only, through
 * {@see MetadataMergeService::pickMany()} with the title's own metadata choices, so the answer is
 * what the Media page and the detail panel show. {@see HandOnRule} then keeps out TheTVDB's text that
 * the user's own TheTVDB key did not fetch, a provider's text of a match Tabularr is not sure of, and
 * a value whose source is not known, and names each field it kept out and why. It never puts another
 * source's different value in such a field's place.
 *
 * An episode's directors and writers, and its still, are not fields of the merge. They come from the
 * first metadata provider in the title's order that names any and whose text may be handed on, and a
 * still only from a provider whose descriptor sets `stillsHandedOn`, which TMDB does and TheTVDB does
 * not. Within a provider they come from every connection that is on and holds the episode, the lowest
 * first, because the connection the title's row comes from may hold no episodes. A still is the public
 * address of the picture on the provider's own image host.
 */
final class SeriesTexts
{
    /** The longest summary handed on, in characters. */
    private const int SUMMARY_LENGTH = 2000;

    /**
     * The most directors, and the most writers, handed on for one episode. A season of 2,000
     * episodes then adds at most about 2 MB to an answer that may hold 8.
     */
    private const int CREW_PER_EPISODE = 20;

    /** The fields of a show or a movie that are handed on, by the merge's name, with the name the Media page gives each. */
    public const array TITLE_FIELDS = [
        'title'          => 'Title',
        'original_title' => 'Original Title',
        'release_date'   => 'Release Date',
        'release_year'   => 'Release Year',
        'summary_id'     => 'Summary',
        'tagline'        => 'Tagline',
        'certification'  => 'Certification',
        'genres_json'    => 'Genres',
        'studio'         => 'Studio',
        'countries_json' => 'Countries',
        'collection'     => 'Collection',
        'duration'       => 'Duration',
    ];

    /** The roles of a title's credits that are handed on, which are those Plex lists, with the name the Media page gives each. */
    public const array CREDIT_ROLES = [
        'actor'    => 'Actors',
        'director' => 'Directors',
        'writer'   => 'Writers',
        'producer' => 'Producers',
    ];

    /** The fields of a season that are handed on, as {@see TITLE_FIELDS} names a title's. */
    public const array SEASON_FIELDS = [
        'name'       => 'Season Name',
        'summary_id' => 'Season Summary',
    ];

    /** The fields of an episode that are handed on, as {@see TITLE_FIELDS} names a title's. */
    public const array EPISODE_FIELDS = [
        'name'         => 'Episode Name',
        'release_date' => 'Episode Release Date',
        'summary_id'   => 'Episode Summary',
    ];

    public function __construct(
        private readonly SeriesTextRepository $repository,
        private readonly ConnectionRegistry $connections,
        private readonly TitleSourceOrder $order,
        private readonly ResultHandler $resultHandler,
        private readonly MetadataProviderArtworkRegistry $artwork,
        private readonly MetadataMergeService $merge,
    ) {}

    /**
     * The one show that holds this file, or null when none does or several shows do. A show in two
     * libraries, a path each, is one show when its ids say so.
     *
     * @return Result<?SeriesFile>
     */
    public function seriesOfFile(string $path): Result
    {
        return $this->titleOfFile($path, MediaKind::Series);
    }

    /**
     * The one movie that holds this file, or null when none does or several movies do, as
     * {@see seriesOfFile()} finds a show.
     *
     * @return Result<?SeriesFile>
     */
    public function movieOfFile(string $path): Result
    {
        return $this->titleOfFile($path, MediaKind::Movie);
    }

    /** @return Result<?SeriesFile> */
    private function titleOfFile(string $path, MediaKind $kind): Result
    {
        $read = $this->repository->seriesOfFile($path, $kind);
        if ($read->isFailure()) {
            return $read;
        }
        $found = $read->getValue();
        $first = $found[0] ?? null;
        $one = $first !== null && array_all($found, static fn(SeriesFile $file): bool => $file->series->isTheShowOf($first->series));

        return Result::successWithNullableObject($one ? $first : null, SeriesFile::class, '', LogLevel::Debug);
    }

    /** @return Result<?SeriesKey> */
    public function series(int $titleId): Result
    {
        return $this->repository->series($titleId);
    }

    /** @return Result<?SeriesKey> */
    public function movie(int $titleId): Result
    {
        return $this->repository->series($titleId, MediaKind::Movie);
    }

    /**
     * What is handed on of a show and its seasons, or of a movie, or null when the title is gone.
     *
     * @return Result<?SeriesText>
     */
    public function text(SeriesKey $key, bool $movie = false): Result
    {
        $read = $this->read([$key->titleId], $movie ? PickScope::titlesOnly() : PickScope::seasonsOnly());
        if ($read->isFailure()) {
            return $read;
        }
        [$picked, $rules, , $credits] = $read->getValue();
        $title = $picked[$key->titleId] ?? null;
        $rule = $rules[$key->titleId] ?? null;
        if ($title === null || $rule === null) {
            return Result::successWithNullableObject(null, SeriesText::class, 'No such title.', LogLevel::Debug);
        }
        $seasons = [];
        $volumes = $title->volumes;
        ksort($volumes);
        foreach (array_slice($volumes, 0, SettingsRegistry::PLEX_PROVIDER_SEASONS_PER_ANSWER, true) as $number => $volume) {
            $seasons[] = self::seasonText($rule, $number, $volume);
        }

        return Result::successWithNullableObject(self::titleText($key, $rule, $title, $seasons, $movie, $credits[$key->titleId] ?? []), SeriesText::class, '', LogLevel::Debug);
    }

    /**
     * Every episode Tabularr has of a season, by number, with what is handed on of each. An episode
     * of which nothing is handed on is in the list too, so its fields count as left out.
     *
     * @return Result<list<EpisodeText>>
     */
    public function season(SeriesKey $key, int $season): Result
    {
        $read = $this->seasons($key, [$season]);

        return $read->isFailure() ? $read : Result::successWithArray($read->getValue()[$season] ?? [], '', LogLevel::Debug);
    }

    /**
     * The episodes of these seasons as {@see season()} gives one, by season number, in one read
     * however many seasons there are, because the answer of every episode of a series of fifty
     * seasons would otherwise read the series fifty times.
     *
     * @param list<int> $seasons
     * @return Result<array<int, list<EpisodeText>>>
     */
    public function seasons(SeriesKey $key, array $seasons): Result
    {
        $texts = array_fill_keys($seasons, []);
        if ($seasons === []) {
            return Result::successWithArray([], 'No season was asked for.', LogLevel::Debug);
        }
        $read = $this->read([$key->titleId], PickScope::seasons($seasons), withCredits: false);
        if ($read->isFailure()) {
            return $read;
        }
        [$picked, $rules, $states] = $read->getValue();
        $title = $picked[$key->titleId] ?? null;
        $rule = $rules[$key->titleId] ?? null;
        if ($title === null || $rule === null) {
            return Result::successWithArray($texts, 'No such title.', LogLevel::Debug);
        }
        $crew = $this->crewAndStills($key->titleId, $seasons);
        if ($crew->isFailure()) {
            return $crew;
        }
        $bySeason = [];
        foreach ($title->entries as $entryId => $entry) {
            if ($entry->season !== null && $entry->number !== null && array_key_exists($entry->season, $texts)) {
                $bySeason[$entry->season][$entryId] = $entry;
            }
        }
        foreach ($bySeason as $season => $entries) {
            uasort($entries, static fn(PickedRow $a, PickedRow $b): int => $a->number <=> $b->number);
            foreach (array_slice($entries, 0, SettingsRegistry::PLEX_PROVIDER_EPISODES_PER_ANSWER, true) as $entryId => $entry) {
                $texts[$season][] = self::episodeText($rule, $entry, $states[$entryId] ?? [], $crew->getValue()[$season][(int) $entry->number] ?? null);
            }
        }

        return Result::successWithArray($texts, '', LogLevel::Debug);
    }

    /**
     * The fields Tabularr shows and does not hand on, for the titles on a page of the Media page and
     * for these episodes of them, in the same few reads however many there are.
     *
     * @param list<int> $titleIds
     * @param list<int> $entryIds
     * @return Result<array{titles: array<int, list<LeftOut>>, seasons: array<int, array<int, list<LeftOut>>>, entries: array<int, list<LeftOut>>}>
     */
    public function leftOutOf(array $titleIds, array $entryIds): Result
    {
        $read = $this->read($titleIds, PickScope::entries($entryIds));
        if ($read->isFailure()) {
            return $read;
        }
        [$picked, $rules, $states, $credits] = $read->getValue();
        $left = ['titles' => [], 'seasons' => [], 'entries' => []];
        foreach ($picked as $titleId => $title) {
            $rule = $rules[$titleId];
            $movie = $title->kind === MediaKind::Movie->titleKind();
            $left['titles'][$titleId] = self::titleText(new SeriesKey($titleId, '', null, null), $rule, $title, [], $movie, $credits[$titleId] ?? [])->leftOut;
            foreach ($title->volumes as $number => $volume) {
                $left['seasons'][$titleId][$number] = self::seasonText($rule, $number, $volume)->leftOut;
            }
            foreach ($title->entries as $entryId => $entry) {
                $left['entries'][$entryId] = self::episodeText($rule, $entry, $states[$entryId] ?? [], null)->leftOut;
            }
        }

        return Result::successWithArray($left, 'Fields left out read.', LogLevel::Debug);
    }

    /**
     * The merge's picks of these titles of a show or a movie, the rule for each, and the episodes'
     * match states, in a fixed number of reads.
     *
     * The credits are read only where the scope holds the titles' own fields, because only a title's
     * text hands them on.
     *
     * @param list<int> $titleIds
     * @return Result<array{0: array<int, PickedTitle>, 1: array<int, HandOnRule>, 2: array<int, array<string, string>>, 3: array<int, list<array{name: string, role: string, character: ?string, source: string, echo: bool}>>}>
     */
    private function read(array $titleIds, PickScope $scope, bool $withCredits = true): Result
    {
        $picked = $this->merge->pickMany($titleIds, [], $scope)->log($this->resultHandler, __METHOD__);
        if ($picked->isFailure()) {
            return $picked;
        }
        $titles = array_filter($picked->getValue(), static fn(PickedTitle $title): bool => in_array($title->kind, [MediaKind::Series->titleKind(), MediaKind::Movie->titleKind()], true));
        $facts = $this->repository->providerFacts(array_keys($titles));
        if ($facts->isFailure()) {
            return $facts;
        }
        $entryIds = [];
        $summaries = [];
        foreach ($titles as $title) {
            foreach ([$title->title, ...$title->volumes, ...$title->entries] as $row) {
                foreach ($row->holdersOf('summary_id') as $holder) {
                    $summaries[] = is_numeric($holder['value']) ? (int) $holder['value'] : 0;
                }
            }
            $entryIds = [...$entryIds, ...array_keys($title->entries)];
        }
        $states = $this->repository->entryStates($entryIds);
        $texts = $states->isFailure() ? $states : $this->repository->texts($summaries);
        if ($texts->isFailure()) {
            return $texts;
        }
        $ownKeys = [];
        foreach ($this->connections->getEnabledConnections() as $connection) {
            $ownKeys[$connection->id] = $connection->hasUsableApiKey();
        }
        $rules = [];
        foreach (array_keys($titles) as $titleId) {
            $rules[$titleId] = new HandOnRule($ownKeys, $facts->getValue()[$titleId] ?? [], $texts->getValue());
        }
        $credits = $withCredits ? $this->repository->credits(array_keys($titles)) : Result::successWithArray([], 'No credits asked for.', LogLevel::Debug);
        if ($credits->isFailure()) {
            return $credits;
        }

        return Result::successWithArray([$titles, $rules, $states->getValue(), $credits->getValue()], '', LogLevel::Debug);
    }

    /**
     * @param list<SeasonText> $seasons
     * @param list<array{name: string, role: string, character: ?string, source: string, echo: bool}> $credits
     */
    private static function titleText(SeriesKey $key, HandOnRule $rule, PickedTitle $title, array $seasons, bool $movie, array $credits): SeriesText
    {
        $leftOut = [];
        $handed = [];
        foreach (self::TITLE_FIELDS as $field => $name) {
            $handed[$field] = $rule->ofTitle($title->title, $field);
            if ($handed[$field]->leftOut !== null) {
                $leftOut[] = new LeftOut($name, $handed[$field]->leftOut);
            }
        }
        $handedCredits = [];
        $creditsLeftOut = [];
        foreach ($credits as $credit) {
            $reason = $rule->ofCredits($credit['source'], $credit['echo']);
            if ($reason === null) {
                $handedCredits[] = ['name' => $credit['name'], 'role' => $credit['role'], 'character' => $credit['character']];
            } else {
                $creditsLeftOut[$credit['role']] ??= new LeftOut(self::CREDIT_ROLES[$credit['role']] ?? $credit['role'], $reason);
            }
        }
        $leftOut = [...$leftOut, ...array_values($creditsLeftOut)];
        $name = $handed['title']->text();
        $original = $handed['original_title']->text();
        $duration = $handed['duration']->value;
        $shown = $title->title->text('title');
        $year = $handed['release_year']->text();

        return new SeriesText(
            $key,
            $name,
            $handed['release_date']->text(),
            $year !== null && ctype_digit($year) ? (int) $year : null,
            self::shortened($handed['summary_id']->text()),
            $seasons,
            $handed['tagline']->text(),
            $original !== null && mb_strtolower($original) !== mb_strtolower($shown) ? $original : null,
            $handed['certification']->text(),
            HandOnRule::names($handed['genres_json']->value),
            $handed['studio']->text(),
            $leftOut,
            $movie,
            HandOnRule::names($handed['countries_json']->value),
            $handed['collection']->text(),
            is_numeric($duration) && (float) $duration > 0 ? (int) round((float) $duration) : null,
            $handedCredits,
        );
    }

    private static function seasonText(HandOnRule $rule, int $number, PickedRow $volume): SeasonText
    {
        $leftOut = [];
        $handed = [];
        foreach (self::SEASON_FIELDS as $field => $name) {
            $handed[$field] = $rule->ofSeason($volume, $field);
            if ($handed[$field]->leftOut !== null) {
                $leftOut[] = new LeftOut($name, $handed[$field]->leftOut);
            }
        }
        $seasonName = $handed['name']->text();

        return new SeasonText(
            $number,
            $seasonName !== null && SeasonName::saysMore($seasonName, $number) ? $seasonName : null,
            self::shortened($handed['summary_id']->text()),
            $leftOut,
        );
    }

    /**
     * @param array<string, string> $states
     * @param array{directors: list<string>, writers: list<string>, still: ?string}|null $crew
     */
    private static function episodeText(HandOnRule $rule, PickedRow $entry, array $states, ?array $crew): EpisodeText
    {
        $leftOut = [];
        $handed = [];
        foreach (self::EPISODE_FIELDS as $field => $name) {
            $handed[$field] = $rule->ofEpisode($entry, $field, $states);
            if ($handed[$field]->leftOut !== null) {
                $leftOut[] = new LeftOut($name, $handed[$field]->leftOut);
            }
        }

        return new EpisodeText(
            (int) $entry->season,
            (int) $entry->number,
            $handed['name']->text(),
            $handed['release_date']->text(),
            self::shortened($handed['summary_id']->text()),
            $crew['directors'] ?? [],
            $crew['writers'] ?? [],
            $crew['still'] ?? null,
            $leftOut,
        );
    }

    /**
     * The directors, the writers, and the still of each episode of these seasons, by the files'
     * season and episode number, from the first provider in the title's order that may be handed
     * on and has any. The matches are read up to the cap of episodes in each season alone, the
     * cap that {@see seasons()} answers each season's text with, so every episode whose text is
     * sent can have its crew and still.
     *
     * @param non-empty-list<int> $seasons
     * @return Result<array<int, array<int, array{directors: list<string>, writers: list<string>, still: ?string}>>>
     */
    private function crewAndStills(int $titleId, array $seasons): Result
    {
        $sources = $this->sources($titleId);
        if ($sources->isFailure()) {
            return $sources;
        }
        $services = array_values(array_map(static fn(TextSource $source): string => $source->service, array_filter($sources->getValue(), static fn(TextSource $source): bool => $source->episodeConnections !== [])));
        if ($services === []) {
            return Result::successWithArray([], 'No provider may be asked.', LogLevel::Debug);
        }
        $matches = $this->repository->matches($titleId, $seasons, $services, SettingsRegistry::PLEX_PROVIDER_EPISODES_PER_ANSWER);
        if ($matches->isFailure()) {
            return $matches;
        }
        $parts = [];
        $stills = [];
        foreach ($sources->getValue() as $source) {
            $ids = [];
            foreach ($matches->getValue() as $match) {
                if ($match['service'] === $source->service) {
                    $ids[$match['season']][$match['number']] = $match['ids'];
                }
            }
            if ($source->episodeConnections === [] || $ids === []) {
                continue;
            }
            $wanted = [];
            foreach ($ids as $numbers) {
                foreach ($numbers as $of) {
                    $wanted = [...$wanted, ...$of];
                }
            }
            // Each connection that holds the episodes is a part of its own, the lowest first, so its
            // crew and still come first and the next connection fills an episode it gives none of.
            foreach ($source->episodeConnections as $connectionId) {
                $episodes = $this->repository->episodes($titleId, $connectionId, array_values(array_unique($wanted)));
                if ($episodes->isFailure()) {
                    return $episodes;
                }
                foreach ($ids as $season => $numbers) {
                    foreach ($numbers as $number => $of) {
                        $found = array_values(array_filter(array_map(static fn(string $id): ?array => $episodes->getValue()[$id] ?? null, $of)));
                        $parts[$season][$number][] = $found;
                        if ($source->stills) {
                            $stills[$season][$number] ??= $this->stillOf($source->service, $found[0]['still'] ?? null);
                        }
                    }
                }
            }
        }
        $crew = [];
        foreach ($parts as $season => $numbers) {
            foreach ($numbers as $number => $bySource) {
                $crew[$season][$number] = ['directors' => self::crew($bySource, 'directors'), 'writers' => self::crew($bySource, 'writers'), 'still' => $stills[$season][$number] ?? null];
            }
        }

        return Result::successWithArray($crew, '', LogLevel::Debug);
    }

    /**
     * The public address of a stored still, or null for none, a path its image host would not take,
     * or a provider with no image service.
     */
    private function stillOf(string $service, ?string $path): ?string
    {
        return $path === null || $path === '' ? null : $this->artwork->forType($service)?->publicAddress($path);
    }

    /**
     * The providers connected here whose text needs the user's own key while their connection has none.
     *
     * @return list<Connection>
     */
    public function withoutOwnKey(): array
    {
        return array_values(array_filter($this->keyedConnections(), static fn(Connection $connection): bool => !$connection->hasUsableApiKey()));
    }

    /**
     * How many series of such a provider were fetched before its connection had a key.
     *
     * @return Result<int>
     */
    public function seriesFetchedBeforeTheKey(): Result
    {
        $types = array_values(array_unique(array_map(
            static fn(Connection $connection): string => $connection->type,
            array_filter($this->keyedConnections(), static fn(Connection $connection): bool => $connection->hasUsableApiKey()),
        )));

        return $types === [] ? Result::successWithInt(0, '', LogLevel::Debug) : $this->repository->seriesWithoutOwnKey($types);
    }

    /** @return list<Connection> */
    private function keyedConnections(): array
    {
        return array_values(array_filter(
            $this->connections->getEnabledConnections(),
            static fn(Connection $connection): bool => ConnectionTypes::find($connection->type)->textNeedsOwnKey ?? false,
        ));
    }

    /**
     * The providers of a series whose episodes' crew and stills may be handed on, first in rank first.
     *
     * @return Result<list<TextSource>>
     */
    private function sources(int $titleId): Result
    {
        $rows = $this->repository->sources($titleId);
        if ($rows->isFailure()) {
            return $rows;
        }
        $held = $this->repository->episodeConnections($titleId);
        if ($held->isFailure()) {
            return $held;
        }
        $sources = [];
        foreach ($rows->getValue() as $row) {
            $descriptor = ConnectionTypes::find($row['service']);
            $connection = $this->connections->getConnection($row['config_key']);
            if ($descriptor === null || $descriptor->role !== ConnectionRole::MetadataProvider || $connection === null || !$connection->isUsable()) {
                continue;
            }
            $needsKey = $descriptor->textNeedsOwnKey;
            if ($needsKey && !$connection->hasUsableApiKey()) {
                continue;
            }
            $sources[$row['service']] = new TextSource($row['service'], $this->episodeConnections($held->getValue(), $row['service'], $needsKey), $descriptor->stillsHandedOn);
        }
        $ranked = [];
        foreach ($this->order->of($titleId) as $service) {
            if (isset($sources[$service])) {
                $ranked[] = $sources[$service];
            }
        }

        return Result::successWithArray($ranked, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
    }

    /**
     * The connections of one provider whose episodes' crew and stills may be handed on, the lowest
     * first: each is in config.json and usable, and for a provider whose text needs the user's own
     * key, it has that key and its episodes were fetched with it.
     *
     * @param list<array{connection_id: int, config_key: string, service: string, episodes_own_key: bool}> $held
     * @return list<int>
     */
    private function episodeConnections(array $held, string $service, bool $needsKey): array
    {
        $ids = [];
        foreach ($held as $row) {
            $connection = $row['service'] === $service ? $this->connections->getConnection($row['config_key']) : null;
            if ($connection !== null && $connection->isUsable() && (!$needsKey || ($connection->hasUsableApiKey() && $row['episodes_own_key']))) {
                $ids[] = $row['connection_id'];
            }
        }

        return $ids;
    }

    /**
     * The directors or the writers of the first source in rank that names any, of every episode of
     * that source the file holds, each person once.
     *
     * @param list<list<array{directors: list<string>, writers: list<string>}>> $bySource
     * @param 'directors'|'writers' $role
     * @return list<string>
     */
    private static function crew(array $bySource, string $role): array
    {
        foreach ($bySource as $episodes) {
            $names = array_values(array_unique(array_merge(...array_map(static fn(array $episode): array => $episode[$role], $episodes))));
            if ($names !== []) {
                return array_slice($names, 0, self::CREW_PER_EPISODE);
            }
        }

        return [];
    }

    private static function shortened(?string $summary): ?string
    {
        return $summary === null || mb_strlen($summary) <= self::SUMMARY_LENGTH ? $summary : rtrim(mb_substr($summary, 0, self::SUMMARY_LENGTH - 1)) . '…';
    }
}
