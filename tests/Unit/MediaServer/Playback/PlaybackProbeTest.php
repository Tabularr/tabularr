<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Playback;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseState;
use App\MediaServer\Playback\PlaybackProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * A file a media server plays or holds paused is deferred, an unreachable server plays
 * nothing, and each connection is asked once per TTL window.
 */
final class PlaybackProbeTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->logger = new SpyLogger();
    }

    public function testAPlayingFileIsDeferredAndNamesItsServer(): void
    {
        $probe = $this->probe([$this->connection('plex_main', 'Plex Main')], ['plex_main' => [['/media/Series/Show/S01E01.mkv']]]);

        $verdict = $probe->probe('/media/Series/Show/S01E01.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::Playback, $verdict->cause);
        self::assertSame('plex', $verdict->connectionType);
        self::assertSame('Plex Main is playing it', $verdict->reason);
    }

    public function testTheServersPathGoesThroughTheConnectionsMappings(): void
    {
        $connection = $this->connection('plex_main', 'Plex Main', [['remote' => '/media', 'local' => 'Z:/']]);
        $probe = $this->probe([$connection], ['plex_main' => [['/media/Movies/Film.mkv']]]);

        self::assertSame(FileUseState::InUse, $probe->probe('Z:\\Movies\\Film.mkv')->state);
        self::assertSame(FileUseState::Free, $probe->probe('Z:\\Movies\\Other.mkv')->state);
    }

    public function testAnUnreachableServerPlaysNothingAndLogsOnce(): void
    {
        $probe = $this->probe([$this->connection('plex_main', 'Plex Main')], ['plex_main' => [['/media/a.mkv'], null, null]]);
        self::assertSame(FileUseState::InUse, $probe->probe('/media/a.mkv')->state);

        $this->clock->advance(SettingsRegistry::FILE_USE_PLAYBACK_TTL_SECONDS);
        $first = $probe->probe('/media/a.mkv');
        $this->clock->advance(SettingsRegistry::FILE_USE_REMOTE_RETRY_SECONDS);
        $second = $probe->probe('/media/a.mkv');

        self::assertSame([FileUseState::Free, FileUseState::Free], [$first->state, $second->state]);
        $verbose = array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Verbose);
        self::assertCount(1, $verbose);
    }

    public function testEachConnectionIsAskedOncePerWindow(): void
    {
        $probe = $this->probe(
            [$this->connection('plex_a', 'A'), $this->connection('plex_b', 'B')],
            ['plex_a' => [[], []], 'plex_b' => [['/media/b.mkv'], ['/media/b.mkv']]],
        );

        self::assertSame('B', $probe->probe('/media/b.mkv')->source);
        self::assertSame(FileUseState::Free, $probe->probe('/media/c.mkv')->state);
        self::assertSame(['plex_a', 'plex_b'], $probe->fetches);

        $this->clock->advance(SettingsRegistry::FILE_USE_PLAYBACK_TTL_SECONDS);
        $probe->probe('/media/c.mkv');
        self::assertSame(['plex_a', 'plex_b', 'plex_a', 'plex_b'], $probe->fetches);
    }

    public function testTheSettingTurnsTheCheckOff(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);
        $probe = $this->probe([$this->connection('plex_main', 'Plex Main')], ['plex_main' => [['/media/a.mkv']]], $config);

        self::assertSame(FileUseState::Free, $probe->probe('/media/a.mkv')->state);
        self::assertSame([], $probe->fetches);
    }

    public function testAConnectionWithoutAnAddressIsNotAsked(): void
    {
        $probe = $this->probe([$this->connection('plex_main', 'Plex Main', [], '')], ['plex_main' => [['/media/a.mkv']]]);

        self::assertSame(FileUseState::Free, $probe->probe('/media/a.mkv')->state);
        self::assertSame([], $probe->fetches);
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private function connection(string $id, string $name, array $mappings = [], string $address = 'plex.local'): Connection
    {
        return new Connection($id, $name, 'plex', true, $address, 32400, false, '', 'token', '', $mappings);
    }

    /**
     * @param list<Connection> $connections
     * @param array<string, list<list<string>|null>> $answers each connection's fetch results, in order
     */
    private function probe(array $connections, array $answers, ?Config $config = null): ScriptedPlaybackProbe
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(
            static fn(string $type): array => $type === 'plex' ? $connections : [],
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://plex.local:32400');

        return new ScriptedPlaybackProbe($answers, $registry, $this->clock, $this->logger, $config);
    }
}

/** A {@see PlaybackProbe} whose fetch answers from a script, one answer per call per connection. */
final class ScriptedPlaybackProbe extends PlaybackProbe
{
    /** @var list<string> The connection id of every fetch, in order. */
    public array $fetches = [];

    /** @param array<string, list<list<string>|null>> $answers */
    public function __construct(
        private array $answers,
        ConnectionRegistry $connectionRegistry,
        SettableMonotonicClock $clock,
        SpyLogger $logger,
        ?Config $config,
    ) {
        parent::__construct($connectionRegistry, $clock, $logger, $config);
    }

    #[\Override]
    protected function connectionTypes(): array
    {
        return ['plex'];
    }

    #[\Override]
    protected function fetchPlayingFiles(Connection $connection, string $baseUrl): ?array
    {
        $this->fetches[] = $connection->id;

        return array_shift($this->answers[$connection->id]);
    }
}
