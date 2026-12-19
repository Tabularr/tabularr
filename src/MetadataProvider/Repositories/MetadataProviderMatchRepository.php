<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Utils\NameMark;
use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchScorer;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Models\MetadataProviderMatchAttempt;
use App\MetadataProvider\Models\MetadataProviderMatchState;

/**
 * `runtime.metadataprovider_match_attempts` and `runtime.metadataprovider_match_candidates`:
 * the matcher's last attempt per title and provider connection, and the candidates of each
 * title waiting in Metadata Matches.
 *
 * Both are runtime data. Losing them costs one search per title on the next pass that works
 * it, because an attempt is what keeps an unchanged title from being searched again.
 *
 * @phpstan-type MissingTitleRow array{connectionId: int, mediaTitleId: int, kind: ?MediaKind, title: string, titlePath: string, year: ?int, ids: array<string, string>, attemptState: ?MetadataProviderMatchState, fetchFailed: bool, confirmedId: string, notOnProviderFolder: ?string}
 */
class MetadataProviderMatchRepository
{
    /** Keeps the missing titles whose last search found nothing, which Not Found lists. */
    public const string ONLY_NOT_FOUND = 'not_found';

    /** Keeps the missing titles whose fetch failed, which wait for an answer from the provider. */
    public const string ONLY_FETCH_FAILED = 'fetch_failed';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs one change of the attempts and candidates as a single transaction, so a task stopped
     * or a process killed partway never leaves a title in review without its candidates.
     *
     * @param callable(): Result<null> $operation
     * @return Result<null>
     */
    private function atomically(callable $operation, string $context): Result
    {
        return $this->transactions->runSavepointOnKey(RuntimeDatabase::SCHEMA_ALIAS, 'metadataprovider_match_attempts', 'connection_id', $operation, $context);
    }

    /**
     * The last attempt of each given title on a connection, keyed by title id, without candidates.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MetadataProviderMatchAttempt>>
     */
    public function attemptsFor(int $connectionId, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, inputs_hash, state, provider_id, score FROM "runtime"."metadataprovider_match_attempts"
                  WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'metadata provider match attempts',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $state = MetadataProviderMatchState::tryFrom(RowCast::string($row['state'] ?? null));
                if ($state === null) {
                    continue;
                }
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $out[$titleId] = new MetadataProviderMatchAttempt(
                    $titleId,
                    RowCast::string($row['inputs_hash'] ?? null),
                    $state,
                    RowCast::string($row['provider_id'] ?? null),
                    RowCast::nullableFloat($row['score'] ?? null),
                );
            }
        }

        return Result::successWithArray($out, 'Match attempts read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records attempts, each replacing the title's last one and its candidates.
     *
     * @param list<MetadataProviderMatchAttempt> $attempts
     * @return Result<null>
     */
    public function record(int $connectionId, array $attempts): Result
    {
        $now = DbClock::now();
        foreach ($attempts as $attempt) {
            $written = $this->atomically(fn(): Result => $this->writeAttempt($connectionId, $attempt, $now), 'record metadata provider match attempt');
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Match attempts recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one attempt in place of the title's last one, with its candidates.
     *
     * @return Result<null>
     */
    private function writeAttempt(int $connectionId, MetadataProviderMatchAttempt $attempt, string $now): Result
    {
        $cleared = $this->clearCandidates($connectionId, [$attempt->mediaTitleId]);
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $saved = $this->runner->execute(
            'INSERT INTO "runtime"."metadataprovider_match_attempts"
                    (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at)
             VALUES (:connection_id, :media_title_id, :inputs_hash, :state, :provider_id, :score, :now)
             ON CONFLICT(connection_id, media_title_id) DO UPDATE SET
                inputs_hash = excluded.inputs_hash, state = excluded.state, provider_id = excluded.provider_id,
                score = excluded.score, attempted_at = excluded.attempted_at',
            [
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
                ':media_title_id' => [$attempt->mediaTitleId, SQLITE3_INTEGER],
                ':inputs_hash'    => [$attempt->inputsHash, SQLITE3_TEXT],
                ':state'          => [$attempt->state->value, SQLITE3_TEXT],
                ':provider_id'    => [$attempt->providerId, SQLITE3_TEXT],
                ':score'          => $attempt->score === null ? [null, SQLITE3_NULL] : [$attempt->score, SQLITE3_FLOAT],
                ':now'            => [$now, SQLITE3_TEXT],
            ],
            'record metadata provider match attempt',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }
        foreach ($attempt->candidates as $place => $candidate) {
            $inserted = $this->runner->execute(
                'INSERT INTO "runtime"."metadataprovider_match_candidates"
                        (connection_id, media_title_id, rank, provider_id, title, original_title, year,
                         original_language, poster_path, overview, score, signals_json, facts_json)
                 VALUES (:connection_id, :media_title_id, :rank, :provider_id, :title, :original_title, :year,
                         :original_language, :poster_path, :overview, :score, :signals_json, :facts_json)',
                [
                    ':connection_id'     => [$connectionId, SQLITE3_INTEGER],
                    ':media_title_id'    => [$attempt->mediaTitleId, SQLITE3_INTEGER],
                    ':rank'              => [$place, SQLITE3_INTEGER],
                    ':provider_id'       => [$candidate->providerId, SQLITE3_TEXT],
                    ':title'             => [$candidate->title, SQLITE3_TEXT],
                    ':original_title'    => [$candidate->originalTitle, SQLITE3_TEXT],
                    ':year'              => $candidate->year === null ? [null, SQLITE3_NULL] : [$candidate->year, SQLITE3_INTEGER],
                    ':original_language' => [$candidate->originalLanguageCode, SQLITE3_TEXT],
                    ':poster_path'       => [$candidate->posterPath, SQLITE3_TEXT],
                    ':overview'          => [$candidate->overview, SQLITE3_TEXT],
                    ':score'             => [$candidate->score, SQLITE3_FLOAT],
                    ':signals_json'      => [Json::encodeValue($candidate->signals) ?? '{}', SQLITE3_TEXT],
                    ':facts_json'        => [self::factsJson($candidate), SQLITE3_TEXT],
                ],
                'record metadata provider match candidate',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        /** @var Result<null> */
        return Result::success('Match attempt recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the attempts and candidates of these titles on a connection, as a confirmed match
     * or a decision does.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function forget(int $connectionId, array $titleIds): Result
    {
        return $this->atomically(function () use ($connectionId, $titleIds): Result {
            $cleared = $this->clearCandidates($connectionId, $titleIds);
            if ($cleared->isFailure()) {
                return $cleared;
            }
            foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
                $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
                $deleted = $this->runner->execute(
                    'DELETE FROM "runtime"."metadataprovider_match_attempts" WHERE connection_id = :connection_id AND ' . $in->sql,
                    [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                    'forget metadata provider match attempts',
                    LogCategory::forClass(self::class),
                );
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }

            /** @var Result<null> */
            return Result::success('Match attempts forgotten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'forget metadata provider match attempts');
    }

    /**
     * Turns these titles' accepted attempts into not found, keeping each one's inputs hash, so a
     * search match refused after its fetch is not searched or accepted again while its inputs
     * hold.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function markNotFound(int $connectionId, array $titleIds): Result
    {
        return $this->atomically(function () use ($connectionId, $titleIds): Result {
            $cleared = $this->clearCandidates($connectionId, $titleIds);
            if ($cleared->isFailure()) {
                return $cleared;
            }
            foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
                $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
                $updated = $this->runner->execute(
                    'UPDATE "runtime"."metadataprovider_match_attempts" SET state = :state, provider_id = \'\', score = NULL
                      WHERE connection_id = :connection_id AND ' . $in->sql,
                    [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':state' => [MetadataProviderMatchState::NotFound->value, SQLITE3_TEXT], ...$in->bindings],
                    'mark metadata provider match attempts not found',
                    LogCategory::forClass(self::class),
                );
                if ($updated->isFailure()) {
                    return $updated;
                }
            }

            /** @var Result<null> */
            return Result::success('Match attempts marked not found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'mark metadata provider match attempts not found');
    }

    /**
     * A stored candidate's place in the provider's answer. The `rank` column holds its place in
     * the best-first list, so the place comes from its Rank signal, which
     * {@see MatchScorer::rank()} made 1 / (1 + place), and from the column when the signal is
     * missing.
     */
    private static function providerRank(?float $rankSignal, int $listPlace): int
    {
        return $rankSignal === null || $rankSignal <= 0.0 ? $listPlace : max(0, (int) round(1.0 / $rankSignal) - 1);
    }

    /** A candidate's facts and the ids its details link it to, as `facts_json` holds them. */
    private static function factsJson(MatchCandidate $candidate): string
    {
        $facts = $candidate->facts?->toArray() ?? [];
        $facts['ids'] = $candidate->externalIds;

        return Json::encodeValue($facts) ?? '{}';
    }

    /**
     * The candidates of each given title waiting on a connection, best first, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<MatchCandidate>>>
     */
    public function candidates(int $connectionId, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, rank, provider_id, title, original_title, year, original_language, poster_path,
                        overview, score, signals_json, facts_json
                   FROM "runtime"."metadataprovider_match_candidates"
                  WHERE connection_id = :connection_id AND ' . $in->sql . '
                  ORDER BY media_title_id, rank',
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'metadata provider match candidates',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $stored = Json::decodeArrayOrEmpty(RowCast::string($row['signals_json'] ?? null));
                $signals = [];
                foreach (MatchSignal::cases() as $signal) {
                    $value = $stored[$signal->value] ?? null;
                    $signals[$signal->value] = $value === null ? null : Cast::toFloat($value);
                }
                $facts = Json::decodeArrayOrEmpty(RowCast::string($row['facts_json'] ?? null));
                $externalIds = [];
                foreach (Cast::toStringKeyedArray($facts['ids'] ?? null) as $scheme => $id) {
                    $externalIds[$scheme] = Cast::toString($id);
                }
                $out[RowCast::int($row['media_title_id'] ?? null)][] = new MatchCandidate(
                    RowCast::string($row['provider_id'] ?? null),
                    RowCast::string($row['title'] ?? null),
                    RowCast::nullableInt($row['year'] ?? null),
                    RowCast::string($row['original_language'] ?? null),
                    self::providerRank($signals[MatchSignal::Rank->value], RowCast::int($row['rank'] ?? null)),
                    $signals,
                    RowCast::float($row['score'] ?? null),
                    true,
                    RowCast::string($row['original_title'] ?? null),
                    RowCast::string($row['poster_path'] ?? null),
                    RowCast::string($row['overview'] ?? null),
                    $externalIds,
                    MatchCandidateFacts::fromArray($facts),
                );
            }
        }

        return Result::successWithArray($out, 'Match candidates read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the titles waiting in Metadata Matches, oldest attempt first. Each connection
     * lists only titles of the kinds it names. See {@see self::reviewCount()} for which titles wait.
     *
     * @param array<int, list<MediaKind>> $kindsByConnection
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @return Result<list<array{connectionId: int, mediaTitleId: int, kind: ?MediaKind, title: string, titlePath: string, year: ?int, ids: array<string, string>, attemptedAt: string}>>
     */
    public function reviewPage(array $kindsByConnection, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $waiting = self::waiting($kindsByConnection, $search);
        if ($waiting === null) {
            return Result::successWithArray([], 'No connection to review.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $this->runner->fetchAll(
            'SELECT a.connection_id, a.media_title_id, a.attempted_at, mt.kind, mt.title, mt.title_path, mt.release_year,
                    mt.tmdb_id, mt.tvdb_id, mt.imdb_id
               FROM "runtime"."metadataprovider_match_attempts" a
               JOIN media_titles mt ON mt.id = a.media_title_id
              WHERE ' . $waiting->sql . '
              ORDER BY a.attempted_at, a.media_title_id, a.connection_id
              LIMIT :limit OFFSET :offset',
            [
                ...$waiting->bindings,
                ':limit'  => [$limit, SQLITE3_INTEGER],
                ':offset' => [$offset, SQLITE3_INTEGER],
            ],
            'metadata provider review matches page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[] = [
                'connectionId' => RowCast::int($row['connection_id'] ?? null),
                'mediaTitleId' => RowCast::int($row['media_title_id'] ?? null),
                'kind'         => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
                'title'        => RowCast::string($row['title'] ?? null),
                'titlePath'    => RowCast::string($row['title_path'] ?? null),
                'year'         => RowCast::nullableInt($row['release_year'] ?? null),
                'ids'          => self::titleIds($row),
                'attemptedAt'  => RowCast::string($row['attempted_at'] ?? null),
            ];
        }

        return Result::successWithArray($out, NameMark::fromStars('*Metadata Matches* read.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many titles wait in Metadata Matches. A title waits on a connection while its attempt
     * there is in review, its kind is one the connection names, and the connection holds no
     * fetched row for it, so a title a source identified since, or one an earlier search still
     * anchors, does not wait. A title the person hid for the connection's provider does not wait.
     *
     * @param array<int, list<MediaKind>> $kindsByConnection
     * @param TitleSearch|null $search Counts only the titles the search finds by name, year, folder, or ID.
     * @return Result<int>
     */
    public function reviewCount(array $kindsByConnection, ?TitleSearch $search = null): Result
    {
        $waiting = self::waiting($kindsByConnection, $search);
        if ($waiting === null) {
            return Result::successWithInt(0, 'No connection to review.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM "runtime"."metadataprovider_match_attempts" a
               JOIN media_titles mt ON mt.id = a.media_title_id
              WHERE ' . $waiting->sql,
            $waiting->bindings,
            'metadata provider review matches count',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * One page of the movies and series of the given kinds that no connection of a provider
     * type holds a fetched row for, by title, each with what keeps it unmatched. A title the
     * person hid for the provider is left out.
     *
     * The attempt read is the first connection's, because a provider type has one connection
     * in practice and the matcher records an attempt per connection.
     *
     * @param non-empty-list<int> $connectionIds The provider type's usable connections, lowest first.
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a match a person confirmed whose record the provider no longer holds is listed too.
     * @return Result<list<MissingTitleRow>>
     */
    public function missingPage(string $service, array $connectionIds, array $kinds, int $limit, int $offset, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingRows([$service => [$connectionIds, $kinds]], false, $limit, $offset, $search, $ownSchemes);
    }

    /**
     * One page of the titles whose last search found nothing on a provider that their kind needs,
     * by title, over every provider type given, each with the kinds it is asked about. A title
     * counts as not found while it is missing from the provider as {@see self::missingPage()}
     * says, the matcher's last attempt on the provider's first connection found nothing, no fetch
     * of it failed, and the person has neither confirmed a match nor marked it as not on the
     * provider, so the list holds what still waits for a person and nothing a decision settled.
     *
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $scope Each provider type's usable connections, lowest first, and the kinds asked about.
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @return Result<list<MissingTitleRow>>
     */
    public function notFoundPage(array $scope, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        return $this->missingRows(self::asked($scope), false, $limit, $offset, $search, [], self::ONLY_NOT_FOUND);
    }

    /**
     * How many missing titles each provider type of a scope has for one reason, keyed by provider
     * type: those {@see self::notFoundPage()} lists for {@see self::ONLY_NOT_FOUND}, and those
     * whose fetch failed and that no person decided for {@see self::ONLY_FETCH_FAILED}.
     *
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $scope
     * @param TitleSearch|null $search Counts only the titles the search finds by name, year, folder, or ID.
     * @return Result<array<string, int>>
     */
    public function missingCounts(array $scope, string $only, ?TitleSearch $search = null): Result
    {
        $counts = [];
        foreach (self::asked($scope) as $service => $spec) {
            $count = $this->missingTotal([$service => $spec], false, $search, [], $only);
            if ($count->isFailure()) {
                return $count;
            }
            $counts[$service] = $count->getValue();
        }

        return Result::successWithArray($counts, 'Missing titles counted by reason.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many movies and series lack a match their kind needs: those the Missing view of any
     * provider type of the scope lists, each counted once, hidden ones left out.
     *
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $scope
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, as {@see self::missingCount()} takes it.
     * @return Result<int>
     */
    public function lackingCount(array $scope, array $ownSchemes = []): Result
    {
        $asked = self::asked($scope);
        if ($asked === []) {
            return Result::successWithInt(0, 'No provider is needed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $allocator = new SqlPlaceholderAllocator('lacking');
        $wheres = [];
        foreach ($asked as $service => [$connectionIds, $kinds]) {
            $wheres[] = self::missingCounted($service, $connectionIds, $kinds, $allocator, null, $ownSchemes[$service] ?? '');
        }
        $any = SqlFragment::merge(' OR ', ...array_map(static fn(SqlFragment $where): SqlFragment => new SqlFragment('(' . $where->sql . ')', $where->bindings), $wheres));

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_titles mt WHERE ' . $any->sql,
            $any->bindings,
            'titles lacking a needed match count',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many movies and series the library holds, the whole of the overview's progress over titles.
     *
     * @return Result<int>
     */
    public function titlesCount(): Result
    {
        $in = SqlFragment::inList('mt.kind', self::titleKinds([MediaKind::Movie, MediaKind::Series]), new SqlPlaceholderAllocator('titles'));

        return $this->runner->fetchScalarInt('SELECT COUNT(*) FROM media_titles mt WHERE ' . $in->sql, $in->bindings, 'movies and series count', LogCategory::forClass(self::class));
    }

    /**
     * How many movies and series of the given kinds no connection of a provider type holds a
     * fetched row for, hidden titles left out. See {@see self::missingPage()}.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Counts only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a match a person confirmed whose record the provider no longer holds is listed too.
     * @return Result<int>
     */
    public function missingCount(string $service, array $connectionIds, array $kinds, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingTotal([$service => [$connectionIds, $kinds]], false, $search, $ownSchemes);
    }

    /**
     * One page of the movies and series of the given kinds that a connection of a provider type
     * holds a fetched row for, by title, which is every title {@see self::missingPage()} leaves
     * out. A confirmed match whose record the provider answered it no longer holds is missing,
     * so it is left out here. A title the person hid is listed too, because hiding puts a title
     * out of the way only while it is missing.
     *
     * @param non-empty-list<int> $connectionIds The provider type's usable connections, lowest first.
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a confirmed match whose record is gone is left out.
     * @return Result<list<MissingTitleRow>>
     */
    public function matchedPage(string $service, array $connectionIds, array $kinds, int $limit, int $offset, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingRows([$service => [$connectionIds, $kinds]], false, $limit, $offset, $search, $ownSchemes, matched: true);
    }

    /**
     * How many titles {@see self::matchedPage()} lists over every page.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Counts only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a confirmed match whose record is gone is left out.
     * @return Result<int>
     */
    public function matchedCount(string $service, array $connectionIds, array $kinds, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingTotal([$service => [$connectionIds, $kinds]], false, $search, $ownSchemes, matched: true);
    }

    /**
     * One page of the titles a person hid for a provider type that it still holds no fetched row
     * for, over every type given, by title. A hidden title that gets matched leaves the list.
     *
     * @param array<string, non-empty-list<int>> $connectionsByService
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a match a person confirmed whose record the provider no longer holds is listed too.
     * @return Result<list<MissingTitleRow>>
     */
    public function hiddenPage(array $connectionsByService, array $kinds, int $limit, int $offset, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingRows(array_map(static fn(array $ids): array => [$ids, $kinds], $connectionsByService), true, $limit, $offset, $search, $ownSchemes);
    }

    /**
     * How many titles {@see self::hiddenPage()} lists over every page.
     *
     * @param array<string, non-empty-list<int>> $connectionsByService
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Counts only the titles the search finds by name, year, folder, or ID.
     * @param array<string, string> $ownSchemes Each provider type's own id scheme, such as `tmdb`, so a match a person confirmed whose record the provider no longer holds is listed too.
     * @return Result<int>
     */
    public function hiddenCount(array $connectionsByService, array $kinds, ?TitleSearch $search = null, array $ownSchemes = []): Result
    {
        return $this->missingTotal(array_map(static fn(array $ids): array => [$ids, $kinds], $connectionsByService), true, $search, $ownSchemes);
    }

    /**
     * The provider types of a scope that are asked about a kind at all, because a type asked
     * about none lists nothing and `mt.kind IN ()` is no SQL.
     *
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $scope
     * @return array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}>
     */
    private static function asked(array $scope): array
    {
        return array_filter($scope, static fn(array $spec): bool => self::titleKinds($spec[1]) !== []);
    }

    /**
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $specs Each provider type's connections and the kinds asked about.
     * @param array<string, string> $ownSchemes
     * @param string $only One of the `ONLY_` reasons, which keeps only the missing titles of that reason, or '' for every one.
     * @param bool $matched Lists the titles each provider type holds a fetched row for in place of those it lacks.
     * @return Result<list<MissingTitleRow>>
     */
    private function missingRows(array $specs, bool $hidden, int $limit, int $offset, ?TitleSearch $search, array $ownSchemes, string $only = '', bool $matched = false): Result
    {
        if ($specs === []) {
            return Result::successWithArray([], 'No provider to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $allocator = new SqlPlaceholderAllocator('missing');
        $selects = [];
        foreach ($specs as $service => [$connectionIds, $kinds]) {
            $missing = $matched
                ? self::matched($service, $connectionIds, $kinds, $allocator, $search, $ownSchemes[$service] ?? '')
                : self::missing($service, $connectionIds, $kinds, $hidden, $allocator, $search, $ownSchemes[$service] ?? '', $only);
            $connection = $allocator->next();
            $choiceService = $allocator->next();
            $selects[] = new SqlFragment(
                'SELECT ' . $connection . ' AS connection_id, mt.id, mt.kind, mt.title, mt.title_path, mt.release_year, mt.tmdb_id, mt.tvdb_id, mt.imdb_id,
                        a.state AS attempt_state, c.provider_id AS confirmed_id, c.confirmed_at,
                        c.not_on_provider_at, c.not_on_provider_folder,
                        EXISTS (SELECT 1 FROM metadataprovider_titles f
                                 WHERE f.media_title_id = mt.id AND ' . $missing['failed']->sql . ' AND f.failed_at IS NOT NULL) AS fetch_failed
                   FROM media_titles mt
                   LEFT JOIN "runtime"."metadataprovider_match_attempts" a ON a.media_title_id = mt.id AND a.connection_id = ' . $connection . '
                   LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = mt.id AND c.service = ' . $choiceService . '
                  WHERE ' . $missing['where']->sql,
                [
                    ...$missing['where']->bindings,
                    ...$missing['failed']->bindings,
                    $connection    => [$connectionIds[0], SQLITE3_INTEGER],
                    $choiceService => [$service, SQLITE3_TEXT],
                ],
            );
        }
        $union = SqlFragment::merge(' UNION ALL ', ...$selects);
        $rows = $this->runner->fetchAll(
            'SELECT * FROM (' . $union->sql . ')
              ORDER BY title COLLATE NOCASE, id, connection_id
              LIMIT :limit OFFSET :offset',
            [
                ...$union->bindings,
                ':limit'  => [$limit, SQLITE3_INTEGER],
                ':offset' => [$offset, SQLITE3_INTEGER],
            ],
            match (true) {
                $hidden => 'metadata provider hidden titles page', $matched => 'metadata provider matched titles page', default => 'metadata provider missing titles page',
            },
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $state = RowCast::nullableString($row['attempt_state'] ?? null);
            $out[] = [
                'connectionId'        => RowCast::int($row['connection_id'] ?? null),
                'mediaTitleId'        => RowCast::int($row['id'] ?? null),
                'kind'                => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
                'title'               => RowCast::string($row['title'] ?? null),
                'titlePath'           => RowCast::string($row['title_path'] ?? null),
                'year'                => RowCast::nullableInt($row['release_year'] ?? null),
                'ids'                 => self::titleIds($row),
                'attemptState'        => $state === null ? null : MetadataProviderMatchState::tryFrom($state),
                'fetchFailed'         => RowCast::int($row['fetch_failed'] ?? null) === 1,
                'confirmedId'         => RowCast::nullableString($row['confirmed_at'] ?? null) === null ? '' : RowCast::string($row['confirmed_id'] ?? null),
                'notOnProviderFolder' => RowCast::nullableString($row['not_on_provider_at'] ?? null) === null ? null : RowCast::string($row['not_on_provider_folder'] ?? null),
            ];
        }

        return Result::successWithArray($out, $matched ? 'Matched titles read.' : 'Missing titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: non-empty-list<int>, 1: list<MediaKind>}> $specs Each provider type's connections and the kinds asked about.
     * @param array<string, string> $ownSchemes
     * @param string $only One of the `ONLY_` reasons, which counts only the missing titles of that reason, or '' for every one.
     * @param bool $matched Counts the titles each provider type holds a fetched row for in place of those it lacks.
     * @return Result<int>
     */
    private function missingTotal(array $specs, bool $hidden, ?TitleSearch $search, array $ownSchemes, string $only = '', bool $matched = false): Result
    {
        $allocator = new SqlPlaceholderAllocator('missing');
        $total = 0;
        foreach ($specs as $service => [$connectionIds, $kinds]) {
            $ownScheme = $ownSchemes[$service] ?? '';
            $from = new SqlFragment('media_titles mt', []);
            if ($matched) {
                $where = self::matchedCounted($service, $connectionIds, $kinds, $allocator, $search, $ownScheme);
            } elseif ($hidden || $only === self::ONLY_NOT_FOUND) {
                // A person hides a few titles and the matcher finds nothing for a few, so these
                // counts start from those titles and look each one up, see notFoundFrom().
                $where = self::missing($service, $connectionIds, $kinds, $hidden, $allocator, $search, $ownScheme, $only)['where'];
                $from = $hidden ? $from : self::notFoundFrom($connectionIds[0], $allocator);
            } else {
                $where = self::missingCounted($service, $connectionIds, $kinds, $allocator, $search, $ownScheme);
                $where = $only === '' ? $where : SqlFragment::merge('', $where, self::onlyWhere($only, $service, $connectionIds, $allocator));
            }
            /* sql-identifier: the FROM clause and the condition are literal SQL of this class over bound values */
            $count = $this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM ' . $from->sql . ' WHERE ' . $where->sql,
                [...$from->bindings, ...$where->bindings],
                match (true) {
                    $hidden => 'metadata provider hidden titles count', $matched => 'metadata provider matched titles count',
                    $only !== '' => 'metadata provider missing titles count by reason', default => 'metadata provider missing titles count',
                },
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return $count;
            }
            $total += $count->getValue();
        }

        return Result::successWithInt($total, $matched ? 'Matched titles counted.' : 'Missing titles counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The condition on attempt `a` and title `mt` of a title waiting in Metadata Matches, or null
     * when no connection names a kind. A search keeps only the titles it finds by name, year,
     * folder, or ID.
     *
     * @param array<int, list<MediaKind>> $kindsByConnection
     */
    private static function waiting(array $kindsByConnection, ?TitleSearch $search): ?SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator('review_scope');
        $scopes = [];
        foreach ($kindsByConnection as $connectionId => $kinds) {
            $titleKinds = self::titleKinds($kinds);
            if ($titleKinds === []) {
                continue;
            }
            $connection = $allocator->next();
            $in = SqlFragment::inList('mt.kind', $titleKinds, $allocator);
            $scopes[] = new SqlFragment('(a.connection_id = ' . $connection . ' AND ' . $in->sql . ')', [$connection => [$connectionId, SQLITE3_INTEGER], ...$in->bindings]);
        }
        if ($scopes === []) {
            return null;
        }
        $scope = SqlFragment::merge(' OR ', ...$scopes);
        $searched = $search?->condition('mt', $allocator->next());

        return new SqlFragment(
            'a.state = :state AND (' . $scope->sql . ')' . ($searched === null ? '' : ' AND ' . $searched->sql) . '
                AND NOT EXISTS (SELECT 1 FROM metadataprovider_titles r
                                 WHERE r.media_title_id = a.media_title_id AND r.connection_id = a.connection_id
                                   AND r.fetched = 1)
                AND NOT EXISTS (SELECT 1 FROM connections hc
                                  JOIN metadataprovider_title_choices h ON h.media_title_id = a.media_title_id AND h.service = hc.type
                                 WHERE hc.id = a.connection_id AND h.hidden_at IS NOT NULL)',
            [':state' => [MetadataProviderMatchState::Review->value, SQLITE3_TEXT], ...$scope->bindings, ...($searched->bindings ?? [])],
        );
    }

    /**
     * The condition on title `mt` of a title no connection holds a fetched row for, hidden for
     * the provider type or not as asked, and the condition on row `f` that it belongs to one of
     * the connections.
     *
     * Hidden reads the hidden choices first and looks each title up by id, because a person
     * hides a few titles of many. Checking every title for a hidden choice would scan all of
     * `media_titles`, about 7 ms over 14,000 titles against 0.9 ms this way.
     *
     * A search keeps only the titles the search finds by name, year, folder, or ID, and `$only`
     * keeps only the missing titles of one reason, as {@see self::onlyWhere()} says.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     * @return array{where: SqlFragment, failed: SqlFragment}
     */
    private static function missing(string $service, array $connectionIds, array $kinds, bool $hidden, SqlPlaceholderAllocator $allocator, ?TitleSearch $search, string $ownScheme = '', string $only = ''): array
    {
        $onlySql = $only === '' ? null : self::onlyWhere($only, $service, $connectionIds, $allocator);
        $searched = $search?->condition('mt', $allocator->next());
        $in = SqlFragment::inList('mt.kind', self::titleKinds($kinds), $allocator);
        $fetched = SqlFragment::inList('r.connection_id', $connectionIds, $allocator);
        $hiddenService = $allocator->next();
        $hiddenSql = $hidden
            ? 'mt.id IN (SELECT h.media_title_id FROM metadataprovider_title_choices h
                          WHERE h.service = ' . $hiddenService . ' AND h.hidden_at IS NOT NULL)'
            : 'NOT EXISTS (SELECT 1 FROM metadataprovider_title_choices h
                            WHERE h.media_title_id = mt.id AND h.service = ' . $hiddenService . ' AND h.hidden_at IS NOT NULL)';

        // A match a person confirmed whose record the provider answered it no longer holds is
        // listed although its row keeps the facts of an earlier fetch.
        $gone = self::gone($service, $connectionIds, $allocator, $ownScheme);

        return [
            'where' => new SqlFragment(
                $in->sql . ' AND (NOT EXISTS (SELECT 1 FROM metadataprovider_titles r
                                            WHERE r.media_title_id = mt.id AND ' . $fetched->sql . ' AND r.fetched = 1)' . ($gone->sql ?? '') . ')
                    AND ' . $hiddenSql . ($searched === null ? '' : ' AND ' . $searched->sql) . ($onlySql->sql ?? ''),
                [...$in->bindings, ...$fetched->bindings, ...($gone->bindings ?? []), $hiddenService => [$service, SQLITE3_TEXT], ...($searched->bindings ?? []), ...($onlySql->bindings ?? [])],
            ),
            'failed' => SqlFragment::inList('f.connection_id', $connectionIds, $allocator),
        ];
    }

    /**
     * The condition on title `mt` of a title {@see self::missing()} counts, unhidden, for a count
     * over every title. A count reads each title of the kinds, about 46,000 on a large library, so it
     * reads the titles the provider type holds a fetched row for, the confirmed matches whose record
     * is gone, and the hidden titles once each as a list, from the index of fetched rows that V292
     * makes, where a page looks each title up in them. The `+` before `mt.id` keeps SQLite from
     * reading the titles by their key from the list, which reads a row of `media_titles` for each,
     * and has it read the kind of each title from an index instead.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     */
    private static function missingCounted(string $service, array $connectionIds, array $kinds, SqlPlaceholderAllocator $allocator, ?TitleSearch $search, string $ownScheme): SqlFragment
    {
        $searched = $search?->condition('mt', $allocator->next());
        $in = SqlFragment::inList('mt.kind', self::titleKinds($kinds), $allocator);
        $fetched = self::fetchedIds($connectionIds, $allocator);
        $gone = self::goneIds($service, $connectionIds, $allocator, $ownScheme);
        $hiddenService = $allocator->next();

        return new SqlFragment(
            $in->sql . ' AND (+mt.id NOT IN (' . $fetched->sql . ')' . ($gone === null ? '' : ' OR +mt.id IN (' . $gone->sql . ')') . ')
                AND +mt.id NOT IN (SELECT h.media_title_id FROM metadataprovider_title_choices h
                                    WHERE h.service = ' . $hiddenService . ' AND h.hidden_at IS NOT NULL)' . ($searched === null ? '' : ' AND ' . $searched->sql),
            [...$in->bindings, ...$fetched->bindings, ...($gone->bindings ?? []), $hiddenService => [$service, SQLITE3_TEXT], ...($searched->bindings ?? [])],
        );
    }

    /**
     * The condition on title `mt` of a title {@see self::matched()} lists, for a count, which reads
     * the fetched rows and the confirmed matches whose record is gone once each, as
     * {@see self::missingCounted()} does.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     */
    private static function matchedCounted(string $service, array $connectionIds, array $kinds, SqlPlaceholderAllocator $allocator, ?TitleSearch $search, string $ownScheme): SqlFragment
    {
        $searched = $search?->condition('mt', $allocator->next());
        $in = SqlFragment::inList('mt.kind', self::titleKinds($kinds), $allocator);
        $fetched = self::fetchedIds($connectionIds, $allocator);
        $gone = self::goneIds($service, $connectionIds, $allocator, $ownScheme);

        return new SqlFragment(
            $in->sql . ' AND +mt.id IN (' . $fetched->sql . ')' . ($gone === null ? '' : ' AND +mt.id NOT IN (' . $gone->sql . ')') . ($searched === null ? '' : ' AND ' . $searched->sql),
            [...$in->bindings, ...$fetched->bindings, ...($gone->bindings ?? []), ...($searched->bindings ?? [])],
        );
    }

    /**
     * The titles the connections hold a fetched row for, one statement for each connection, so each
     * reads its own range of the index of fetched rows, where a list of connections has SQLite read
     * every row of the table.
     *
     * @param non-empty-list<int> $connectionIds
     */
    private static function fetchedIds(array $connectionIds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $parts = [];
        foreach ($connectionIds as $connectionId) {
            $connection = $allocator->next();
            $parts[] = new SqlFragment(
                'SELECT r.media_title_id FROM metadataprovider_titles r WHERE r.connection_id = ' . $connection . ' AND r.fetched = 1',
                [$connection => [$connectionId, SQLITE3_INTEGER]],
            );
        }

        return SqlFragment::merge(' UNION ALL ', ...$parts);
    }

    /**
     * The titles of the confirmed matches whose record the provider answered it no longer holds,
     * which {@see self::gone()} finds for one title, or null without the provider type's own id
     * scheme.
     *
     * @param non-empty-list<int> $connectionIds
     */
    private static function goneIds(string $service, array $connectionIds, SqlPlaceholderAllocator $allocator, string $ownScheme): ?SqlFragment
    {
        if ($ownScheme === '') {
            return null;
        }
        $absent = SqlFragment::inList('x.connection_id', $connectionIds, $allocator);
        $goneService = $allocator->next();
        $goneScheme = $allocator->next();

        return new SqlFragment(
            'SELECT g.media_title_id FROM metadataprovider_title_choices g
               JOIN media_titles gm ON gm.id = g.media_title_id
               JOIN "runtime"."metadataprovider_conversion_absences" x
                 ON ' . $absent->sql . ' AND x.conversion_key = gm.kind || \':\' || ' . $goneScheme . ' || \':\' || g.provider_id
              WHERE g.service = ' . $goneService . ' AND g.confirmed_at IS NOT NULL',
            [...$absent->bindings, $goneService => [$service, SQLITE3_TEXT], $goneScheme => [$ownScheme, SQLITE3_TEXT]],
        );
    }

    /**
     * The titles of the first connection's attempts that found nothing, each with its title, for the
     * count of {@see self::ONLY_NOT_FOUND}. The matcher finds nothing for a few titles of many, so the
     * count starts from them, where SQLite, given the state as a bound value, would read every title
     * and look each one up. An attempt is unique for its connection and title, so each title is
     * counted once, and {@see self::onlyWhere()} keeps the same titles.
     */
    private static function notFoundFrom(int $connectionId, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $connection = $allocator->next();
        $state = $allocator->next();

        return new SqlFragment(
            '"runtime"."metadataprovider_match_attempts" nfa CROSS JOIN media_titles mt ON mt.id = nfa.media_title_id
              AND nfa.connection_id = ' . $connection . ' AND nfa.state = ' . $state,
            [$connection => [$connectionId, SQLITE3_INTEGER], $state => [MetadataProviderMatchState::NotFound->value, SQLITE3_TEXT]],
        );
    }

    /**
     * The condition on title `mt` of a title a connection of the provider type holds a fetched row
     * for, of the given kinds, whose confirmed record the provider still holds, and the condition
     * on row `f` that it belongs to one of the connections. It is every title of those kinds that
     * {@see self::missing()} leaves out, hidden or not.
     *
     * @param non-empty-list<int> $connectionIds
     * @param list<MediaKind> $kinds
     * @return array{where: SqlFragment, failed: SqlFragment}
     */
    private static function matched(string $service, array $connectionIds, array $kinds, SqlPlaceholderAllocator $allocator, ?TitleSearch $search, string $ownScheme = ''): array
    {
        $searched = $search?->condition('mt', $allocator->next());
        $in = SqlFragment::inList('mt.kind', self::titleKinds($kinds), $allocator);
        $fetched = SqlFragment::inList('r.connection_id', $connectionIds, $allocator);
        $gone = self::gone($service, $connectionIds, $allocator, $ownScheme);

        return [
            'where' => new SqlFragment(
                $in->sql . ' AND EXISTS (SELECT 1 FROM metadataprovider_titles r
                                         WHERE r.media_title_id = mt.id AND ' . $fetched->sql . ' AND r.fetched = 1)'
                    . ($gone === null ? '' : ' AND NOT (0' . $gone->sql . ')') . ($searched === null ? '' : ' AND ' . $searched->sql),
                [...$in->bindings, ...$fetched->bindings, ...($gone->bindings ?? []), ...($searched->bindings ?? [])],
            ),
            'failed' => SqlFragment::inList('f.connection_id', $connectionIds, $allocator),
        ];
    }

    /**
     * The condition, led by ` OR `, on title `mt` of a match a person confirmed whose record the
     * provider answered it no longer holds, or null without the provider type's own id scheme.
     *
     * @param non-empty-list<int> $connectionIds
     */
    private static function gone(string $service, array $connectionIds, SqlPlaceholderAllocator $allocator, string $ownScheme): ?SqlFragment
    {
        if ($ownScheme === '') {
            return null;
        }
        $absent = SqlFragment::inList('x.connection_id', $connectionIds, $allocator);
        $goneService = $allocator->next();
        $goneScheme = $allocator->next();

        return new SqlFragment(
            ' OR EXISTS (SELECT 1 FROM metadataprovider_title_choices g
                          CROSS JOIN "runtime"."metadataprovider_conversion_absences" x
                             ON ' . $absent->sql . ' AND x.conversion_key = mt.kind || \':\' || ' . $goneScheme . ' || \':\' || g.provider_id
                         WHERE g.media_title_id = mt.id AND g.service = ' . $goneService . ' AND g.confirmed_at IS NOT NULL)',
            [...$absent->bindings, $goneService => [$service, SQLITE3_TEXT], $goneScheme => [$ownScheme, SQLITE3_TEXT]],
        );
    }

    /**
     * The extra condition on title `mt` that keeps only the missing titles of one reason, in the
     * order of precedence a Missing view's badge follows: a person's decision first, then a failed
     * fetch, then the matcher's last attempt. A decision is a confirmed match or a mark of not on
     * the provider under any folder name.
     *
     * {@see self::ONLY_NOT_FOUND} keeps the titles whose last attempt on the first connection found
     * nothing and no fetch failed, and {@see self::ONLY_FETCH_FAILED} the titles a fetch of failed,
     * neither of them decided.
     *
     * @param non-empty-list<int> $connectionIds
     */
    private static function onlyWhere(string $only, string $service, array $connectionIds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $decidedService = $allocator->next();
        $failedRow = SqlFragment::inList('nf.connection_id', $connectionIds, $allocator);
        $failed = 'EXISTS (SELECT 1 FROM metadataprovider_titles nf WHERE nf.media_title_id = mt.id AND ' . $failedRow->sql . ' AND nf.failed_at IS NOT NULL)';
        $undecided = ' AND NOT EXISTS (SELECT 1 FROM metadataprovider_title_choices nd
                                        WHERE nd.media_title_id = mt.id AND nd.service = ' . $decidedService . '
                                          AND (nd.confirmed_at IS NOT NULL OR nd.not_on_provider_at IS NOT NULL))';
        $bindings = [$decidedService => [$service, SQLITE3_TEXT], ...$failedRow->bindings];
        if ($only === self::ONLY_FETCH_FAILED) {
            return new SqlFragment(' AND ' . $failed . $undecided, $bindings);
        }
        $attemptConnection = $allocator->next();
        $attemptState = $allocator->next();

        return new SqlFragment(
            ' AND mt.id IN (SELECT na.media_title_id FROM "runtime"."metadataprovider_match_attempts" na
                             WHERE na.connection_id = ' . $attemptConnection . ' AND na.state = ' . $attemptState . ')
              AND NOT ' . $failed . $undecided,
            [...$bindings, $attemptConnection => [$connectionIds[0], SQLITE3_INTEGER], $attemptState => [MetadataProviderMatchState::NotFound->value, SQLITE3_TEXT]],
        );
    }

    /**
     * The `media_titles.kind` values of the movie and series kinds given.
     *
     * @param list<MediaKind> $kinds
     * @return list<string>
     */
    private static function titleKinds(array $kinds): array
    {
        $out = [];
        foreach ($kinds as $kind) {
            if ($kind !== MediaKind::Music) {
                $out[] = $kind->titleKind();
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The name, folder, year, kind, and IDs of each of these titles, for the rows of Only on TVDB or TMDB
     * on Compare Providers, which draw each title as Title Matching does. A title that is gone is
     * left out.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<list<array{mediaTitleId: int, kind: ?MediaKind, title: string, titlePath: string, year: ?int, ids: array<string, string>}>>
     */
    public function titlesOf(array $mediaTitleIds): Result
    {
        if ($mediaTitleIds === []) {
            return Result::successWithArray([], 'No title to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::inList('id', $mediaTitleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the list is bound */
            'SELECT id, kind, title, title_path, release_year, tmdb_id, tvdb_id, imdb_id FROM media_titles WHERE ' . $in->sql . ' ORDER BY id',
            $in->bindings,
            'metadata provider titles of a page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static function (array $row): array {
            $year = RowCast::int($row['release_year'] ?? null);

            return [
                'mediaTitleId' => RowCast::int($row['id'] ?? null),
                'kind'         => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
                'title'        => RowCast::string($row['title'] ?? null),
                'titlePath'    => RowCast::string($row['title_path'] ?? null),
                'year'         => $year > 0 ? $year : null,
                'ids'          => self::titleIds($row),
            ];
        }, $rows->getValue()), 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids one title holds, keyed by column, blanks left out, and none for a title that is gone.
     *
     * @return Result<array<string, string>>
     */
    public function heldIds(int $mediaTitleId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT tmdb_id, tvdb_id, imdb_id FROM media_titles WHERE id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'metadata provider title ids',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? [];

        return Result::successWithArray($row === [] ? [] : self::titleIds($row), 'Title IDs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One title's name, year, and kind as Tabularr holds them, which the row of Metadata Matches
     * compares with a record a person confirms, or an empty array for a title that is gone.
     *
     * @return Result<array{title: string, year: ?int, kind: string}|array{}>
     */
    public function heldTitle(int $mediaTitleId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT title, release_year, kind FROM media_titles WHERE id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'metadata provider title name',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? null;
        $year = $row === null ? 0 : RowCast::int($row['release_year'] ?? null);

        return Result::successWithArray(
            $row === null ? [] : ['title' => RowCast::string($row['title'] ?? null), 'year' => $year > 0 ? $year : null, 'kind' => RowCast::string($row['kind'] ?? null)],
            'Title name read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids a title holds, keyed by column, blanks left out.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function titleIds(array $row): array
    {
        $ids = [];
        foreach (['tmdb_id', 'tvdb_id', 'imdb_id'] as $column) {
            $id = trim(RowCast::string($row[$column] ?? null));
            if ($id !== '' && $id !== '0') {
                $ids[$column] = $id;
            }
        }

        return $ids;
    }

    /**
     * Deletes every attempt in review made before the instant with its candidates, which hold
     * the provider's names, posters and overviews, so the title is searched again.
     *
     * @return Result<int> titles whose attempt was deleted
     */
    public function deleteReviewBefore(string $instant): Result
    {
        $bindings = [
            ':state'   => [MetadataProviderMatchState::Review->value, SQLITE3_TEXT],
            ':instant' => [$instant, SQLITE3_TEXT],
        ];
        $candidates = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_match_candidates"
              WHERE (connection_id, media_title_id) IN (
                    SELECT connection_id, media_title_id FROM "runtime"."metadataprovider_match_attempts"
                     WHERE state = :state AND attempted_at < :instant)',
            $bindings,
            'delete expired review candidates',
            LogCategory::forClass(self::class),
        );
        if ($candidates->isFailure()) {
            return $candidates;
        }

        return $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_match_attempts" WHERE state = :state AND attempted_at < :instant',
            $bindings,
            'delete expired review attempts',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes every attempt and candidate of a connection, as removing it does.
     *
     * @return Result<null>
     */
    public function purgeConnection(int $connectionId): Result
    {
        return $this->atomically(function () use ($connectionId): Result {
            foreach (['metadataprovider_match_candidates', 'metadataprovider_match_attempts'] as $table) {
                $deleted = $this->runner->execute(
                    /* sql-identifier: $table is one of two literal table names */
                    'DELETE FROM "runtime"."' . $table . '" WHERE connection_id = :connection_id',
                    [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                    'purge metadata provider matches',
                    LogCategory::forClass(self::class),
                );
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }

            /** @var Result<null> */
            return Result::success('Matches purged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'purge metadata provider matches');
    }

    /**
     * @param list<int> $titleIds
     * @return Result<null>
     */
    private function clearCandidates(int $connectionId, array $titleIds): Result
    {
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."metadataprovider_match_candidates" WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'clear metadata provider match candidates',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Candidates cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
