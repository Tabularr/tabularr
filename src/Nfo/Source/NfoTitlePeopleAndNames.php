<?php

declare(strict_types=1);

namespace App\Nfo\Source;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\PeopleRepository;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\Nfo\Reading\NfoLimits;

/**
 * Gives a title and its episodes the people their NFO files hold, and the title its other names, and
 * takes them back once the file no longer speaks for it.
 *
 * The people fill a title or an episode no other source credits. The original, English, and local titles
 * join the names a search finds the title by.
 *
 * @phpstan-import-type NfoCredit from PeopleRepository
 */
class NfoTitlePeopleAndNames
{
    /** The kinds of credit, which are the roles they are stored under. */
    private const array ROLES = ['actor', 'director', 'writer', 'producer', 'crew'];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly PeopleRepository $people,
        private readonly TitleNameRepository $names,
        private readonly MediaWriteTransaction $transaction,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Brings the titles in step with their NFO files. A title with no file, and nothing of one, is
     * not touched.
     *
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes every title and episode whose people changed.
     * @return Result<null>
     */
    public function apply(array $titleIds, ?ChangedRows $changes = null): Result
    {
        $pending = ['entries' => [], 'credits' => 0];
        foreach (array_chunk($titleIds, 400) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the fragment's column is a literal of this class */
                self::titlesSql($in->sql),
                [...$in->bindings, ':series' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
                'nfoPeopleAndNames',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['id'] ?? null);
                $named = $this->writeNames($titleId, self::namesOf($row));
                if ($named->isFailure()) {
                    return $named;
                }
                $credited = $this->people->replaceNfoTitlePeople($titleId, self::creditsOf(RowCast::nullableString($row['people_json'] ?? null)), DbClock::now());
                if ($credited->isFailure()) {
                    return $credited;
                }
                if ($credited->getValue()) {
                    $changes?->title($titleId);
                }
                $entries = ($row['kind'] ?? null) === MediaKind::Series->titleKind() ? $this->applyEntries($titleId, $pending, $changes) : $credited;
                if ($entries->isFailure()) {
                    return $entries;
                }
            }
        }

        $written = $this->writeEntries($pending, $changes);

        return $written->isFailure() ? $written : Result::success('NFO people and names applied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The read of the given titles that have a file that speaks for them, or something of one.
     *
     * The `+` keeps the planner from seeking the provider's index of `media_title_people` for the
     * source, because that index holds every NFO credit of the library under one value. A first
     * scan has no statistics for that table yet, and the planner then prefers that index to the
     * seek by title and reads every NFO credit once per title. The names have an index of the
     * title and the source together, and the episodes' people have no index of the source, so
     * neither needs the `+`.
     *
     * @param string $titleIn the titles, as a condition on `mt.id`
     */
    private static function titlesSql(string $titleIn): string
    {
        return 'SELECT mt.id, mt.kind, mt.title AS main_title, nt.original_title, nt.english_title, nt.local_title, nt.people_json
                   FROM media_titles mt
                   LEFT JOIN nfo_titles nt ON nt.media_title_id = mt.id AND nt.is_winner = 1
                  WHERE ' . $titleIn . ' AND (nt.id IS NOT NULL
                     OR (mt.kind = :series AND (EXISTS (SELECT 1 FROM nfo_entries ne WHERE ne.media_title_id = mt.id)
                         OR EXISTS (SELECT 1 FROM media_entries me CROSS JOIN media_entry_people mep ON mep.media_entry_id = me.id
                                     WHERE me.media_title_id = mt.id AND mep.provider_connection_id = 0)))
                     OR EXISTS (SELECT 1 FROM media_title_names n WHERE n.media_title_id = mt.id AND n.connection_id IS NULL)
                     OR EXISTS (SELECT 1 FROM media_title_people p WHERE p.media_title_id = mt.id AND +p.provider_connection_id = 0))';
    }

    /**
     * Brings the people of a series' episodes in step with the files that speak for them. The episodes whose
     * people differ wait in `$pending` until there are enough of them for a transaction.
     *
     * @param array{entries: array<int, list<NfoCredit>>, credits: int} $pending
     * @return Result<null>
     */
    private function applyEntries(int $titleId, array &$pending, ?ChangedRows $changes): Result
    {
        $entries = $this->runner->fetchColumnList(
            'SELECT media_entry_id FROM nfo_entries WHERE media_title_id = :title AND is_winner = 1 AND people_json IS NOT NULL
             UNION SELECT me.id FROM media_entries me CROSS JOIN media_entry_people mep ON mep.media_entry_id = me.id AND mep.provider_connection_id = 0
              WHERE me.media_title_id = :title',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'episodesOfNfoPeople',
            LogCategory::forClass(self::class),
        );
        if ($entries->isFailure()) {
            return $entries;
        }
        foreach (array_chunk($entries->getValue(), SettingsRegistry::NFO_PEOPLE_ENTRY_CHUNK) as $chunk) {
            $in = SqlFragment::inList('media_entry_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_entry_id, people_json FROM nfo_entries WHERE is_winner = 1 AND ' . $in->sql,
                $in->bindings,
                'nfoPeopleOfEpisodes',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $said = array_column($rows->getValue(), 'people_json', 'media_entry_id');
            $credits = [];
            $bytes = 0;
            foreach ($chunk as $index => $entryId) {
                $json = RowCast::nullableString($said[$entryId] ?? null);
                $credits[$entryId] = self::creditsOf($json);
                $bytes += strlen((string) $json);
                // A file may hold thousands of people, which take far more memory than its bytes.
                if ($bytes < NfoLimits::FILE_BYTES && $index < count($chunk) - 1) {
                    continue;
                }
                $compared = $this->compareEntries($credits, $pending, $changes);
                if ($compared->isFailure()) {
                    return $compared;
                }
                $credits = [];
                $bytes = 0;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * @param array<int, list<NfoCredit>> $credits
     * @param array{entries: array<int, list<NfoCredit>>, credits: int} $pending
     * @return Result<null>
     */
    private function compareEntries(array $credits, array &$pending, ?ChangedRows $changes): Result
    {
        $changed = $this->people->changedNfoEntryPeople($credits);
        if ($changed->isFailure()) {
            return $changed;
        }
        $pending['entries'] += $changed->getValue();
        // An episode that only loses its people is one row of the write as well.
        $pending['credits'] += array_sum(array_map(static fn(array $held): int => max(1, count($held)), $changed->getValue()));

        return $pending['credits'] < SettingsRegistry::NFO_PEOPLE_WRITE_CREDITS ? Result::success('', LogLevel::Debug) : $this->writeEntries($pending, $changes);
    }

    /**
     * Writes the people of the waiting episodes, and lets none wait any more.
     *
     * @param array{entries: array<int, list<NfoCredit>>, credits: int} $pending
     * @return Result<null>
     */
    private function writeEntries(array &$pending, ?ChangedRows $changes): Result
    {
        $written = $pending['entries'] === [] ? Result::success('', LogLevel::Debug) : $this->people->replaceNfoEntryPeople($pending['entries'], DbClock::now());
        if ($written->isFailure()) {
            return $written;
        }
        foreach (array_keys($pending['entries']) as $entryId) {
            $changes?->entry($entryId);
        }
        $pending = ['entries' => [], 'credits' => 0];

        return $written;
    }

    /**
     * @param list<TitleName> $names
     * @return Result<bool>
     */
    private function writeNames(int $titleId, array $names): Result
    {
        $held = $this->names->holdsNames($titleId, null, $names);
        if ($held->isFailure() || $held->getValue()) {
            return $held;
        }
        $written = $this->transaction->run(fn(): Result => $this->names->replaceNames($titleId, null, $names));

        return $written instanceof Result ? $written : Result::databaseFailure('The names an NFO file gives were not written.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, mixed> $row
     * @return list<TitleName>
     */
    private static function namesOf(array $row): array
    {
        $names = [];
        foreach (['original_title' => TitleNameKind::Original, 'english_title' => TitleNameKind::Alternate, 'local_title' => TitleNameKind::Alternate] as $column => $kind) {
            $names[] = new TitleName($kind, RowCast::string($row[$column] ?? null));
        }

        return TitleName::distinct($names, RowCast::nullableString($row['main_title'] ?? null));
    }

    /**
     * The credits of a file, each person once in a role. A crew member's jobs are named together.
     *
     * @return list<NfoCredit>
     */
    private static function creditsOf(?string $peopleJson): array
    {
        $decoded = $peopleJson === null ? null : Json::decodeValue($peopleJson, $problem);
        $credits = [];
        $jobs = [];
        foreach (self::ROLES as $role) {
            $people = is_array($decoded) ? $decoded[$role] ?? [] : [];
            foreach (is_array($people) ? $people : [] as $person) {
                $name = is_array($person) && is_string($person['name'] ?? null) ? trim($person['name']) : '';
                $key = $role . "\x1F" . strtolower($name);
                if ($name === '' || !is_array($person)) {
                    continue;
                }
                $says = is_string($person['role'] ?? null) ? trim($person['role']) : '';
                $says = $says === '' ? null : $says;
                if ($role === 'crew' && $says !== null) {
                    $jobs[$key][$says] = $says;
                }
                $credits[$key] ??= ['name' => $name, 'role_kind' => $role, 'character_name' => $role === 'actor' ? $says : null, 'job' => null];
            }
        }

        return array_values(array_map(
            static fn(array $credit, string $key): array => ['job' => isset($jobs[$key]) ? implode(', ', $jobs[$key]) : null] + $credit,
            $credits,
            array_keys($credits),
        ));
    }
}
