<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRows;
use App\Connections\Registry\DetailsKept;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\MetadataProviderDetailPurge;
use App\MetadataProvider\MetadataProviderDetailsSwitch;
use App\MetadataProvider\MetadataProviderRefetchSpread;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Repositories\MetadataProviderLookupSweep;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\MetadataProvider\Support\MetadataProviderDetailLinks;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\DeleteProviderDetailsSystemTask;
use App\Web\Query\FilterSetSourceBuilder;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Tasks\TaskKeys;

/**
 * What a provider connection keeps while its Details to Keep is Detailed: a fetch writes a title's
 * keywords, companies, ratings, and official lists as links to lookup rows that titles share, a
 * later fetch replaces them, a fetch of a connection that keeps Standard deletes them, and the
 * column, the filter, and the value list read them back.
 */
final class MetadataProviderDetailRowsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-29 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tvdb-3', 'TheTVDB', 'thetvdb'), (4, 'tvdb-4', 'TheTVDB 2', 'thetvdb')");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/Show {$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testAFetchWritesEachNameOnceAndLinksTheTitleInTheProvidersOrder(): void
    {
        $this->save(1, 3, self::details());
        $this->save(2, 3, new MetadataProviderTitleLinks(keywords: [['id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics']]));

        self::assertSame(
            [['provider_keyword_id' => '250', 'name' => 'Betrayal', 'category' => 'Plot Characteristics'], ['provider_keyword_id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics']],
            $this->rows('SELECT provider_keyword_id, name, category FROM metadataprovider_keywords ORDER BY provider_keyword_id'),
            'Two titles that share a keyword share its row.',
        );
        self::assertSame('Revenge | Betrayal', $this->cell('keywords', 1), 'A cell keeps the order the provider sent.');
        self::assertSame('HBO', $this->cell('companies', 1), 'A company with two roles shows once.');
        self::assertSame(2, $this->rowsIn('metadataprovider_title_companies'), 'Each role is a link of its own.');
        self::assertSame('TV-MA (US)', $this->cell('ratings', 1));
        self::assertSame('Game of Thrones Franchise', $this->cell('lists', 1));
        self::assertSame([['description' => 'Not suitable for children and teens under 17']], $this->rows('SELECT description FROM metadataprovider_ratings'));
    }

    public function testALaterFetchReplacesTheLinksAndRenamesTheSharedName(): void
    {
        $this->save(1, 3, self::details());
        $this->save(1, 3, new MetadataProviderTitleLinks(keywords: [['id' => '250', 'name' => 'Treachery', 'category' => 'Plot Characteristics']]));

        self::assertSame('Treachery', $this->cell('keywords', 1));
        self::assertNull($this->cell('companies', 1));
        self::assertSame(1, $this->rowsIn('metadataprovider_title_keywords'));
    }

    public function testAFetchOfAConnectionThatKeepsStandardDeletesTheTitlesLinks(): void
    {
        $this->save(1, 3, self::details());
        $this->save(1, 3, null);

        foreach (['keywords', 'companies', 'ratings', 'lists'] as $field) {
            self::assertNull($this->cell($field, 1), $field);
        }
        self::assertSame(2, $this->rowsIn('metadataprovider_keywords'), 'A fetch leaves the lookup rows to the purge.');
    }

    public function testTurningDetailedOffDeletesTheConnectionsLinksAndTheNamesNoOtherConnectionLinks(): void
    {
        $this->save(1, 3, self::details());
        $this->save(1, 4, new MetadataProviderTitleLinks(keywords: [['id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics']]));

        self::assertSame(6, $this->fetchInt(MetadataProviderDetailPurge::countStatement(), 3), 'The dialog counts every link of the connection.');
        $deleted = 0;
        // A range of one title keeps the walk honest about its edges.
        foreach (MetadataProviderDetailPurge::clear(new ConnectionRows($this->main, $this->logger, $this->factory), 3, 1) as $step) {
            self::assertTrue($step->isSuccess(), $step->getMessage());
            $deleted += $step->getValue();
        }

        self::assertSame(0, $this->fetchInt(MetadataProviderDetailPurge::countStatement(), 3));
        self::assertSame(6 + 4, $deleted, 'The six links go, and then the four names only they named.');
        self::assertSame([['name' => 'Revenge']], $this->rows('SELECT name FROM metadataprovider_keywords'), 'The other connection still links its keyword.');
        self::assertSame(0, $this->rowsIn('metadataprovider_companies') + $this->rowsIn('metadataprovider_ratings') + $this->rowsIn('metadataprovider_lists'));
        self::assertSame('Revenge', $this->cell('keywords', 1, 4));
    }

    /**
     * A later fetch that names other keywords and companies leaves the lookup rows of the old ones
     * behind, because a fetch deletes only its title's links. The weekly sweep of Optimize
     * Databases deletes every lookup row no link names, keeps those a title still links, and a
     * second run finds nothing more.
     */
    public function testTheLookupSweepDeletesTheRowsNoTitleLinksAndKeepsTheRest(): void
    {
        $this->save(1, 3, self::details());
        $this->save(2, 4, new MetadataProviderTitleLinks(keywords: [['id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics']]));
        // Title 1 is fetched again and now names one keyword and nothing else.
        $this->save(1, 3, new MetadataProviderTitleLinks(keywords: [['id' => '9', 'name' => 'Dragon', 'category' => '']]));
        self::assertSame(3 + 1 + 1 + 1, $this->rowsIn('metadataprovider_keywords') + $this->rowsIn('metadataprovider_companies') + $this->rowsIn('metadataprovider_ratings') + $this->rowsIn('metadataprovider_lists'));

        $sweep = new MetadataProviderLookupSweep($this->main, $this->logger, $this->factory);
        $first = $sweep->run();
        $second = $sweep->run();

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(4, $first->getValue(), 'Betrayal, HBO, TV-MA, and the franchise list go.');
        self::assertSame([['name' => 'Dragon'], ['name' => 'Revenge']], $this->rows('SELECT name FROM metadataprovider_keywords ORDER BY name'));
        self::assertSame(0, $this->rowsIn('metadataprovider_companies') + $this->rowsIn('metadataprovider_ratings') + $this->rowsIn('metadataprovider_lists'));
        self::assertSame(0, $second->getValue());
        self::assertSame(['Dragon', 'Revenge'], [$this->cell('keywords', 1), $this->cell('keywords', 2, 4)]);
    }

    public function testAFilterMatchesATitleWhenOneOfItsNamesMatchesAndANegativeOneWhenNoneDoes(): void
    {
        $this->save(1, 3, self::details());
        $this->save(2, 3, new MetadataProviderTitleLinks(keywords: [['id' => '7', 'name' => 'Space', 'category' => '']]));

        self::assertSame([1], $this->matching('keywords', 'eq', ['Betrayal']));
        self::assertSame([1, 2], $this->matching('keywords', 'contains', ['a']));
        self::assertSame([2], $this->matching('keywords', 'neq', ['Betrayal']));
        self::assertSame([1], $this->matching('ratings', 'eq', ['TV-MA (US)']));
        self::assertSame([2], $this->matching('companies', 'is_null', []));
        self::assertSame([1], $this->matching('lists', 'is_not_null', []));
    }

    public function testTheValueListOffersTheNamesOfTheProvidersTitles(): void
    {
        $this->save(1, 3, self::details());

        self::assertSame(['Betrayal', 'Revenge'], $this->values('keywords', 'thetvdb', ''));
        self::assertSame(['Betrayal'], $this->values('keywords', 'thetvdb', 'tray'));
        self::assertSame([], $this->values('keywords', 'themoviedb', ''), 'Another provider\'s keywords are not offered.');
        self::assertSame(['TV-MA (US)'], $this->values('ratings', 'thetvdb', ''));
        self::assertSame([], $this->values('ratings', 'themoviedb', ''), 'A rating is offered for the providers whose titles link it.');
    }

    /**
     * Turning Detailed on marks each title fetched since the start of the refresh's spread due within
     * the spread, and leaves the day it was fetched as it is, so Last Fetched shows that real day. A
     * title fetched earlier comes due sooner already, and a title marked due sooner keeps its day, and
     * the count the save notice names takes in all three, because the refresh asks each of them again
     * within the spread.
     */
    public function testTurningDetailedOnMarksEachYoungerTitleDueWithinTheSpreadAndKeepsItsFetchDay(): void
    {
        foreach ([1, 2, 3] as $titleId) {
            $this->save($titleId, 3, null);
        }
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '2026-11-28 12:00:00'");
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '2026-06-01 09:00:00' WHERE media_title_id = 2");
        $this->exec("UPDATE metadataprovider_titles SET refetch_due_by = '2026-12-05' WHERE media_title_id = 3");
        $today = new \DateTimeImmutable('2026-11-29', new \DateTimeZone('UTC'));

        $marked = $this->switch()->turnedOn(3, $today);

        self::assertTrue($marked->isSuccess(), $marked->getMessage());
        self::assertSame(3, $marked->getValue(), 'The save notice counts every title asked again within the spread, the ones due sooner already among them.');
        self::assertSame('2027-01-27', MetadataProviderRefetchSpread::detailedDueDay($today));
        self::assertSame(
            [
                ['fetched_at' => '2026-11-28 12:00:00', 'refetch_due_by' => '2027-01-27'],
                ['fetched_at' => '2026-06-01 09:00:00', 'refetch_due_by' => null],
                ['fetched_at' => '2026-11-28 12:00:00', 'refetch_due_by' => '2026-12-05'],
            ],
            $this->rows('SELECT fetched_at, refetch_due_by FROM metadataprovider_titles ORDER BY media_title_id'),
            'Every fetch day stays as it was.',
        );
        self::assertSame(
            1,
            MetadataProviderRefetchSpread::sliceSize(['2027-01-27' => 60], $today),
            'Sixty titles marked due that day come due one a day, so the refresh asks them over sixty days.',
        );
        self::assertSame([3, 1], self::ok($this->repository()->refetchDueTitleIds(3, 10)), 'The daily refresh asks them, the earliest due first.');
    }

    /**
     * A title fetched the day before Detailed is chosen, whose connection then gets no answer for 90
     * days, as one turned off does, is still kept, because the delete of rows not fetched for 180
     * days counts from the day it was fetched.
     */
    public function testATitleFetchedTheDayBeforeDetailedIsChosenOutlivesNinetyDaysWithoutAFetch(): void
    {
        $this->save(1, 3, null);
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '2026-11-28 12:00:00' WHERE media_title_id = 1");
        $today = new \DateTimeImmutable('2026-11-29', new \DateTimeZone('UTC'));
        self::assertTrue($this->switch()->turnedOn(3, $today)->isSuccess());

        // Ninety days later, with the cutoff Prune History and Logs gives the delete that day.
        $cutoff = $today->modify('+90 days')->modify('-180 days')->format('Y-m-d H:i:s');
        $deleted = $this->repository()->deleteFetchedBefore($cutoff, 100);

        self::assertSame([], self::ok($deleted), 'The row is 91 days old, so the 180 days have not passed.');
        self::assertSame([['fetched_at' => '2026-11-28 12:00:00']], $this->rows('SELECT fetched_at FROM metadataprovider_titles'));
    }

    public function testDeleteProviderDetailsEmptiesEveryConnectionThatKeepsStandard(): void
    {
        $this->save(1, 3, self::details());
        $this->save(1, 4, self::details());
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([
            new Connection('tvdb-3', 'TheTVDB', 'thetvdb', true, '', 443, true, '', 'key', ''),
            new Connection('tvdb-4', 'TheTVDB 2', 'thetvdb', true, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed),
        ]);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);
        $task = new DeleteProviderDetailsSystemTask(
            $registry,
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(\App\Connections\Registry\ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
            $this->switch(),
            $cache,
            new ResultHandler($this->logger),
        );

        $result = $task->execute(new TaskExecutionContext(1, TaskKeys::of(DeleteProviderDetailsSystemTask::class), [], [], null), $reporter);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Cleared the details of TheTVDB. 6 rows deleted.', $result->getMessage());
        self::assertSame(0, $this->fetchInt(MetadataProviderDetailPurge::countStatement(), 3));
        self::assertSame(6, $this->fetchInt(MetadataProviderDetailPurge::countStatement(), 4), 'A connection that keeps Detailed keeps its details.');
        self::assertSame('No connection that keeps Standard has details to delete.', $task->execute(new TaskExecutionContext(2, TaskKeys::of(DeleteProviderDetailsSystemTask::class), [], [], null), $reporter)->getMessage());
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function ok(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function switch(): MetadataProviderDetailsSwitch
    {
        $detailed = new \App\MetadataProvider\Repositories\MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);

        return new MetadataProviderDetailsSwitch(
            $this->repository(),
            new ConnectionRows($this->main, $this->logger, $this->factory),
            $detailed,
            new \App\MetadataProvider\Details\MetadataProviderDetailRows($detailed, new \App\Library\Identity\PeopleRepository($this->main, $this->factory, $this->logger)),
        );
    }

    private function repository(): MetadataProviderTitleRepository
    {
        return new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
    }

    private static function details(): MetadataProviderTitleLinks
    {
        return new MetadataProviderTitleLinks(
            keywords: [['id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics'], ['id' => '250', 'name' => 'Betrayal', 'category' => 'Plot Characteristics']],
            companies: [['id' => '328', 'name' => 'HBO', 'country' => 'US', 'role' => MetadataProviderCompanyRole::Network], ['id' => '328', 'name' => 'HBO', 'country' => 'US', 'role' => MetadataProviderCompanyRole::Production]],
            ratings: [['country' => 'US', 'rating' => 'TV-MA', 'description' => 'Not suitable for children and teens under 17']],
            lists: [['id' => '7038', 'name' => 'Game of Thrones Franchise']],
        );
    }

    private function save(int $mediaTitleId, int $connectionId, ?MetadataProviderTitleLinks $details): void
    {
        $saved = $this->repository()->saveMany([new MetadataProviderTitleWrite(
            $mediaTitleId,
            $connectionId,
            'thetvdb',
            new MetadataProviderAnchor('121361', MetadataProviderMatchKind::SourceId, 'sonarr', ExternalIdScheme::Tvdb),
            '121361',
            new MetadataProviderTitle('121361', MediaKind::Series, 'Show', 'Show', 2011, 'eng', links: $details),
            new MetadataProviderLocale('en-US', 'US'),
            true,
        )]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    private function cell(string $field, int $mediaTitleId, int $connectionId = 3): ?string
    {
        $rows = $this->rows('SELECT ' . MetadataProviderDetailLinks::listSql($field, 'thetvdbd') . ' AS cell FROM metadataprovider_titles thetvdbd'
            . " WHERE thetvdbd.media_title_id = {$mediaTitleId} AND thetvdbd.connection_id = {$connectionId}");
        $cell = $rows[0]['cell'] ?? null;

        return is_string($cell) ? $cell : null;
    }

    /**
     * @param list<string> $values
     * @return list<int>
     */
    private function matching(string $field, string $operator, array $values): array
    {
        $source = FilterSetSourceBuilder::metadataProviderTitleFilterSetSource('', 'thetvdb_details', $field, $operator, $values, new SqlPlaceholderAllocator());
        self::assertNotNull($source);
        $statement = $this->db->prepare($source->keySelectSql . ' ORDER BY 1');
        self::assertNotFalse($statement);
        foreach ($source->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    /** @return list<string> */
    private function values(string $field, string $service, string $q): array
    {
        $sql = MetadataProviderDetailLinks::distinctValuesSql($field, $q !== '', 50);
        self::assertNotNull($sql);
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':service', $service, SQLITE3_TEXT);
        if ($q !== '') {
            $statement->bindValue(':q', $q, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $values = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $values[] = Cast::toString($row[0]);
        }

        return $values;
    }

    private function rowsIn(string $table): int
    {
        return Cast::toInt($this->rows('SELECT COUNT(*) AS n FROM ' . $table)[0]['n'] ?? 0);
    }

    private function fetchInt(string $sql, int $connectionId): int
    {
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);

        return is_array($row) ? Cast::toInt($row[0]) : -1;
    }
}
