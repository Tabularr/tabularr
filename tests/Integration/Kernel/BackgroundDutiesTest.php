<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Core\Background\BackgroundDuties;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredDuty;
use App\Core\Background\DeferredService;
use App\Core\Net\ThisMachineNamesDuty;
use App\Core\Net\ThisMachineNamesFile;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;
use Tests\Support\Logging\SpyLogger;

/**
 * The background runner's whole list of duties, as the container makes it on a new install: every
 * duty runs as often as it is meant to, every service a duty defers can be made, and a runner with
 * nothing to do holds the code of no work it does not do.
 */
final class BackgroundDutiesTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    /**
     * How long after its first tick each duty is asked again, in seconds, on an install with
     * nothing to do. A duty that is added to the runner is named here with the wait it is meant to
     * have, and a change of a wait is a change of how often the runner does that work.
     */
    private const array WAITS = [
        'held-calls'                  => 15,
        'startup-wait'                => 300,
        'scheduling'                  => 30,
        'notification-dispatch'       => 10,
        'script-task-watch'           => 60,
        'job-deadlines'               => 60,
        'task-stalls'                 => 3,
        'run-worker-pulse'            => 15,
        'hls-output'                  => 2,
        'hls-idle'                    => 30,
        'finish-media-server-reads'   => 15,
        'scan-feed-follow-up'         => 15,
        'owed-media-server-scans'     => 15,
        'left-title-folders'          => 60,
        'nfo-reads'                   => 15,
        'save-posters'                => 15,
        'connection-data-clears'      => 60,
        'fetch-other-orders-catch-up' => 60,
        'compress-update-backups'     => PHP_INT_MAX,
        'rebuild-episode-matches'     => 3600,
        'connection-use-owed'         => 600,
        'setup-trigger-urls'          => 1800,
        'reorder-renames'             => 30,
        'subtitle-downloads'          => 5,
        'read-new-subtitles'          => 5,
        'read-speech-profiles'        => 5,
        'watch-history-put-back'      => 15,
        'owed-trash-records'          => 15,
        'stopped-renames'             => 15,
        'stopped-mkv-edits'           => 60,
        'episode-order-groups'        => 2,
        'statistics-writer-backfill'  => 120,
        'mediainfo-derivation'        => 60,
        'connections'                 => 300,
        'plex-provider-host-lookup'   => 5,
        'this-machine-names'          => 300,
        'unfinished-downloads'        => 86400,
        'library-write-recheck'       => 600,
        'refused-share-scans'         => 30,
        'held-folders'                => 30,
        'waiting-folder-ignore'       => 86400,
        'library-root-presence'       => 60,
        'health-notifications'        => 60,
        'watch'                       => 30,
        'runner-memory-release'       => 10,
    ];

    /**
     * The most of the app's classes a new runner's first pass over an install with nothing to do
     * may load beside those its start loaded. It loads about 285. A duty that goes past it takes
     * the services it needs only for its work through `deferred()` in its definition.
     */
    private const int MOST_CLASSES_OF_AN_IDLE_PASS = 330;

    private const array SWITCHED_OFF = ['APP_DISABLE_BACKGROUND_RUNNER', 'APP_DISABLE_JOBS', 'APP_DISABLE_OUTBOUND_REQUESTS'];

    private ResultHandler $handler;

    protected function setUp(): void
    {
        foreach (self::SWITCHED_OFF as $switch) {
            putenv($switch . '=1');
        }
        $this->bootTheApp('background-duties');
        $this->handler = new ResultHandler(new SpyLogger());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        foreach (self::SWITCHED_OFF as $variable) {
            putenv($variable);
        }
        parent::tearDown();
    }

    /** Every duty is due at the runner's first pass, answers to the name it is listed by, and is asked again after its own wait. */
    public function testEveryDutyRunsAsOftenAsItIsMeantTo(): void
    {
        $clock = new SettableMonotonicClock(10_000.0);
        $duties = $this->duties($clock);
        $waits = [];
        foreach ($duties as $duty) {
            self::assertSame(0, $duty->secondsUntilNextTick(), $duty->name() . ' is due at the first pass.');
            $duty->tick()->log($this->handler, __METHOD__);
            $made = $duty->made();
            self::assertInstanceOf(BackgroundDuty::class, $made, $duty->name() . ' is made at its first tick.');
            self::assertSame($made->name(), $duty->name());
            self::assertSame($made->secondsUntilNextTick(), $duty->secondsUntilNextTick(), $duty->name() . ' names its own wait.');
            $waits[$duty->name()] = $duty->secondsUntilNextTick();
        }

        self::assertSame(self::WAITS, $waits);

        $clock->advance(5);
        foreach ($duties as $duty) {
            $made = $duty->made();
            self::assertInstanceOf(BackgroundDuty::class, $made);
            self::assertSame($made->secondsUntilNextTick(), $duty->secondsUntilNextTick(), 'Each duty is asked again when it asks to be.');
        }
    }

    /** Every service a duty defers is made whole by the container once the duty uses it. */
    public function testEveryDeferredServiceCanBeMade(): void
    {
        $deferred = [];
        foreach ($this->duties(new SettableMonotonicClock(10_000.0)) as $duty) {
            $duty->tick()->log($this->handler, __METHOD__);
            $made = $duty->made();
            self::assertNotNull($made);
            $reflection = new ReflectionClass($made);
            foreach ($reflection->getProperties() as $property) {
                $service = $property->isInitialized($made) ? $property->getValue($made) : null;
                if (is_object($service) && (new ReflectionClass($service))->isUninitializedLazyObject($service)) {
                    DeferredService::make($service);
                    $deferred[] = $duty->name() . ' ' . $property->getName();
                }
            }
        }

        self::assertContains('health-notifications health', $deferred);
        self::assertContains('owed-media-server-scans mediaManagers', $deferred);
        self::assertGreaterThanOrEqual(12, count($deferred), implode(', ', $deferred));
    }

    /**
     * A runner whose install has nothing to do holds none of the services of the duties' work, and
     * the class of no user task once a runner or the web server wrote the definitions file.
     */
    public function testAnIdleRunnerLoadsNoServiceOfWorkItDoesNotDo(): void
    {
        $script = $this->appRoot . '/background-runner.php';
        file_put_contents($script, '<?php
            require ' . var_export(dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php', true) . ';
            [, $container] = cli_boot(["formatting" => false]);
            $container->get(\App\Tasks\Execution\TaskCatalogTable::class)->sync();
            $app = static fn(): array => array_values(array_filter(get_declared_classes(), static fn(string $class): bool => str_starts_with($class, "App\\\\")));
            $before = $app();
            foreach ($container->get(\App\Core\Background\BackgroundDuties::class)->all as $duty) {
                if ($duty->name() !== "this-machine-names") {
                    $duty->tick();
                }
            }
            file_put_contents($argv[1], json_encode(["start" => $before, "pass" => array_values(array_diff($app(), $before))]));
        ');
        foreach (['first', 'second'] as $start) {
            $output = shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $script, $this->appRoot . '/' . $start . '.json'])) . ' 2>&1');
            self::assertFileExists($this->appRoot . '/' . $start . '.json', (string) $output);
        }
        $loaded = json_decode((string) file_get_contents($this->appRoot . '/second.json'), true);
        self::assertIsArray($loaded);
        /** @var array{start: list<string>, pass: list<string>} $loaded */
        $all = [...$loaded['start'], ...$loaded['pass']];

        self::assertSame([], array_values(array_filter($all, static fn(string $class): bool => str_starts_with($class, 'App\\Tasks\\User\\'))));
        self::assertSame([], array_values(array_intersect($all, [
            \App\Library\RecentChanges\RecentChangesSync::class,
            \App\MediaServer\Sync\MediaServerSync::class,
            \App\MediaManager\MediaManagerScanSyncs::class,
            \App\Library\Identity\PeopleCreditRouter::class,
            \App\MediaProcessing\Subtitles\Timing\SpeechAligner::class,
            \App\Tasks\System\StoppedMoveTitles::class,
        ])));
        self::assertLessThanOrEqual(self::MOST_CLASSES_OF_AN_IDLE_PASS, count($loaded['pass']), 'A duty made services it has no work for. Defer them in its definition, see ResolvesFromContainer::deferred().');
    }

    /** @return list<DeferredDuty> */
    private function duties(MonotonicClock $clock): array
    {
        $container = $this->app?->getContainer();
        self::assertNotNull($container);
        $container->set(MonotonicClock::class, $clock);
        // Its lookup asks the network for this computer's names, which can take seconds.
        $names = $this->service(ThisMachineNamesFile::class);
        $container->set(ThisMachineNamesDuty::class, \DI\factory(static fn(): ThisMachineNamesDuty => new ThisMachineNamesDuty($names, $clock, static fn(): ?array => null)));

        return $this->service(BackgroundDuties::class)->all;
    }
}
