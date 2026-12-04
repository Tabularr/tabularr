<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Plex\PlexModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConnectionRoleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Every connection type a module declares, read from the modules rather than through
     * the installed catalog the role reads.
     *
     * @return iterable<string, array{string}>
     */
    public static function declaredTypes(): iterable
    {
        foreach (self::moduleTypes() as $type) {
            yield $type => [$type];
        }
    }

    #[DataProvider('declaredTypes')]
    public function testEveryDeclaredTypeHasExactlyOneRole(string $type): void
    {
        $roles = array_values(array_filter(
            ConnectionRole::cases(),
            static fn(ConnectionRole $role): bool => in_array($type, $role->types(), true),
        ));

        self::assertCount(1, $roles, $type . ' must play exactly one role.');
        self::assertSame($roles, [ConnectionRole::forType($type)]);
    }

    public function testAllTypesIsTheDeclaredSetWithNoDuplicates(): void
    {
        $all = ConnectionRole::allTypes();
        $declared = self::moduleTypes();
        sort($declared);
        $sorted = $all;
        sort($sorted);

        self::assertSame($declared, $sorted);
        self::assertSame($all, array_values(array_unique($all)));
    }

    public function testAnUnknownTypeHasNoRole(): void
    {
        self::assertNull(ConnectionRole::forType('sabnzbd'));
        self::assertNull(ConnectionRole::forType(''));
        self::assertNull(ConnectionRole::forType('Sonarr'));
    }

    public function testEveryTypeTheServarrAdapterSpeaksIsAMediaManager(): void
    {
        foreach (array_column(ServarrModule::descriptors(), 'type') as $type) {
            self::assertSame(ConnectionRole::MediaManager, ConnectionRole::forType($type), $type);
        }
    }

    /**
     * No table checks `service` against a list, so a type added to a role needs no table
     * rebuild. The writers validate it through {@see ConnectionRole::sqlLiteral()} instead.
     */
    public function testNoTableInTheSchemaChecksTheService(): void
    {
        $withCheck = [];
        foreach ($this->tableSql() as $table => $sql) {
            if (preg_match('/\bservice\s+IN\s*\(/i', $sql) === 1) {
                $withCheck[] = $table;
            }
        }

        self::assertSame([], $withCheck);
    }

    public function testATypeNoInstalledModuleDeclaresHasNoRole(): void
    {
        try {
            ConnectionTypes::install([ServarrModule::class, PlexModule::class, JellyfinModule::class, TmdbModule::class]);

            self::assertNull(ConnectionRole::forType('tdarr'));
            self::assertSame([], ConnectionRole::Processing->types());
            self::assertSame(['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb'], ConnectionRole::allTypes());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    /** @return list<string> */
    private static function moduleTypes(): array
    {
        $types = [];
        foreach (ConnectionsDefinitions::MODULES as $module) {
            foreach ($module::descriptors() as $descriptor) {
                $types[] = $descriptor->type;
            }
        }

        return $types;
    }

    /**
     * A person reads each role by its own name, and the processing role reads as Encoder. The
     * roles come in the order Add Connection and Setup list them: the apps a library stands on,
     * then the servers that play it, the providers that describe it, and the helpers last.
     */
    public function testEachRoleHasASingularAndAPluralLabelInTheOrderTheListsShowThem(): void
    {
        self::assertSame(
            [['Media manager', 'Media managers'], ['Media server', 'Media servers'], ['Metadata provider', 'Metadata providers'], ['Subtitle manager', 'Subtitle managers'], ['Encoder', 'Encoders']],
            array_map(static fn(ConnectionRole $role): array => [$role->label(), $role->pluralLabel()], ConnectionRole::cases()),
        );
    }

    /**
     * The CREATE TABLE text of every table in a freshly migrated database.
     *
     * @return array<string, string>
     */
    private function tableSql(): array
    {
        $dir = $this->createTemporaryDirectory('connection-role');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $result = $library->getDb()->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND sql IS NOT NULL");
        self::assertNotFalse($result);

        $tables = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string, sql: string} $row */
            $tables[$row['name']] = $row['sql'];
        }

        return $tables;
    }
}
