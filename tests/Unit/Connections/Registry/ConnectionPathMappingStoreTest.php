<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPathMappingStore;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/**
 * The config-backed store for a connection's path mappings.
 *
 * Two things it must get right, both of which the retired table version got wrong:
 * connections are addressed by their config KEY (the mirror's integer id is assigned by
 * insert order and can be reassigned), and a write to one connection leaves every other
 * connection's rules exactly as they were.
 *
 * The write goes through a REAL {@see ConfigJsonStore} over a temporary file rather than
 * a mocked one. The bug this class had was not in what it decided to save but in *when it
 * read what it saved over*, and a mock that records the payload it is handed cannot see
 * that: it has no document, so it cannot have a stale one.
 */
final class ConnectionPathMappingStoreTest extends TestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        $this->configPath = UnusedTempPath::with('cfg-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->configPath);
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private function connection(string $id, string $address = 'media-server.example.com', array $mappings = []): Connection
    {
        return new Connection($id, ucfirst($id), 'radarr', true, $address, 7878, false, '', 'key', '', $mappings);
    }

    /**
     * config.json as the store's connections describe it, so the file and the registry
     * start out agreeing the way they do in a running app.
     *
     * @param list<Connection> $connections
     */
    private function writeConfigFor(array $connections): void
    {
        $document = ['connections' => []];
        foreach ($connections as $connection) {
            $document['connections'][$connection->id] = $connection->toArray();
        }
        file_put_contents($this->configPath, (string) json_encode($document, JSON_PRETTY_PRINT));
    }

    /**
     * The document as it currently sits on disk.
     *
     * @return array<string, mixed>
     */
    private function readDocument(): array
    {
        $decoded = json_decode((string) file_get_contents($this->configPath), true);
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * One stored connection, as a plain array.
     *
     * @return array<string, mixed>
     */
    private function storedConnection(string $configKey): array
    {
        $document = $this->readDocument();
        $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
        $connection = $connections[$configKey] ?? null;

        $out = [];
        foreach (is_array($connection) ? $connection : [] as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /** Replace the whole document, standing in for another writer committing to the file. */
    private function writeDocument(mixed $document): void
    {
        file_put_contents($this->configPath, (string) json_encode($document, JSON_PRETTY_PRINT));
    }

    /**
     * One connection's rules as the FILE now holds them.
     *
     * @return list<array{remote: string, local: string}>
     */
    private function storedMappings(string $configKey): array
    {
        $mappings = $this->storedConnection($configKey)['path_mappings'] ?? [];

        $out = [];
        foreach (is_array($mappings) ? $mappings : [] as $mapping) {
            if (is_array($mapping)) {
                $out[] = [
                    'remote' => is_string($mapping['remote'] ?? null) ? $mapping['remote'] : '',
                    'local'  => is_string($mapping['local'] ?? null) ? $mapping['local'] : '',
                ];
            }
        }

        return $out;
    }

    /** @param list<Connection> $connections */
    private function registry(array $connections): ConnectionRegistry
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $registry->method('getConnection')->willReturnCallback(
            static function (?string $id) use ($connections): ?Connection {
                foreach ($connections as $connection) {
                    if ($connection->id === $id) {
                        return $connection;
                    }
                }

                return null;
            },
        );

        return $registry;
    }

    /** @param list<Connection> $connections */
    private function store(array $connections, bool $writeConfig = true): ConnectionPathMappingStore
    {
        if ($writeConfig) {
            $this->writeConfigFor($connections);
        }

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $resultHandler = self::createStub(ResultHandler::class);

        return new ConnectionPathMappingStore(
            $this->registry($connections),
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $cache, $resultHandler),
            $config,
            $cache,
            $resultHandler,
        );
    }

    public function testItListsEveryConnectionWithItsRules(): void
    {
        $store = $this->store([
            $this->connection('radarr', mappings: [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('sonarr'),
        ]);

        $rows = $store->listAll();

        self::assertCount(2, $rows);
        self::assertSame('radarr', $rows[0]['key']);
        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $rows[0]['mappings']);
        self::assertSame([], $rows[1]['mappings']);
    }

    /** A save must be surgical: one connection's rules change, nobody else's do. */
    public function testSavingOneConnectionLeavesTheOthersAlone(): void
    {
        $store = $this->store([
            $this->connection('radarr'),
            $this->connection('sonarr', mappings: [['remote' => '/tv', 'local' => 'T:']]),
        ]);

        self::assertTrue($store->replaceFor('radarr', [['remote' => '/movies', 'local' => 'M:']])->isSuccess());

        self::assertSame([['remote' => '/movies', 'local' => 'M:']], $this->storedMappings('radarr'));
        self::assertSame([['remote' => '/tv', 'local' => 'T:']], $this->storedMappings('sonarr'));
    }

    /**
     * The lost update.
     *
     * The store used to build its payload from a registry snapshot taken before the write
     * and hand that whole snapshot over, replacing every connection. Anything committed to
     * the file between the two. Here, a second tab saving another connection's rules.
     * was put back as it had been, with no error and nothing to notice it by. The edit now
     * happens against the document the write itself re-reads, so a change it never saw
     * survives it.
     */
    public function testAConcurrentChangeToAnotherConnectionSurvivesThisSave(): void
    {
        $store = $this->store([
            $this->connection('radarr'),
            $this->connection('sonarr'),
        ]);

        // Committed by someone else after this store read the world, before it writes.
        $document = $this->readDocument();
        $sonarr = $this->storedConnection('sonarr');
        $sonarr['path_mappings'] = [['remote' => '/tv', 'local' => 'T:']];
        $sonarr['name'] = 'Renamed In Another Tab';
        $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
        $connections['sonarr'] = $sonarr;
        $document['connections'] = $connections;
        $this->writeDocument($document);

        self::assertTrue($store->replaceFor('radarr', [['remote' => '/movies', 'local' => 'M:']])->isSuccess());

        self::assertSame([['remote' => '/movies', 'local' => 'M:']], $this->storedMappings('radarr'));
        self::assertSame([['remote' => '/tv', 'local' => 'T:']], $this->storedMappings('sonarr'));
        self::assertSame('Renamed In Another Tab', $this->storedConnection('sonarr')['name'] ?? null);
    }

    /**
     * The prefixes reach the file canonical, because this write no longer travels through
     * the whole-payload normalizer that used to do it.
     */
    public function testPrefixesAreCanonicalisedAndDeduplicatedBeforeStorage(): void
    {
        $store = $this->store([$this->connection('radarr')]);

        $result = $store->replaceFor('radarr', [
            ['remote' => '/media/', 'local' => 'Z:\\'],
            ['remote' => '/media', 'local' => 'Z:'],
            ['remote' => '  /media//tv//  ', 'local' => 'T:'],
        ]);

        self::assertTrue($result->isSuccess());
        $expected = [['remote' => '/media', 'local' => 'Z:'], ['remote' => '/media/tv', 'local' => 'T:']];
        self::assertSame($expected, $this->storedMappings('radarr'));
        // The echo back is the STORED spelling, which is what the editor redraws from.
        self::assertSame($expected, $result->getValue());
    }

    public function testAnUnknownConnectionIsRefusedWithoutWriting(): void
    {
        $store = $this->store([$this->connection('radarr')]);
        $before = (string) file_get_contents($this->configPath);

        self::assertTrue($store->replaceFor('nope', [])->isFailure());
        self::assertSame($before, (string) file_get_contents($this->configPath));
    }

    /**
     * Deleted in another tab while this dialog sat open: the registry still remembers it,
     * config.json does not. Reporting success over a write that changed nothing would tell
     * the user their rules were saved somewhere.
     */
    public function testAConnectionDeletedSinceTheDialogOpenedIsReportedNotSilentlyDropped(): void
    {
        $store = $this->store([$this->connection('radarr'), $this->connection('sonarr')]);

        $document = $this->readDocument();
        $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
        unset($connections['radarr']);
        $document['connections'] = $connections;
        $this->writeDocument($document);

        self::assertTrue($store->replaceFor('radarr', [['remote' => '/movies', 'local' => 'M:']])->isFailure());
    }

    /**
     * The suggestion is scoped to the same ADDRESS, because the shared fact is the host
     * filesystem. One production config had the identical three rules pasted into five
     * connections, all pointing at one box.
     */
    public function testSuggestionsComeFromConnectionsAtTheSameAddress(): void
    {
        $store = $this->store([
            $this->connection('radarr', 'mediabox.example.com'),
            $this->connection('sonarr', 'mediabox.example.com', [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('elsewhere', 'other.example.com', [['remote' => '/other', 'local' => 'Q:']]),
        ]);

        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $store->suggestionsFor('radarr'));
    }

    /** Its own rules are never offered back to it. */
    public function testAConnectionIsNotItsOwnSuggestion(): void
    {
        $store = $this->store([$this->connection('radarr', 'box', [['remote' => '/media', 'local' => 'Z:']])]);

        self::assertSame([], $store->suggestionsFor('radarr'));
    }

    /** Two siblings offering the same rule offer it once. */
    public function testDuplicateSuggestionsCollapse(): void
    {
        $store = $this->store([
            $this->connection('radarr', 'box'),
            $this->connection('sonarr', 'box', [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('plex', 'box', [['remote' => '/media', 'local' => 'Z:']]),
        ]);

        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $store->suggestionsFor('radarr'));
    }
    /**
     * The dedupe key joins the two halves with a NUL, which is the one byte a path
     * cannot contain. Without a separator, `{/media, /x}` and `{/media/x, ''}` produce the
     * same key and the second rule is silently dropped from the suggestions. A rule the
     * user then has to rediscover by hand, on the screen whose whole job is to save them
     * that.
     */
    public function testTwoRulesThatConcatenateAlikeAreStillOfferedSeparately(): void
    {
        $store = $this->store([
            $this->connection('radarr', 'box'),
            $this->connection('sonarr', 'box', [
                ['remote' => '/media', 'local' => '/x'],
                ['remote' => '/media/x', 'local' => ''],
            ]),
        ]);

        self::assertSame([
            ['remote' => '/media', 'local' => '/x'],
            ['remote' => '/media/x', 'local' => ''],
        ], $store->suggestionsFor('radarr'));
    }

    /**
     * A rule that differs only in its LOCAL half is a different rule. The same remote
     * mounted at two drive letters is exactly the case a second connection exists to
     * describe. And the reverse: the same local from two remotes.
     */
    public function testRulesDifferingInEitherHalfAreBothOffered(): void
    {
        $store = $this->store([
            $this->connection('radarr', 'box'),
            $this->connection('sonarr', 'box', [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('plex', 'box', [['remote' => '/media', 'local' => 'Y:']]),
            $this->connection('lidarr', 'box', [['remote' => '/music', 'local' => 'Y:']]),
        ]);

        self::assertSame([
            ['remote' => '/media', 'local' => 'Z:'],
            ['remote' => '/media', 'local' => 'Y:'],
            ['remote' => '/music', 'local' => 'Y:'],
        ], $store->suggestionsFor('radarr'));
    }

    /**
     * A duplicate is skipped, not a stopping point: a sibling repeating a rule already
     * seen must not end the sweep and cost every rule the connections behind it hold.
     */
    public function testADuplicateRuleDoesNotStopTheRulesBehindIt(): void
    {
        $store = $this->store([
            $this->connection('radarr', 'box'),
            $this->connection('sonarr', 'box', [['remote' => '/media', 'local' => 'Z:']]),
            $this->connection('plex', 'box', [
                ['remote' => '/media', 'local' => 'Z:'],
                ['remote' => '/music', 'local' => 'Y:'],
            ]),
        ]);

        self::assertSame([
            ['remote' => '/media', 'local' => 'Z:'],
            ['remote' => '/music', 'local' => 'Y:'],
        ], $store->suggestionsFor('radarr'));
    }

    /**
     * The host match is on the address alone, case-insensitively and after trimming.
     * config.json is hand-edited, and `Box ` and `box` are one machine.
     */
    #[DataProvider('addressesThatAreTheSameHost')]
    public function testTheHostMatchIgnoresCaseAndSurroundingSpace(string $mine, string $theirs): void
    {
        $store = $this->store([
            $this->connection('radarr', $mine),
            $this->connection('sonarr', $theirs, [['remote' => '/media', 'local' => 'Z:']]),
        ]);

        self::assertSame([['remote' => '/media', 'local' => 'Z:']], $store->suggestionsFor('radarr'));
    }

    /** @return array<string, array{string, string}> */
    public static function addressesThatAreTheSameHost(): array
    {
        return [
            'identical'          => ['box.example.com', 'box.example.com'],
            'a case difference'  => ['Box.Example.COM', 'box.example.com'],
            'leading space'      => ['  box.example.com', 'box.example.com'],
            'trailing space'     => ['box.example.com  ', 'box.example.com'],
            'space on both sides' => [' box.example.com ', ' BOX.example.com '],
        ];
    }

    /**
     * A connection with no address of its own is offered nothing: an empty address matches
     * every other empty one, and inheriting a path map from an unrelated service is worse
     * than offering none.
     */
    public function testAConnectionWithNoAddressIsOfferedNothing(): void
    {
        $store = $this->store([
            $this->connection('radarr', ''),
            $this->connection('sonarr', '', [['remote' => '/media', 'local' => 'Z:']]),
        ]);

        self::assertSame([], $store->suggestionsFor('radarr'));
    }

    /** An unknown connection is offered nothing rather than every rule in the file. */
    public function testAnUnknownConnectionIsOfferedNothing(): void
    {
        $store = $this->store([$this->connection('sonarr', 'box', [['remote' => '/media', 'local' => 'Z:']])]);

        self::assertSame([], $store->suggestionsFor('not-a-connection'));
    }

    /**
     * `listAll()` reports each connection's four fields from their own properties. They
     * are all strings on one object, so a swapped pair renders a connection list whose
     * type column shows names. Plausible enough to survive a glance.
     */
    public function testEveryListedFieldComesFromItsOwnProperty(): void
    {
        $store = $this->store([
            new Connection('the-id', 'The Name', 'sonarr', true, 'the.address', 8989, false, '', 'k', '', [
                ['remote' => '/media', 'local' => 'Z:'],
            ]),
        ]);

        self::assertSame([[
            'key'      => 'the-id',
            'name'     => 'The Name',
            'type'     => 'sonarr',
            'address'  => 'the.address',
            'mappings' => [['remote' => '/media', 'local' => 'Z:']],
        ]], $store->listAll());
    }
}
