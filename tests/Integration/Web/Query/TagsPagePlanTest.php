<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Query\TagViewQuery;
use Tests\Support\RecordingSqliteConnection;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The Tags page counts the titles of the tags on the page alone. Only a sort by the number of titles
 * reads the titles of every tag, because it knows its page only once they are counted.
 */
final class TagsPagePlanTest extends ControllerDatabaseTest
{
    private ?RecordingSqliteConnection $recording = null;

    /** @return array<string, mixed> */
    protected function definitionOverrides(): array
    {
        $this->recording = new RecordingSqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->recording, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->recording);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return [MainDatabase::class => $main];
    }

    protected function tearDown(): void
    {
        $this->recording?->close();
        $this->recording = null;
        parent::tearDown();
    }

    public function testOnlyASortByTheNumberOfTitlesCountsEveryTag(): void
    {
        $db = $this->recording;
        self::assertNotNull($db);
        $query = $this->service(TagViewQuery::class);
        $counting = [];
        foreach (['all', 'local', 'archived'] as $view) {
            foreach (['tag', 'linked', 'group', 'assigned', 'when', 'why', 'titles'] as $sort) {
                $earlier = count($db->prepared);
                self::assertTrue($query->tags($view, $sort)->isSuccess());
                $plan = '';
                foreach (array_slice($db->prepared, $earlier) as $statement) {
                    $plan .= str_contains($statement, 'FROM media_title_tags') ? self::planOf($db, $statement) : '';
                }
                if ($plan === '') {
                    // The runner keeps its statements, and this sort has the statement of one before it.
                    continue;
                }
                self::assertMatchesRegularExpression('/(SCAN|SEARCH) media_title_tags/', $plan);
                if (str_contains($plan, 'SCAN media_title_tags')) {
                    $counting[$view][] = $sort;
                }
            }
        }

        self::assertSame(['all' => ['assigned'], 'local' => ['assigned', 'when'], 'archived' => ['assigned']], $counting);
    }

    private static function planOf(RecordingSqliteConnection $db, string $statement): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $statement);
        self::assertNotFalse($rows);
        $plan = '';
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            self::assertIsString($row['detail']);
            $plan .= $row['detail'] . "\n";
        }

        return $plan;
    }
}
