<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Library\FileUse\EncoderQueueProbe;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Each encoder queue level defers exactly its set, the queue is read only when the level
 * reaches it, the encoder's paths go through the connection's mappings, and an encoder that
 * does not answer turns a miss into Unknown.
 */
final class EncoderQueueProbeTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->logger = new SpyLogger();
    }

    public function testInProgressDefersAWorkersFileAndNeverReadsTheQueue(): void
    {
        $probe = $this->probe('in_progress', [['/library/a.mkv']], [['/library/b.mkv']]);

        $verdict = $probe->probe('/library/a.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::ProcessingQueue, $verdict->cause);
        self::assertSame('unmanic', $verdict->connectionType);
        self::assertSame('Lab Unmanic is processing it', $verdict->reason);
        self::assertSame('is processing', $verdict->action);
        self::assertSame(FileUseState::Free, $probe->probe('/library/b.mkv')->state);
        self::assertSame(['in_progress'], $probe->fetches);
    }

    public function testQueuedDefersAWaitingFileToo(): void
    {
        $probe = $this->probe('queued', [['/library/a.mkv']], [['/library/b.mkv']]);

        self::assertSame('Lab Unmanic has it queued', $probe->probe('/library/b.mkv')->reason);
        self::assertSame(FileUseState::InUse, $probe->probe('/library/a.mkv')->state);
        self::assertSame(FileUseState::Free, $probe->probe('/library/c.mkv')->state);
        self::assertSame(['in_progress', 'queued'], $probe->fetches);
    }

    public function testOffAsksNothing(): void
    {
        $probe = $this->probe('off', [['/library/a.mkv']], [['/library/a.mkv']]);

        self::assertSame(FileUseState::Free, $probe->probe('/library/a.mkv')->state);
        self::assertSame([], $probe->fetches);
    }

    public function testTheEncodersPathGoesThroughTheConnectionsMappings(): void
    {
        $probe = $this->probe('queued', [['/library/tv/a.mkv']], [[]], [['remote' => '/library', 'local' => 'Z:/']]);

        self::assertSame(FileUseState::InUse, $probe->probe('Z:\\tv\\a.mkv')->state);
        self::assertSame(FileUseState::Free, $probe->probe('Z:\\tv\\b.mkv')->state);
    }

    public function testEachSetRefreshesOnItsOwnWindow(): void
    {
        $probe = $this->probe('queued', [[], ['/library/a.mkv']], [[], []]);
        self::assertSame(FileUseState::Free, $probe->probe('/library/a.mkv')->state);

        $this->clock->advance(SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS);

        self::assertSame(FileUseState::InUse, $probe->probe('/library/a.mkv')->state);
        self::assertSame(['in_progress', 'queued', 'in_progress'], $probe->fetches);
    }

    public function testAnUnreachableEncoderMakesAMissUnknownAndLogsOnce(): void
    {
        $probe = $this->probe('queued', [['/library/a.mkv'], null, null], [[], []]);
        self::assertSame(FileUseState::InUse, $probe->probe('/library/a.mkv')->state);

        $this->clock->advance(SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS);
        $stale = $probe->probe('/library/a.mkv');
        $miss = $probe->probe('/library/b.mkv');
        $this->clock->advance(SettingsRegistry::FILE_USE_REMOTE_RETRY_SECONDS);
        $probe->probe('/library/b.mkv');

        self::assertSame(FileUseState::InUse, $stale->state);
        self::assertSame(FileUseState::Unknown, $miss->state);
        self::assertSame('Lab Unmanic did not answer, so its queue could not be checked', $miss->reason);
        self::assertSame(['in_progress', 'queued', 'in_progress', 'in_progress'], $probe->fetches);
        self::assertCount(1, array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
    }

    /**
     * @param list<list<string>|null> $inProgress
     * @param list<list<string>|null> $queued
     * @param list<array{remote: string, local: string}> $mappings
     */
    private function probe(string $scope, array $inProgress, array $queued, array $mappings = []): ScriptedEncoderQueueProbe
    {
        $connection = new Connection('unmanic_lab', 'Lab Unmanic', 'unmanic', true, 'unmanic.local', 8888, false, '', '', '', $mappings);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(
            static fn(string $type): array => $type === 'unmanic' ? [$connection] : [],
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://unmanic.local:8888');
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn($scope);

        return new ScriptedEncoderQueueProbe($inProgress, $queued, $registry, $this->clock, $this->logger, $config);
    }
}

/** An {@see EncoderQueueProbe} whose two reads answer from a script, one answer per call. */
final class ScriptedEncoderQueueProbe extends EncoderQueueProbe
{
    /** @var list<string> Which read ran, in order. */
    public array $fetches = [];

    /**
     * @param list<list<string>|null> $inProgress
     * @param list<list<string>|null> $queued
     */
    public function __construct(
        private array $inProgress,
        private array $queued,
        ConnectionRegistry $connectionRegistry,
        SettableMonotonicClock $clock,
        SpyLogger $logger,
        Config $config,
    ) {
        parent::__construct($connectionRegistry, $clock, $logger, $config);
    }

    #[\Override]
    protected function connectionType(): string
    {
        return 'unmanic';
    }

    #[\Override]
    protected function fetchInProgress(Connection $connection, string $baseUrl): ?array
    {
        $this->fetches[] = 'in_progress';

        return array_shift($this->inProgress);
    }

    #[\Override]
    protected function fetchQueued(Connection $connection, string $baseUrl): ?array
    {
        $this->fetches[] = 'queued';

        return array_shift($this->queued);
    }
}
