<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisode;

/**
 * Keeps the episode map of the titles a merge covers: {@see EpisodeMatchRun} over each provider
 * that holds a series' episodes. See docs/METADATA_PROVIDERS.md "The episode map".
 *
 * It runs inside the merge, so every scan and sync step that changes a title's files, names, or
 * provider list rebuilds that title's map with it. It makes no request. A series whose inputs are
 * those its map was built from is left as it is, through a key over all of them.
 *
 * The key starts with {@see keyMark()}, which names the version of the matcher that built the map,
 * so a map an older matcher built is found by its key alone and Rebuild Episode Matches builds it
 * again after an update, see {@see \App\Tasks\System\RebuildEpisodeMatchesSystemTask}.
 */
class EpisodeMapBuilder
{
    /**
     * Raised with any change to what the matcher answers, so every map is built again: as its title
     * merges, and by Rebuild Episode Matches in the background after the update.
     */
    public const int VERSION = 15;

    /** How often a title another merge wrote meanwhile is read and compared again. */
    private const int ATTEMPTS = 5;

    /**
     * @param int $version The matcher's version, {@see VERSION} but in a test that stands for an
     *        update to a later one.
     * @param AirDateFilePlacer|null $dated Puts the files of a series named by an air date on their
     *        episode before the series is matched.
     */
    public function __construct(
        private readonly EpisodeMapRepository $repository,
        private readonly ?EpisodeOrderUpkeep $orders = null,
        private readonly int $version = self::VERSION,
        private readonly ?AirDateFilePlacer $dated = null,
    ) {}

    /** The start of every map key this matcher writes, which names its version, such as "v13:". */
    public function keyMark(): string
    {
        return self::markOf($this->version);
    }

    /** The start of every map key the matcher of a version writes, which the background runner asks by without a matcher. */
    public static function markOf(int $version): string
    {
        return 'v' . $version . ':';
    }

    /**
     * Rebuilds the map of the series among these titles.
     *
     * @param list<int> $titleIds
     * @return Result<int> The matches written or deleted.
     */
    public function rebuild(array $titleIds): Result
    {
        $changed = 0;
        foreach (array_chunk($titleIds, SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            $left = array_values($chunk);
            // The series built once more because a copy waited for the first build's matches, each once.
            $waited = [];
            for ($attempt = 1; $left !== []; $attempt++) {
                $done = $attempt > self::ATTEMPTS
                    ? Result::databaseFailure('Other merges kept writing the episode map of the same titles.')->withCategory(LogCategory::forClass(self::class))
                    : $this->rebuildChunk($left, $waited);
                if ($done->isFailure()) {
                    return Result::databaseFailure($done->getMessage())->withCategory(LogCategory::forClass(self::class));
                }
                [$written, $left] = $done->getValue();
                $changed += $written;
            }
        }

        return Result::successWithInt($changed, sprintf('The episode map changed %s.', CountFormatter::withNoun($changed, 'match', 'matches')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param non-empty-list<int> $titleIds
     * @param array<int, true> $waited The series already built once more for a copy that waited, which this adds to.
     * @return Result<array{0: int, 1: list<int>}> The matches written or deleted, and the titles to build again:
     *         those another merge wrote meanwhile, and those whose copy waited for the matches this build wrote.
     */
    private function rebuildChunk(array $titleIds, array &$waited): Result
    {
        // A file named by an air date stands on its episode before the map reads the files.
        $placed = $this->dated?->place($titleIds);
        if ($placed !== null && $placed->isFailure()) {
            return Result::databaseFailure($placed->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $titles = $this->repository->titles($titleIds);
        if ($titles->isFailure()) {
            return Result::databaseFailure($titles->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $held = [];
        foreach ($titles->getValue() as $title) {
            $held[$title->mediaTitleId][$title->service] = true;
        }
        $forgotten = $this->repository->forgetWithoutEpisodes($titleIds, ConnectionRole::MetadataProvider->types(), $held);
        if ($forgotten->isFailure()) {
            return $forgotten;
        }
        // A copy is compared with the provider's title in the order Tabularr numbers the series by, which needs the types of TMDB and TheTVDB.
        $types = [];
        foreach ($titles->getValue() as $title) {
            if ($title->scheme !== null) {
                $types[$title->mediaTitleId][$title->scheme->value] = $title->service;
            }
        }
        $writes = [];
        $again = [];
        $files = null;
        $serverIds = null;
        $filesOf = 0;
        foreach ($titles->getValue() as $title) {
            if ($files === null || $serverIds === null || $filesOf !== $title->mediaTitleId) {
                $files = $this->repository->filesAndCopies($title->mediaTitleId, $types[$title->mediaTitleId][ExternalIdScheme::Tmdb->value] ?? '', $types[$title->mediaTitleId][ExternalIdScheme::Tvdb->value] ?? '');
                $serverIds = $this->repository->serverIds($title->mediaTitleId);
                $filesOf = $title->mediaTitleId;
            }
            $episodes = $this->repository->episodes($title->mediaTitleId, $title->connectionId);
            if ($files->isFailure() || $serverIds->isFailure() || $episodes->isFailure()) {
                return Result::databaseFailure('The episode map could not read its titles.')->withCategory(LogCategory::forClass(self::class));
            }
            if ($files->getValue()->waits && !isset($waited[$title->mediaTitleId])) {
                $waited[$title->mediaTitleId] = true;
                $again[$title->mediaTitleId] = true;
            }
            $write = $this->build($title, $files->getValue(), $serverIds->getValue(), $episodes->getValue());
            if ($write instanceof Result) {
                return $write;
            }
            if ($write !== null) {
                $writes[] = $write;
            }
        }
        $saved = $this->repository->save($writes);
        if ($saved->isFailure()) {
            return $saved;
        }
        $kept = $this->orders?->afterRebuild($titles->getValue());
        if ($kept?->isFailure() === true) {
            return Result::databaseFailure($kept->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            [$saved->getValue()['written'] + $forgotten->getValue(), array_values(array_unique([...$saved->getValue()['stale'], ...array_keys($again)]))],
            'Episode map chunk built.',
            LogLevel::Debug,
        );
    }

    /**
     * One series' map for one provider, or null when nothing it compares has changed.
     *
     * @param array<string, array<int, list<string>>> $serverIds By scheme, then entry id.
     * @param list<MetadataProviderEpisode> $episodes
     * @return EpisodeMapWrite|Result<never>|null
     */
    private function build(EpisodeMapTitle $title, EpisodeFiles $read, array $serverIds, array $episodes): EpisodeMapWrite|Result|null
    {
        $files = $read->files;
        $stored = $this->repository->matches($title->mediaTitleId, $title->service);
        if ($stored->isFailure()) {
            return Result::databaseFailure($stored->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $setAsideAnswers = $this->repository->setAsideAnswers($title->mediaTitleId, $title->service);
        if ($setAsideAnswers->isFailure()) {
            return Result::databaseFailure($setAsideAnswers->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        // A person's answer for a file Sonarr manages counts for nothing and is set aside, because the
        // file is on the episode Sonarr has it on, and an answer set aside counts again once Sonarr no
        // longer lists the file.
        $managed = [];
        foreach ($files as $file) {
            if ($file->managed) {
                $managed[$file->entryId] = true;
            }
        }
        $answers = [];
        $setAside = [];
        foreach ($stored->getValue() as $entryId => $match) {
            if ($match->state !== EpisodeMatchState::Person) {
                continue;
            }
            if (isset($managed[$entryId])) {
                $setAside[$entryId] = true;
            } else {
                $answers[$entryId] = $match->providerIds;
            }
        }
        foreach ($setAsideAnswers->getValue() as $entryId => $ids) {
            if (!isset($managed[$entryId]) && !isset($answers[$entryId])) {
                $answers[$entryId] = $ids;
            }
        }
        $conversions = $this->repository->conversions($title->mediaTitleId, $title->service);
        if ($conversions->isFailure()) {
            return Result::databaseFailure($conversions->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $files = array_map(static fn(FileEpisode $file): FileEpisode => $file->withIds(
            $serverIds[$title->scheme->value ?? ''][$file->entryId] ?? [],
            $conversions->getValue()[$file->entryId] ?? '',
        ), $files);
        // The doubted order and the copies are added only where there are any, so every other title
        // keeps the key it has. The doubt's words name the rule that doubts it, so a series built by an
        // earlier rule is matched again.
        $key = $this->keyMark() . hash('xxh128', serialize([
            $this->version, $title->absolute, $title->sonarrOrder, $title->names, $files, $episodes, $answers, $setAside,
            ...($title->orderDoubted ? ['order doubted, numbers only'] : []),
            ...($read->copies === [] ? [] : ['copies', $read->copies]),
        ]));
        if ($key === $title->mapKey && $title->counted && count($stored->getValue()) === count($files)) {
            return null;
        }
        $matches = (new EpisodeMatchRun($files, $episodes, $title->names, $title->absolute, $answers, $title->sonarrOrder))->run();
        foreach (array_keys($read->doubted()) as $entryId) {
            if (isset($matches[$entryId])) {
                $matches[$entryId] = self::copyDoubts($matches[$entryId]);
            }
        }
        if ($title->orderDoubted) {
            $matches = array_map(self::doubted(...), $matches);
        }
        $changed = [];
        foreach ($matches as $entryId => $match) {
            $held = $stored->getValue()[$entryId] ?? null;
            // A person's answer is stored already, unless it was set aside and counts again now.
            $written = $match->state !== EpisodeMatchState::Person || $held?->state !== EpisodeMatchState::Person;
            if ($written && ($held === null || !$match->equals($held))) {
                $changed[$entryId] = $match;
            }
        }
        $score = EpisodeOrderScore::of($files, $matches, EpisodeOrderMembers::of($title->absolute ? EpisodeOrder::Absolute : EpisodeOrder::Aired, $episodes));

        // A review at its own number counts as fitting elsewhere, but on a doubted order it is
        // counted to review, so Metadata Matches lists the series and its order does not fit.
        return new EpisodeMapWrite(
            $title,
            $key,
            $changed,
            $title->absolute ? [] : self::joinedSeasons($files, $episodes, $matches),
            $title->orderDoubted ? $score->fitting() : $score->same,
            $score->other,
            $score->missing,
            $title->orderDoubted ? $score->toReview() : $score->review,
            $score->newestFits,
            $score->specials,
            $setAside,
        );
    }

    /**
     * The match of an episode a copy of whose file is named for another episode, {@see EpisodeFiles::doubted()}:
     * a sure match or a review becomes a review the copy's name contradicts, so it is counted to
     * review on every order rather than at its own number, and a person's answer stands. A file
     * Sonarr manages keeps the Sonarr proof, because Sonarr has that file on the episode, and only
     * the copy beside it is in doubt.
     */
    private static function copyDoubts(EpisodeMatch $match): EpisodeMatch
    {
        return $match->state === EpisodeMatchState::Sure || $match->state === EpisodeMatchState::Review
            ? new EpisodeMatch(EpisodeMatchState::Review, $match->providerIds, $match->proofs | EpisodeProof::Conflict->value)
            : $match;
    }

    /**
     * A match on an order whose numbers its provider does not trust is for a person to judge when
     * nothing but numbers proves it, so a sure match whose proofs are the episode number, a server's
     * ID, its place, or its runtime becomes a review with the same episodes and proofs. A sure match
     * that a name, a similar name, a date, or a converted ID proves stays sure, because the provider
     * doubts its numbers and not its episodes, see {@see EpisodeProof::identifies()}. A review whose
     * number agrees still gives its text, as {@see EpisodeMatch::joins()} says, and a person's answer
     * stands.
     */
    private static function doubted(EpisodeMatch $match): EpisodeMatch
    {
        return $match->state === EpisodeMatchState::Sure && !EpisodeProof::identifies($match->proofs)
            ? new EpisodeMatch(EpisodeMatchState::Review, $match->providerIds, $match->proofs)
            : $match;
    }

    /**
     * The seasons whose files are mostly the provider's episodes of that season rather than of
     * another, so the provider's name and poster for the season are theirs. Season 0 is the specials
     * on both sides.
     *
     * @param list<FileEpisode> $files
     * @param list<MetadataProviderEpisode> $episodes
     * @param array<int, EpisodeMatch> $matches
     * @return list<int>
     */
    private static function joinedSeasons(array $files, array $episodes, array $matches): array
    {
        $seasonOf = [];
        foreach ($episodes as $episode) {
            $seasonOf[$episode->providerId] ??= $episode->seasonNumber;
        }
        $same = [0 => 1];
        $elsewhere = [];
        foreach ($files as $file) {
            $match = $matches[$file->entryId] ?? null;
            if ($file->seasonNumber === null || $file->seasonNumber < 1 || $match === null || $match->providerIds === [] || EpisodeProof::Conflict->in($match->proofs)) {
                continue;
            }
            $season = $seasonOf[$match->providerIds[0]] ?? 0;
            if ($season === $file->seasonNumber) {
                $same[$season] = ($same[$season] ?? 0) + 1;
            } elseif ($season >= 1 && $match->joins()) {
                $elsewhere[$file->seasonNumber] = ($elsewhere[$file->seasonNumber] ?? 0) + 1;
            }
        }

        return array_keys(array_filter($same, static fn(int $files, int $season): bool => $files > ($elsewhere[$season] ?? 0), ARRAY_FILTER_USE_BOTH));
    }
}
