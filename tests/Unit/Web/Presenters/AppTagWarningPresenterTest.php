<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Presenters\AppTagWarningPresenter;
use App\Web\Query\AppTagWarningQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** Pins warning copy using stored settings and rules without any remote client. */
final class AppTagWarningPresenterTest extends TestCase
{
    private SqliteConnection $db;
    private AppTagWarningPresenter $presenter;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->presenter = new AppTagWarningPresenter(new AppTagWarningQuery($main, $logger, new SqliteRunnerFactory()));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'main', 'Main', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '7', 'tag')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function settings(): iterable
    {
        yield 'release profile' => ['release_profile', 'No x265', 'release profile No x265'];
        yield 'delay profile' => ['delay_profile', 'Ignored even when named', '1 delay profile'];
        yield 'indexer' => ['indexer', 'Indexer A', 'indexer Indexer A'];
        yield 'download client' => ['download_client', 'Downloads', 'download client Downloads'];
        yield 'connection' => ['notification', 'Notify Plex', 'connection Notify Plex'];
        yield 'import list' => ['import_list', 'Watchlist', 'import list Watchlist'];
        yield 'unnamed' => ['release_profile', '', '1 release profile'];
    }

    #[DataProvider('settings')]
    public function testSettingsWarnOnAddsAndRemovals(string $role, string $name, string $phrase): void
    {
        $this->roles([$role => [['id' => 3, 'name' => $name]]]);

        foreach (RemoteTagOperation::cases() as $operation) {
            self::assertSame(['Sonarr Main uses this tag for ' . $phrase . '.'], $this->warnings('sonarr', $operation));
        }
    }

    public function testNamedAndUnnamedSettingsKeepTheirCountsAndRoleOrder(): void
    {
        $this->roles([
            'import_list' => [['id' => 8, 'name' => 'List']],
            'release_profile' => [['id' => 1, 'name' => 'No x265'], ['id' => 2, 'name' => ''], ['id' => 3, 'name' => '']],
            'delay_profile' => [['id' => 2, 'name' => ''], ['id' => 3, 'name' => '']],
        ]);

        self::assertSame([
            'Sonarr Main uses this tag for release profiles No x265 and 2 others.',
            'Sonarr Main uses this tag for 2 delay profiles.',
            'Sonarr Main uses this tag for import list List.',
        ], $this->warnings());
    }

    public function testSeveralNamedSettingsShareOnePluralNoun(): void
    {
        $this->roles([
            'indexer' => [['id' => 1, 'name' => 'NZBgeek'], ['id' => 2, 'name' => 'DrunkenSlug'], ['id' => 3, 'name' => 'Usenet Crawler']],
            'download_client' => [['id' => 4, 'name' => 'SABnzbd'], ['id' => 5, 'name' => '']],
        ]);

        self::assertSame([
            'Sonarr Main uses this tag for indexers NZBgeek, DrunkenSlug, and Usenet Crawler.',
            'Sonarr Main uses this tag for download clients SABnzbd and 1 other.',
        ], $this->warnings());
    }

    public function testATagWithNoRolesAndAnUnknownTagHaveNoWarnings(): void
    {
        self::assertSame([], $this->warnings());
        self::assertSame([], $this->warnings(key: 'missing'));
    }

    /** @return iterable<string, array{string, bool, RemoteTagOperation, list<string>}> */
    public static function rules(): iterable
    {
        yield 'Sonarr remove automatic' => ['sonarr', true, RemoteTagOperation::Remove, ['Rule NOT X265 adds this tag back while it matches this series.']];
        yield 'Sonarr add automatic' => ['sonarr', true, RemoteTagOperation::Add, ['Rule NOT X265 removes this tag if it does not match this series.']];
        yield 'Sonarr remove additive' => ['sonarr', false, RemoteTagOperation::Remove, ['Rule NOT X265 adds this tag to series it matches.']];
        yield 'Sonarr add additive' => ['sonarr', false, RemoteTagOperation::Add, []];
        yield 'Radarr remove automatic' => ['radarr', true, RemoteTagOperation::Remove, ['Rule NOT X265 adds this tag back while it matches this movie.']];
        yield 'Radarr add automatic' => ['radarr', true, RemoteTagOperation::Add, ['Rule NOT X265 removes this tag if it does not match this movie.']];
        yield 'Lidarr remove automatic' => ['lidarr', true, RemoteTagOperation::Remove, ["Rule NOT X265 adds this tag back at Lidarr Main's next refresh while it matches this artist."]];
        yield 'Lidarr add automatic' => ['lidarr', true, RemoteTagOperation::Add, ["Rule NOT X265 removes this tag at Lidarr Main's next refresh if it does not match this artist."]];
        yield 'Lidarr remove additive' => ['lidarr', false, RemoteTagOperation::Remove, ["Rule NOT X265 adds this tag to artists it matches at Lidarr Main's next refresh."]];
        yield 'Lidarr add additive' => ['lidarr', false, RemoteTagOperation::Add, []];
    }

    /** @param list<string> $expected */
    #[DataProvider('rules')]
    public function testRulesWarnAboutTheOperationAndProductTiming(string $type, bool $automatic, RemoteTagOperation $operation, array $expected): void
    {
        $stmt = $this->db->prepare('INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (1, 3, :name, :automatic, :tags)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', 'NOT X265', SQLITE3_TEXT);
        $stmt->bindValue(':automatic', (int) $automatic, SQLITE3_INTEGER);
        $stmt->bindValue(':tags', '[7]', SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();

        self::assertSame($expected, $this->warnings($type, $operation));
    }

    public function testAnUnknownRuleIsCountedWithoutPredictingItsEffect(): void
    {
        $this->roles(['auto_tag_rule' => [['id' => 99, 'name' => 'Ignored']]]);

        self::assertSame(['Sonarr Main uses this tag for 1 auto tagging rule.'], $this->warnings());
    }

    public function testWarningsReadFreshDataOnEveryCall(): void
    {
        $this->roles(['indexer' => [['id' => 1, 'name' => 'First']]]);
        self::assertSame(['Sonarr Main uses this tag for indexer First.'], $this->warnings());
        $this->roles(['indexer' => [['id' => 1, 'name' => 'Second']]]);
        self::assertSame(['Sonarr Main uses this tag for indexer Second.'], $this->warnings());
    }

    public function testRuleTimingComesFromTheAdapterInsteadOfItsLibraryKind(): void
    {
        FakeConnectionModule::$descriptors = [new ConnectionTypeDescriptor('fake', ConnectionRole::MediaManager, 'Fake', 1, null, ScanRequests::Off, MediaKind::Series, autoTagRulesOnWrite: false)];
        try {
            ConnectionTypes::install([FakeConnectionModule::class]);
            self::assertTrue($this->db->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json) VALUES (1, 3, 'Rule', 1, '[7]')"));

            self::assertSame(["Rule Rule adds this tag back at Fake Main's next refresh while it matches this series."], $this->warnings('fake'));
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
        }
    }

    public function testAQueryFailureRemainsAFailure(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_auto_tag_rules'));
        $read = $this->presenter->forConnection($this->connection('sonarr'));

        self::assertTrue($read->isFailure());
    }

    private function connection(string $type): TagSyncConnection
    {
        return new TagSyncConnection(1, ucfirst($type) . ' Main', $type, TagSyncSettings::defaults(1));
    }

    /**
     * One tag's lines, read with its connection's sources as the editor reads them.
     *
     * @return list<string>
     */
    private function warnings(string $type = 'sonarr', RemoteTagOperation $operation = RemoteTagOperation::Remove, string $key = '7'): array
    {
        $connection = $this->connection($type);
        $read = $this->presenter->forConnection($connection);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $this->presenter->lines($connection, $read->getValue()[$key] ?? [], $operation);
    }

    /** @param array<string, list<array{id: int, name: string}>> $roles */
    private function roles(array $roles): void
    {
        $stmt = $this->db->prepare('UPDATE mediamanager_tags SET roles_json = :roles WHERE connection_id = 1');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':roles', Json::encodeValue($roles), SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->finalize();
    }
}
