<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\User\Find\EpisodeLabelResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\BuildsTaskFacts;

/**
 * The `season.episode` label the three mixed-attribute finders print.
 *
 * It used to be a copy of the same private helper in each of them, costing two statements
 * per file. The statement count is what this asserts, alongside the label itself.
 */
final class EpisodeLabelResolverTest extends TestCase
{
    use BuildsTaskFacts;

    public function testItLabelsEveryEntryInOneStatement(): void
    {
        $db = $this->database();
        $db->exec('INSERT INTO media_volumes (id, number) VALUES (1, 2)');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, number) VALUES (10, 1, 3), (11, 1, 4)");

        $resolver = new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $this->repository($db)));
        $items = [$this->item(10), $this->item(11)];

        $db->prepareCount = 0;
        $labels = $resolver->labelsFor($items);

        self::assertSame([10 => '2.3', 11 => '2.4'], $labels);
        self::assertSame(1, $db->prepareCount, 'One statement for the whole batch.');
        self::assertSame('2.3', $resolver->label($labels, $items[0], 'NULL'));
        self::assertSame('2.4', $resolver->label($labels, $items[1], 'NULL'));
    }

    public function testAnEntryWithNoVolumeNumberFallsBack(): void
    {
        $db = $this->database();
        $db->exec('INSERT INTO media_volumes (id, number) VALUES (1, NULL)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (10, 1, 3)');

        $resolver = new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $this->repository($db)));
        $item = $this->item(10);

        self::assertSame([], $resolver->labelsFor([$item]));
        self::assertSame('unknown', $resolver->label([], $item, 'unknown'));
    }

    public function testAFileWithNoEntryCostsNoStatementAtAll(): void
    {
        $db = $this->database();
        $resolver = new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $this->repository($db)));

        $db->prepareCount = 0;
        self::assertSame([], $resolver->labelsFor([new TaskRunFile('/media/loose.mkv')]));
        self::assertSame(0, $db->prepareCount);
    }

    public function testTheSameEntryTwiceIsBoundOnce(): void
    {
        $db = $this->database();
        $db->exec('INSERT INTO media_volumes (id, number) VALUES (1, 1)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (10, 1, 1)');

        $resolver = new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $this->repository($db)));

        self::assertSame([10 => '1.1'], $resolver->labelsFor([$this->item(10), $this->item(10)]));
    }

    private function item(int $entryId): TaskRunFile
    {
        $item = new TaskRunFile('/media/entry-' . $entryId . '.mkv');
        $item->setDbIdentityResolver(static fn(): array => ['media_entry_ids' => [$entryId]]);

        return $item;
    }

    private function repository(SqliteConnection $db): MediaIdentityRepository
    {
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);

        return new MediaIdentityRepository(
            $library,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function database(): CountingSqliteForEpisodeLabels
    {
        $db = new CountingSqliteForEpisodeLabels(':memory:');
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, number INTEGER)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, number INTEGER)');

        return $db;
    }
}

final class CountingSqliteForEpisodeLabels extends SqliteConnection
{
    public int $prepareCount = 0;

    public function prepare(string $query): SqliteStatement|false
    {
        $this->prepareCount++;

        return parent::prepare($query);
    }
}
