<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Merge;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\TitleMetadataParser;
use App\MediaServer\Repositories\MediaServerAnotherWorkRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The canonical values of a library depend on what its sources hold at the end, and not on the order
 * the sources were written in, the merges between them, a kill and a restart midway, or a merge that
 * runs twice. Each case builds a random small library twice: once in a random order of writes, deletes,
 * targeted merges, whole merges, kills, restarts, and repaid debts, and once all at once with one whole
 * merge. The two must hold the same values, and a whole merge after either must change nothing.
 *
 * The merge keeps a title, a year, and an id no source gives any more, which history alone decides, so
 * the generator never takes such a value back except by deleting its row, which owes the merge that
 * forgets it. Seeds print with a failure, and `MERGE_PROPERTY_SEED` runs one again.
 */
final class MergeOrderPropertyTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string NOW = '2026-11-25 00:00:00';

    /** The connections every case holds: two Sonarr instances, Radarr, two media servers, two providers. */
    private const array CONNECTIONS = [
        1 => 'sonarr', 2 => 'radarr', 3 => 'sonarr', 4 => 'plex', 5 => 'jellyfin', 6 => 'tmdb', 7 => 'tvdb',
    ];

    private const array NAMES = ['Alpha', 'Beta', 'The Office', 'Alpha (2001)', 'Dark', 'Ünïcode — Title', "O'Brien"];
    private const array YEARS = [null, 1999, 2001, 2001, 2024];
    private const array TVDB = [null, 100, 100, 200];
    private const array TMDB = [null, 300, 300, 400];
    private const array IMDB = [null, 'tt0000001', 'tt0000002'];
    private const array GENRES = [null, '[]', '["Drama"]', '["Comedy","Drama"]', 'not json'];
    private const array TEXTS = [null, '', 'One', 'Two', 'Three'];

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        $one = getenv('MERGE_PROPERTY_SEED');
        if (is_string($one) && $one !== '') {
            yield 'seed ' . $one => [(int) $one];

            return;
        }
        $count = (int) (getenv('MERGE_PROPERTY_SEEDS') ?: 40);
        for ($seed = 1; $seed <= $count; $seed++) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testAnyOrderOfWritesAndMergesEndsWhereOneWholeMergeDoes(int $seed): void
    {
        mt_srand($seed);
        $library = $this->library();
        $steps = $this->steps($library);

        $this->bootTheApp('merge-ordered');
        $this->seedSkeleton($library);
        $log = $this->play($steps, $library);
        $ordered = $this->snapshot();
        $again = $this->merge()->mergeAll();
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(0, $again->getValue(), "A whole merge after the ordered run changed rows. Seed {$seed}.\n{$log}\n" . $this->diff($ordered, $this->snapshot()));

        $this->bootTheApp('merge-whole');
        $this->seedSkeleton($library);
        foreach ($library['final'] as $row) {
            $this->write($row);
        }
        $whole = $this->merge()->mergeAll();
        self::assertTrue($whole->isSuccess(), $whole->getMessage());
        // A scan repays what its merge owed, such as an item the judge set aside.
        self::assertTrue($this->service(MediaTitleOwedMerges::class)->repay()->isSuccess());
        $expected = $this->snapshot();
        $twice = $this->merge()->mergeAll();
        self::assertTrue($twice->isSuccess(), $twice->getMessage());
        self::assertSame(0, $twice->getValue(), "A second whole merge changed rows. Seed {$seed}.\n" . $this->diff($expected, $this->snapshot()));

        // A title no source feeds is never merged, so one that never had a source has no First
        // Source, and one whose sources all went keeps the install's first.
        foreach ($expected['titles'] as $index => $title) {
            if ($title['first_source'] === null && isset($ordered['titles'][$index])) {
                $ordered['titles'][$index]['first_source'] = null;
            }
        }
        self::assertSame($expected, $ordered, "Seed {$seed} ended elsewhere than one whole merge.\n{$log}\n" . $this->diff($expected, $ordered));
    }

    /**
     * A random library: titles with their seasons and episodes, and the rows its sources hold at the end.
     *
     * @return array{titles: list<array{id: int, kind: string, path: string, volumes: array<int, array{number: int, entries: array<int, int>}>}>, final: array<string, array{table: string, key: string, values: array<string, mixed>}>, interim: array<string, list<array{table: string, key: string, values: array<string, mixed>}>>, gone: array<string, array{table: string, key: string, values: array<string, mixed>}>}
     */
    private function library(): array
    {
        $titles = [];
        $count = mt_rand(2, 5);
        $entryId = 0;
        $volumeId = 0;
        for ($id = 1; $id <= $count; $id++) {
            $kind = mt_rand(0, 9) < 6 ? 'series' : 'movie';
            $name = self::pick(self::NAMES);
            $folder = $name . (mt_rand(0, 3) === 0 ? ' {tvdb-' . self::pick([100, 200]) . '}' : '');
            $volumes = [];
            if ($kind === 'series') {
                foreach (range(1, mt_rand(1, 2)) as $season) {
                    $volumeId++;
                    $entries = [];
                    foreach (range(1, mt_rand(1, 3)) as $episode) {
                        $entryId++;
                        $entries[$episode] = $entryId;
                    }
                    $volumes[$volumeId] = ['number' => $season, 'entries' => $entries];
                }
            }
            $titles[] = ['id' => $id, 'kind' => $kind, 'path' => '/lib/' . ($kind === 'series' ? 'TV' : 'Movies') . '/' . $folder . ' #' . $id, 'volumes' => $volumes];
        }

        $final = [];
        $interim = [];
        $gone = [];
        foreach ($titles as $title) {
            foreach ($this->sourceRows($title) as $row) {
                $key = $row['table'] . ':' . $row['key'];
                $roll = mt_rand(0, 9);
                if ($roll < 2) {
                    // Written, merged, and deleted again, so the title must forget it.
                    $gone[$key] = $row;
                    continue;
                }
                if ($roll < 4) {
                    // An earlier answer the source gave before its last one.
                    $interim[$key] = [$this->earlier($row)];
                }
                $final[$key] = $row;
            }
            if (mt_rand(0, 3) === 0) {
                $final['choice:' . $title['id']] = ['table' => 'media_title_metadata_choices', 'key' => (string) $title['id'], 'values' => [
                    'media_title_id' => $title['id'],
                    'first_source' => self::pick(['servarr', 'plex', 'jellyfin', 'tmdb', 'tvdb', null]),
                    'use_original_title' => self::pick([0, 1, null]),
                    'chosen_at' => self::NOW,
                ]];
            }
        }

        // The lowest of two Sonarr connections wins, and a value it leaves out that the other gave
        // before is kept by design, so the winner names what the other names.
        foreach ($final as $key => $row) {
            if (!in_array($row['table'], ['mediamanager_titles', 'mediamanager_entries'], true) || $row['values']['connection_id'] !== 3) {
                continue;
            }
            $winner = str_replace('/3', '/1', $key);
            if (!isset($final[$winner])) {
                continue;
            }
            foreach (['title', 'year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'release_date'] as $column) {
                if (($final[$winner]['values'][$column] ?? null) === null && ($row['values'][$column] ?? null) !== null) {
                    $final[$winner]['values'][$column] = $row['values'][$column];
                }
            }
        }

        return ['titles' => $titles, 'final' => $final, 'interim' => $interim, 'gone' => $gone];
    }

    /**
     * Every source row a title may have.
     *
     * @param array{id: int, kind: string, path: string, volumes: array<int, array{number: int, entries: array<int, int>}>} $title
     * @return list<array{table: string, key: string, values: array<string, mixed>}>
     */
    private function sourceRows(array $title): array
    {
        $rows = [];
        $id = $title['id'];
        $managers = $title['kind'] === 'series' ? [1, 3] : [2];
        foreach ($managers as $connection) {
            if (mt_rand(0, 2) === 0) {
                continue;
            }
            $rows[] = ['table' => 'mediamanager_titles', 'key' => $id . '/' . $connection, 'values' => [
                'media_title_id' => $id, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                'remote_id' => (string) mt_rand(1, 50),
                'title' => self::pick(self::NAMES), 'year' => self::pick(self::YEARS),
                'tvdb_id' => self::pick(self::TVDB), 'tmdb_id' => self::pick(self::TMDB), 'imdb_id' => self::pick(self::IMDB),
                'status' => self::pick(['ended', 'continuing', null]), 'genres_json' => self::pick(self::GENRES),
                'studio' => self::pick(self::TEXTS), 'original_language' => self::pick(['English', 'Japanese', 'German', null]),
                'certification' => self::pick(self::TEXTS), 'original_title' => self::pick(self::TEXTS),
                'collection' => self::pick(self::TEXTS), 'duration' => self::pick([null, 0.0, 1500.0]),
                'release_date' => self::pick([null, '2001-01-02']),
                'remote_updated_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]];
            foreach ($title['volumes'] as $volume) {
                foreach ($volume['entries'] as $entryId) {
                    if (mt_rand(0, 1) === 0) {
                        $rows[] = ['table' => 'mediamanager_entries', 'key' => $entryId . '/' . $connection, 'values' => [
                            'media_entry_id' => $entryId, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                            'title' => self::pick(['Pilot', 'Episode 2', 'TBA', 'The Return', null]), 'release_date' => self::pick([null, '2001-02-03']),
                            'created_at' => self::NOW, 'updated_at' => self::NOW,
                        ]];
                    }
                }
            }
        }
        foreach ([4, 5] as $connection) {
            if (mt_rand(0, 2) === 0) {
                continue;
            }
            $rows[] = ['table' => 'mediaserver_titles', 'key' => $id . '/' . $connection, 'values' => [
                'media_title_id' => $id, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                'remote_id' => 't' . $id, 'remote_library_id' => self::serverLibrary($id), 'title' => self::pick(self::NAMES), 'year' => self::pick(self::YEARS),
                'tvdb_id' => getenv('MERGE_PROPERTY_NO_SERVER_IDS') ? null : self::pick(self::TVDB), 'tmdb_id' => getenv('MERGE_PROPERTY_NO_SERVER_IDS') ? null : self::pick(self::TMDB), 'imdb_id' => self::pick(self::IMDB),
                'genres_json' => self::pick(self::GENRES), 'studio' => self::pick(self::TEXTS), 'content_rating' => self::pick(self::TEXTS),
                'original_title' => self::pick(self::TEXTS), 'tagline' => self::pick(self::TEXTS),
                'collections_json' => self::pick([null, '[]', '["Saga"]', '["Saga","Other"]']),
                'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]];
            foreach ($title['volumes'] as $volumeId => $volume) {
                if (mt_rand(0, 1) === 0) {
                    $rows[] = ['table' => 'mediaserver_volumes', 'key' => $volumeId . '/' . $connection, 'values' => [
                        'media_volume_id' => $volumeId, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                        'remote_id' => 'v' . $volumeId, 'remote_library_id' => self::serverLibrary($id), 'title' => self::pick(['Season 1', 'Specials', 'Book One', null]),
                        'created_at' => self::NOW, 'updated_at' => self::NOW,
                    ]];
                }
                foreach ($volume['entries'] as $number => $entryId) {
                    if (mt_rand(0, 1) === 0) {
                        $rows[] = ['table' => 'mediaserver_entries', 'key' => $entryId . '/' . $connection, 'values' => [
                            'media_entry_id' => $entryId, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                            'remote_id' => 'e' . $entryId, 'remote_library_id' => self::serverLibrary($id), 'title' => self::pick(['Pilot', 'Episode ' . $number, 'The Return', null]),
                            'volume_number' => $volume['number'], 'entry_number' => $number,
                            'originally_available_at' => self::pick([null, '2001-02-04']),
                            'created_at' => self::NOW, 'updated_at' => self::NOW,
                        ]];
                    }
                }
            }
        }
        foreach ([6, 7] as $connection) {
            if (mt_rand(0, 2) === 0) {
                continue;
            }
            $rows[] = ['table' => 'metadataprovider_titles', 'key' => $id . '/' . $connection, 'values' => [
                'media_title_id' => $id, 'connection_id' => $connection, 'service' => self::CONNECTIONS[$connection],
                'provider_id' => (string) mt_rand(1, 9), 'match_kind' => self::pick(['source_id', 'folder_id', 'search', 'user']),
                'title' => self::pick(self::NAMES), 'original_title' => self::pick(self::TEXTS), 'year' => self::pick(self::YEARS),
                'tvdb_id' => self::pick(self::TVDB), 'tmdb_id' => self::pick(self::TMDB), 'imdb_id' => self::pick(self::IMDB),
                'status' => self::pick(['Ended', null]), 'genres_json' => self::pick(self::GENRES), 'studio' => self::pick(self::TEXTS),
                'origin_countries_json' => self::pick([null, '["US"]']), 'tagline' => self::pick(self::TEXTS),
                'collection' => self::pick(self::TEXTS), 'original_language' => self::pick(['en', 'ja', null]),
                'fetched_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]];
        }

        return $rows;
    }

    /**
     * The same row with other values in its descriptive columns, as a source answered before. Its
     * title, year, and ids stay, because a value of those no source gives any more is kept by design.
     * A season or an episode keeps every value no source gives any more, so its row changes only the
     * values its last answer names too.
     *
     * @param array{table: string, key: string, values: array<string, mixed>} $row
     * @return array{table: string, key: string, values: array<string, mixed>}
     */
    private function earlier(array $row): array
    {
        $kept = ['title', 'year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'media_title_id', 'media_entry_id', 'media_volume_id', 'connection_id', 'service', 'remote_id', 'remote_library_id', 'provider_id', 'match_kind'];
        $member = in_array($row['table'], ['mediamanager_entries', 'mediaserver_entries', 'mediaserver_volumes'], true);
        foreach ($row['values'] as $column => $value) {
            if ($member && ($value === null || in_array($column, ['media_entry_id', 'media_volume_id', 'connection_id', 'service', 'remote_id', 'remote_library_id', 'created_at', 'updated_at'], true))) {
                continue;
            }
            if ($member) {
                $row['values'][$column] = is_string($value) ? 'Earlier ' . $column : $value;
                continue;
            }
            if (in_array($column, $kept, true) || str_ends_with($column, '_at')) {
                continue;
            }
            $row['values'][$column] = is_string($value) || $value === null ? self::pick(['Earlier', null, '["Earlier"]']) : $value;
        }

        return $row;
    }

    /**
     * The steps of one ordered run: each interim write, final write, and write then delete, in a random
     * order, with merges, kills, restarts, and repaid debts between them.
     *
     * @param array{final: array<string, array{table: string, key: string, values: array<string, mixed>}>, interim: array<string, list<array{table: string, key: string, values: array<string, mixed>}>>, gone: array<string, array{table: string, key: string, values: array<string, mixed>}>} $library
     * @return list<array{0: string, 1?: array{table: string, key: string, values: array<string, mixed>}}>
     */
    private function steps(array $library): array
    {
        /** @var list<list<array{0: string, 1?: array{table: string, key: string, values: array<string, mixed>}}>> $chains */
        $chains = [];
        foreach ($library['final'] as $key => $row) {
            $chain = [];
            foreach ($library['interim'][$key] ?? [] as $earlier) {
                $chain[] = ['write', $earlier];
            }
            $chain[] = ['write', $row];
            $chains[] = $chain;
        }
        foreach ($library['gone'] as $row) {
            $chains[] = [['write', $row], ['delete', $row]];
        }
        shuffle($chains);

        $steps = [];
        while ($chains !== []) {
            $index = array_rand($chains);
            $steps[] = array_shift($chains[$index]);
            if ($chains[$index] === []) {
                unset($chains[$index]);
            }
            $roll = mt_rand(0, 19);
            $steps[] = match (true) {
                $roll < 5 => ['merge'],
                $roll === 5 => ['mergeAll'],
                $roll === 6 => ['kill'],
                $roll === 7 => ['restart'],
                $roll < 10 => ['repay'],
                default => ['none'],
            };
        }

        return array_values(array_filter($steps, static fn(?array $step): bool => $step !== null && $step[0] !== 'none'));
    }

    /**
     * Plays the steps as the app does them. A write owes its title a merge in memory, as a scan's
     * deferred merge does, and a delete owes it in the database, as a source's purge does. A kill loses
     * what memory held and leaves the scan's debt, which the next scan repays with a whole merge.
     *
     * @param list<array{0: string, 1?: array{table: string, key: string, values: array<string, mixed>}}> $steps
     * @param array{final: array<string, array{table: string, key: string, values: array<string, mixed>}>} $library
     */
    private function play(array $steps, array $library): string
    {
        $owed = [];
        $scanDebt = false;
        $log = '';
        foreach ($steps as $step) {
            $row = $step[1] ?? null;
            $log .= $step[0] . ($row === null ? '' : ' ' . $row['table'] . ' ' . $row['key']) . "\n";
            switch ($step[0]) {
                case 'write':
                    self::assertNotNull($row);
                    $this->write($row);
                    $owed[$this->titleOf($row)] = true;
                    break;
                case 'delete':
                    self::assertNotNull($row);
                    $titleId = $this->titleOf($row);
                    $this->db()->exec('BEGIN');
                    $this->delete($row);
                    if ($row['table'] === 'mediaserver_titles') {
                        // A server item goes in the sweep after a complete walk of its library, which
                        // wrote the seasons and episodes the library lists. The final walk stands in for it.
                        self::assertTrue($this->db()->exec(sprintf(
                            "UPDATE mediaserver_libraries SET last_walked_at = '' WHERE connection_id = %d AND remote_library_id = '%s'",
                            RowCast::int($row['values']['connection_id']),
                            RowCast::string($row['values']['remote_library_id']),
                        )));
                    }
                    self::assertTrue($this->service(MediaTitleOwedMergeRepository::class)->owe([$titleId])->isSuccess());
                    $this->db()->exec('COMMIT');
                    break;
                case 'merge':
                    if ($scanDebt) {
                        self::assertTrue($this->merge()->mergeAll()->isSuccess());
                        $scanDebt = false;
                    } elseif ($owed !== []) {
                        self::assertTrue($this->merge()->mergeTitles(array_keys($owed))->isSuccess());
                    }
                    $owed = [];
                    break;
                case 'mergeAll':
                    self::assertTrue($this->merge()->mergeAll()->isSuccess());
                    $owed = [];
                    $scanDebt = false;
                    break;
                case 'kill':
                    $scanDebt = $scanDebt || $owed !== [];
                    $owed = [];
                    $this->bootTheApp(null);
                    break;
                case 'restart':
                    if ($owed !== []) {
                        self::assertTrue($this->merge()->mergeTitles(array_keys($owed))->isSuccess());
                        $owed = [];
                    }
                    $this->bootTheApp(null);
                    break;
                case 'repay':
                    self::assertTrue($this->service(MediaTitleOwedMerges::class)->repay()->isSuccess());
                    break;
            }
        }
        // The scan that comes next merges what it owes, repays an abandoned scan with a whole merge,
        // and repays the owed merges, which may judge an item the same work again.
        $this->settle($scanDebt, $owed);
        $owed = [];
        $scanDebt = false;
        // The servers' next plain sync walks each library whose stored state no longer says it was seen
        // in full, and writes its seasons and episodes again, the ones a merge deleted while it judged
        // the item another work included. A library still seen in full is skipped.
        $walked = $this->librariesTheNextSyncWalks();
        foreach ($library['final'] as $row) {
            if (in_array($row['table'], ['mediaserver_entries', 'mediaserver_volumes'], true)
                && in_array(RowCast::int($row['values']['connection_id']) . '/' . RowCast::string($row['values']['remote_library_id']), $walked, true)) {
                $this->write($row);
                $owed[$this->titleOf($row)] = true;
            }
        }
        $log .= 'the servers walk ' . implode(', ', $walked) . "\n";
        // The sync merges what its walk wrote.
        $this->settle(false, $owed);
        $log .= "end\n";

        return $log;
    }

    /**
     * Merges what a scan owes: a whole merge for an abandoned scan, else the titles it wrote, then
     * the owed merges twice, because a merge the repayment runs may set another item aside, and
     * that debt waits for the next repayment, which owes nothing more.
     *
     * @param array<int, true> $owed
     */
    private function settle(bool $scanDebt, array $owed): void
    {
        if ($scanDebt) {
            self::assertTrue($this->merge()->mergeAll()->isSuccess());
        } elseif ($owed !== []) {
            self::assertTrue($this->merge()->mergeTitles(array_keys($owed))->isSuccess());
        }
        self::assertTrue($this->service(MediaTitleOwedMerges::class)->repay()->isSuccess());
        self::assertTrue($this->service(MediaTitleOwedMerges::class)->repay()->isSuccess());
    }

    /** The server library of a title, one of two, so a library holds several titles. */
    private static function serverLibrary(int $titleId): string
    {
        return 'L' . ($titleId % 2);
    }

    /**
     * The libraries a plain sync walks, each as connection and library id: those whose stored state
     * no longer says when they were seen in full, as `MediaServerSyncPipeline` reads it.
     *
     * @return list<string>
     */
    private function librariesTheNextSyncWalks(): array
    {
        $walked = [];
        $rows = $this->db()->query("SELECT connection_id, remote_library_id FROM mediaserver_libraries WHERE last_walked_at = '' ORDER BY 1, 2");
        self::assertNotFalse($rows, $this->db()->lastErrorMsg());
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $walked[] = RowCast::int($row['connection_id']) . '/' . RowCast::string($row['remote_library_id']);
        }

        return $walked;
    }

    /** @param array{table: string, values: array<string, mixed>} $row */
    private function titleOf(array $row): int
    {
        $values = $row['values'];
        if (isset($values['media_title_id'])) {
            return RowCast::int($values['media_title_id']);
        }
        $column = isset($values['media_entry_id']) ? 'media_entry_id' : 'media_volume_id';
        $table = $column === 'media_entry_id' ? 'media_entries' : 'media_volumes';

        return RowCast::int($this->db()->querySingle('SELECT media_title_id FROM ' . $table . ' WHERE id = ' . RowCast::int($values[$column] ?? null)));
    }

    /** @param array{table: string, values: array<string, mixed>} $row */
    private function write(array $row): void
    {
        $written = $row['values'];
        // A sync upserts an item, which keeps the verdict the judge stored, and then judges it again.
        $item = $row['table'] === 'mediaserver_titles';
        $verdict = $item ? $this->db()->querySingle('SELECT matched_another_work FROM mediaserver_titles WHERE ' . $this->keyOf($row)) : null;
        if ($verdict !== null && $verdict !== false) {
            $written['matched_another_work'] = RowCast::int($verdict);
        }
        $this->delete($row);
        $columns = array_keys($written);
        $values = array_map(static fn(mixed $value): string => match (true) {
            $value === null => 'NULL',
            is_string($value) => "'" . SQLite3::escapeString($value) . "'",
            is_float($value) => sprintf('%.1F', $value),
            default => (string) RowCast::int($value),
        }, array_values($written));
        self::assertTrue($this->db()->exec('INSERT INTO ' . $row['table'] . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', $values) . ')'), $this->db()->lastErrorMsg());
        if ($item) {
            $judged = $this->service(MediaServerAnotherWorkRepository::class)->judgeItem(RowCast::int($written['connection_id']), RowCast::string($written['remote_id']));
            self::assertTrue($judged->isSuccess(), $judged->getMessage());
        }
    }

    /** @param array{table: string, values: array<string, mixed>} $row */
    private function delete(array $row): void
    {
        self::assertTrue($this->db()->exec('DELETE FROM ' . $row['table'] . ' WHERE ' . $this->keyOf($row)), $this->db()->lastErrorMsg());
    }

    /** @param array{table: string, values: array<string, mixed>} $row */
    private function keyOf(array $row): string
    {
        $values = $row['values'];

        return match ($row['table']) {
            'media_title_metadata_choices' => 'media_title_id = ' . RowCast::int($values['media_title_id']),
            'mediamanager_titles', 'mediaserver_titles', 'metadataprovider_titles' => 'media_title_id = ' . RowCast::int($values['media_title_id']) . ' AND connection_id = ' . RowCast::int($values['connection_id']),
            'mediamanager_entries', 'mediaserver_entries' => 'media_entry_id = ' . RowCast::int($values['media_entry_id']) . ' AND connection_id = ' . RowCast::int($values['connection_id']),
            'mediaserver_volumes' => 'media_volume_id = ' . RowCast::int($values['media_volume_id']) . ' AND connection_id = ' . RowCast::int($values['connection_id']),
            default => self::fail('No key for ' . $row['table']),
        };
    }

    /**
     * The titles, seasons, and episodes as a scan creates them, named by their folders.
     *
     * @param array{titles: list<array{id: int, kind: string, path: string, volumes: array<int, array{number: int, entries: array<int, int>}>}>} $library
     */
    private function seedSkeleton(array $library): void
    {
        $db = $this->db();
        foreach (self::CONNECTIONS as $id => $type) {
            $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}-{$id}', '{$type} {$id}', '{$type}')");
        }
        // Each server's two libraries, walked in full before the case starts.
        foreach ([4, 5] as $connection) {
            foreach (['L0', 'L1'] as $libraryId) {
                self::assertTrue($db->exec(sprintf(
                    "INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, remote_updated_at, remote_scanned_at, remote_content_changed_at, last_walked_at, remote_saved_watermark, walked_entry_total, created_at, updated_at) VALUES (%d, '%s', '%s', 1, 1, 1, '%s', 5, 10, '%s', '%s')",
                    $connection,
                    self::CONNECTIONS[$connection],
                    $libraryId,
                    self::NOW,
                    self::NOW,
                    self::NOW,
                )), $db->lastErrorMsg());
            }
        }
        $parser = $this->service(TitleMetadataParser::class);
        foreach ($library['titles'] as $title) {
            $parsed = $parser->parse($title['path']);
            $name = $parsed->getTitle();
            $year = $parsed->getReleaseYear();
            $tvdb = $parsed->getTvdbId();
            $tmdb = $parsed->getTmdbId();
            self::assertTrue($db->exec(sprintf(
                "INSERT INTO media_titles (id, title_path, kind, title, title_normalized, release_year, tvdb_id, tmdb_id, created_at, updated_at) VALUES (%d, '%s', '%s', %s, %s, %s, %s, %s, '%s', '%s')",
                $title['id'],
                SQLite3::escapeString($title['path']),
                $title['kind'],
                $name === '' ? 'NULL' : "'" . SQLite3::escapeString($name) . "'",
                $name === '' ? 'NULL' : "'" . SQLite3::escapeString(TitleNormalizer::normalize($name)) . "'",
                $year === null ? 'NULL' : (string) $year,
                $tvdb === null ? 'NULL' : (string) $tvdb,
                $tmdb === null ? 'NULL' : (string) $tmdb,
                self::NOW,
                self::NOW,
            )), $db->lastErrorMsg());
            foreach ($title['volumes'] as $volumeId => $volume) {
                $db->exec(sprintf("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (%d, %d, %d, '%s', '%s')", $volumeId, $title['id'], $volume['number'], self::NOW, self::NOW));
                foreach ($volume['entries'] as $number => $entryId) {
                    $db->exec(sprintf("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (%d, %d, %d, %d, '%s', '%s')", $entryId, $volumeId, $title['id'], $number, self::NOW, self::NOW));
                }
            }
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach ([
            'titles' => 'SELECT mt.id, mt.title, mt.title_normalized, mt.release_year, mt.tvdb_id, mt.tmdb_id, mt.imdb_id, mt.tvmaze_id, mt.artist,
                               d.release_date, d.original_language, d.status, d.duration, d.certification, d.genres_json, d.studio, d.rating_imdb,
                               d.rating_tmdb, d.release_kind, d.first_source, d.metadata_choices_json, d.summary_id, d.tagline, d.original_title,
                               d.countries_json, d.collection
                          FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id ORDER BY mt.id',
            'volumes' => 'SELECT id, name, summary_id FROM media_volumes ORDER BY id',
            'entries' => 'SELECT id, name, release_date, duration, summary_id FROM media_entries ORDER BY id',
            'owed' => "SELECT subject_id AS media_title_id FROM scan_owed_work_items WHERE reason = 'title-merge' ORDER BY subject_id",
            'server_entries' => 'SELECT media_entry_id, connection_id, title FROM mediaserver_entries ORDER BY media_entry_id, connection_id',
            'server_volumes' => 'SELECT media_volume_id, connection_id, title FROM mediaserver_volumes ORDER BY media_volume_id, connection_id',
            'server_titles' => 'SELECT media_title_id, connection_id, matched_another_work, EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles ORDER BY media_title_id, connection_id',
        ] as $name => $sql) {
            $result = $this->db()->query($sql);
            self::assertNotFalse($result, $this->db()->lastErrorMsg());
            $rows = [];
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[] = $row;
            }
            $out[$name] = $rows;
        }

        return $out;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $expected
     * @param array<string, list<array<string, mixed>>> $actual
     */
    private function diff(array $expected, array $actual): string
    {
        $lines = [];
        foreach ($expected as $table => $rows) {
            foreach ($rows as $index => $row) {
                foreach ($row as $column => $value) {
                    $other = $actual[$table][$index][$column] ?? null;
                    if ($other !== $value) {
                        $lines[] = sprintf('%s #%s %s: expected %s, got %s', $table, RowCast::string($row['id'] ?? $row['media_title_id'] ?? $index), $column, var_export($value, true), var_export($other, true));
                    }
                }
            }
            if (count($actual[$table] ?? []) !== count($rows)) {
                $lines[] = sprintf('%s: expected %d rows, got %d', $table, count($rows), count($actual[$table] ?? []));
            }
        }

        return implode("\n", $lines);
    }

    private function merge(): MetadataMergeService
    {
        return $this->service(MetadataMergeService::class);
    }

    private function db(): SqliteConnection
    {
        return $this->appDb();
    }

    /**
     * @template V
     * @param list<V> $values
     * @return V
     */
    private static function pick(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }
}
