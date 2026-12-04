<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;

/**
 * Says which person each `artist.nfo` speaks of: the one with its MusicBrainz ID, else the one
 * performer of its name, else nobody. A file changes no person.
 *
 * The people of an album come from tags a scan reads after the file, and go with them, so every file
 * is asked again. A row is written only where its answer changed. Of several files of one person, one
 * joined by ID speaks before one joined by name, then the one higher up, and then the first by path. So
 * the artist's own file speaks before one in an album's folder. Files joined by one name
 * whose IDs differ are of several artists, and join nobody.
 *
 * What is written is asked again under the write lock, because another process may have joined the
 * files or removed a person since.
 *
 * @phpstan-type Answer array{person: int|null, kind: string, winner: bool}
 */
class NfoArtistJoin
{
    private const string PERFORMS = "(EXISTS (SELECT 1 FROM media_title_people t WHERE t.person_id = p.id AND t.role_kind = 'performer')
        OR EXISTS (SELECT 1 FROM media_entry_people e WHERE e.person_id = p.id AND e.role_kind = 'performer'))";

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $transaction,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Joins every file again.
     *
     * @return Result<int> The files whose answer changed.
     */
    public function refresh(): Result
    {
        $found = $this->changedAnswers();
        if ($found->isFailure()) {
            return $found;
        }
        if ($found->getValue()['changed'] === []) {
            return Result::successWithInt(0, 'Every artist\'s NFO file is joined.', LogLevel::Debug);
        }
        $written = $this->transaction->run(function (): Result {
            $again = $this->changedAnswers();

            return $again->isFailure() ? $again : $this->write($again->getValue()['changed']);
        });
        if (!$written instanceof Result || $written->isFailure()) {
            return $written ?? Result::databaseFailure('The artists of NFO files could not be joined.')->withCategory(LogCategory::forClass(self::class));
        }
        ['files' => $files, 'unjoined' => $unjoined] = $found->getValue();
        $this->logger->verbose(sprintf(
            '%s read, and %s no artist.',
            CountFormatter::withNoun($files, 'artist\'s NFO file is', 'artists\' NFO files are'),
            $unjoined === 1 ? '1 joins' : CountFormatter::format($unjoined) . ' join',
        ), LogChannel::LIBRARY_SCAN);

        return $written;
    }

    /**
     * The files whose answer is another than the stored one, with how many there are in all and how
     * many join nobody.
     *
     * @return Result<array{changed: array<int, Answer>, files: int, unjoined: int}>
     */
    private function changedAnswers(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT n.id, n.person_id, n.join_kind, n.is_winner, n.musicbrainz_artist_id,
                    f.written_hash IS NOT NULL AND f.written_hash IS f.content_hash AS written
               FROM nfo_people n JOIN nfo_files f ON f.id = n.nfo_file_id
              ORDER BY length(f.file_path) - length(replace(f.file_path, '/', '')), f.file_path",
            [],
            'nfoArtists',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        if ($rows->getValue() === []) {
            return Result::successWithArray(['changed' => [], 'files' => 0, 'unjoined' => 0], '', LogLevel::Debug);
        }
        // A tag may write an ID in capitals, and the index holds it as written.
        $byId = $this->people('SELECT n.id AS file, p.id, p.musicbrainz_artist_id AS artist_id FROM nfo_people n CROSS JOIN people p ON p.musicbrainz_artist_id IN (n.musicbrainz_artist_id, upper(n.musicbrainz_artist_id))');
        if ($byId->isFailure()) {
            return $byId;
        }
        $byName = $this->people('SELECT n.id AS file, p.id, p.musicbrainz_artist_id AS artist_id FROM nfo_people n CROSS JOIN people p ON p.name = n.name COLLATE NOCASE WHERE ' . self::PERFORMS);
        if ($byName->isFailure()) {
            return $byName;
        }
        $answers = [];
        $named = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $artistId = RowCast::nullableString($row['musicbrainz_artist_id'] ?? null);
            $answer = self::answer($artistId, RowCast::int($row['written'] ?? null) === 1, $byId->getValue()[$id] ?? [], $byName->getValue()[$id] ?? []);
            $answers[$id] = $answer;
            if ($answer['person'] !== null && $answer['kind'] === 'name' && $artistId !== null) {
                $named[$answer['person']][$artistId] = true;
            }
        }
        $speaks = [];
        foreach ($answers as $id => ['person' => $person, 'kind' => $kind]) {
            if ($person === null) {
                continue;
            }
            if ($kind === 'name' && count($named[$person] ?? []) > 1) {
                $answers[$id] = ['person' => null, 'kind' => 'several'];
            } elseif (!isset($speaks[$person]) || ($kind === 'musicbrainz' && $answers[$speaks[$person]]['kind'] === 'name')) {
                $speaks[$person] = $id;
            }
        }
        $changed = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $answer = $answers[$id];
            $answer['winner'] = $answer['person'] !== null && $speaks[$answer['person']] === $id;
            if ($answer['person'] !== RowCast::nullableInt($row['person_id'] ?? null)
                || $answer['kind'] !== RowCast::nullableString($row['join_kind'] ?? null)
                || $answer['winner'] !== (RowCast::int($row['is_winner'] ?? null) === 1)) {
                $changed[$id] = $answer;
            }
        }

        return Result::successWithArray([
            'changed'  => $changed,
            'files'    => count($answers),
            'unjoined' => count(array_filter($answers, static fn(array $answer): bool => $answer['person'] === null)),
        ], '', LogLevel::Debug);
    }

    /**
     * @param array<int, string|null> $byId the people with the file's ID, each with theirs
     * @param array<int, string|null> $byName the performers of the file's name, each with their ID
     * @return array{person: int|null, kind: string}
     */
    private static function answer(?string $artistId, bool $written, array $byId, array $byName): array
    {
        if ($written) {
            return ['person' => null, 'kind' => 'written'];
        }
        // Among people whose IDs differ in case alone, the one that is written alike is meant.
        $alike = array_filter($byId, static fn(?string $id): bool => $id === $artistId);
        $byId = $alike === [] ? $byId : $alike;
        $found = $byId === [] ? $byName : $byId;
        if (count($found) !== 1) {
            return ['person' => null, 'kind' => $found === [] ? 'unknown' : 'several'];
        }
        $person = array_key_first($found);
        $personsId = strtolower($found[$person] ?? '');
        if ($byId !== [] || ($artistId !== null && $personsId === strtolower($artistId))) {
            return ['person' => $person, 'kind' => 'musicbrainz'];
        }

        return $artistId !== null && $personsId !== ''
            ? ['person' => null, 'kind' => 'other_id']
            : ['person' => $person, 'kind' => 'name'];
    }

    /** @return Result<array<int, array<int, string|null>>> The people of each file, each with their MusicBrainz ID. */
    private function people(string $sql): Result
    {
        /* sql-identifier: a literal of this class */
        $rows = $this->runner->fetchAll($sql, [], 'nfoArtistPeople', LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }
        $people = [];
        foreach ($rows->getValue() as $row) {
            $people[RowCast::int($row['file'] ?? null)][RowCast::int($row['id'] ?? null)] = RowCast::nullableString($row['artist_id'] ?? null);
        }

        return Result::successWithArray($people, '', LogLevel::Debug);
    }

    /**
     * Writes the answers inside the caller's transaction.
     *
     * @param array<int, Answer> $changed
     * @return Result<int>
     */
    private function write(array $changed): Result
    {
        // Each gives its win up first, because an index holds one winner at a time.
        foreach ([false, true] as $wins) {
            foreach ($changed as $id => $answer) {
                if ($wins && !$answer['winner']) {
                    continue;
                }
                $set = $this->runner->execute(
                    'UPDATE nfo_people SET person_id = :person, join_kind = :kind, is_winner = :winner WHERE id = :id',
                    [
                        ':id'     => [$id, SQLITE3_INTEGER],
                        ':person' => [$answer['person'], $answer['person'] === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                        ':kind'   => [$answer['kind'], SQLITE3_TEXT],
                        ':winner' => [$wins ? 1 : 0, SQLITE3_INTEGER],
                    ],
                    'joinNfoArtist',
                    LogCategory::forClass(self::class),
                );
                if ($set->isFailure()) {
                    return $set;
                }
            }
        }

        return Result::successWithInt(count($changed), 'Artists of NFO files joined.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
