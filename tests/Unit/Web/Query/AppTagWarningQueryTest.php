<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\Remote\RemoteTagRole;
use App\Web\Query\AppTagWarningQuery;
use App\Web\Query\AppTagWarningSource;
use PHPUnit\Framework\TestCase;

/** Runs the warning query against the production schema and numeric tag memberships. */
final class AppTagWarningQueryTest extends TestCase
{
    private SqliteConnection $db;
    private AppTagWarningQuery $query;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->query = new AppTagWarningQuery($main, $logger, new SqliteRunnerFactory());
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'sonarr'), (2, 'two', 'Two', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, roles_json) VALUES
            (1, 'sonarr', '7', 'tag', '{\"auto_tag_rule\":[{\"id\":1,\"name\":\"Stale name\"},{\"id\":3,\"name\":\"Untrusted\"}],\"indexer\":[{\"id\":4,\"name\":\"Index\"}]}'),
            (2, 'sonarr', '7', 'tag', '{\"indexer\":[{\"id\":4,\"name\":\"Other\"}]}')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES
            (1, 1, 'Real rule', 1, '[7,8]'), (1, 2, 'Other tag', 0, '[8]'), (2, 1, 'Other app', 0, '[7]')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testRulesUseStoredMembershipAndNamesAndUnknownRulesRemainCountable(): void
    {
        $read = $this->query->forConnection(1);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(['7' => [
            new AppTagWarningSource(RemoteTagRole::AutoTagRule, 'Real rule', true),
            new AppTagWarningSource(RemoteTagRole::AutoTagRule, '', false),
            new AppTagWarningSource(RemoteTagRole::Indexer, 'Index', false),
        ]], $read->getValue());
    }

    public function testConnectionsAndTagsRemainSeparate(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, roles_json) VALUES
            (1, 'sonarr', '8', 'eight', '{\"indexer\":[{\"id\":5,\"name\":\"Eighth\"}]}'), (1, 'sonarr', '9', 'unused', '{}')"));

        $one = $this->query->forConnection(1);
        self::assertTrue($one->isSuccess(), $one->getMessage());
        self::assertEquals([
            new AppTagWarningSource(RemoteTagRole::AutoTagRule, 'Real rule', true),
            new AppTagWarningSource(RemoteTagRole::AutoTagRule, 'Other tag', false),
            new AppTagWarningSource(RemoteTagRole::Indexer, 'Eighth', false),
        ], $one->getValue()['8']);
        self::assertCount(3, $one->getValue()['7']);
        self::assertArrayNotHasKey('9', $one->getValue());
        $other = $this->query->forConnection(2);
        self::assertTrue($other->isSuccess());
        self::assertEquals(['7' => [
            new AppTagWarningSource(RemoteTagRole::AutoTagRule, 'Other app', false),
            new AppTagWarningSource(RemoteTagRole::Indexer, 'Other', false),
        ]], $other->getValue());
        $none = $this->query->forConnection(3);
        self::assertTrue($none->isSuccess());
        self::assertSame([], $none->getValue());
    }

    public function testAReadFailureDoesNotBecomeNoWarnings(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_auto_tag_rules'));

        $read = $this->query->forConnection(1);

        self::assertTrue($read->isFailure());
        self::assertSame('database_failure', $read->getSubtype()?->value);
    }
}
