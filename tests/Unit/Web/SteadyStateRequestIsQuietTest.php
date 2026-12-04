<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The debug log records state changes, not the steady state.
 *
 * Every one of these services runs on every web request and, on a healthy install,
 * has nothing to report almost every time. Saying so anyway wrote a line apiece per
 * request. Multiplied by the ~50 requests a Media Table page load makes (one per
 * cover image), roughly 150 lines per page load that said only that nothing had
 * happened. At `minimum_log_level = debug` that buried the ~30 lines that carried
 * something. Nobody at the default `info` threshold ever saw it, and the Logger's
 * fast gate makes a suppressed line nearly free, so the cost was never speed: it was
 * a debug log that could not be read, which is the same as not having one.
 *
 * The mechanism is not a "suppress repeated messages" layer in the Logger.
 * That would hide real loops, and it would need per-message state on an object that
 * lives for days in a FrankenPHP worker. Instead each service returns a Result with an
 * empty message, which {@see ResultHandler::log()} already treats as intentional
 * silence. So these tests log through a real ResultHandler into a {@see SpyLogger}: a
 * test against a stubbed handler would prove nothing, because the silence lives in the
 * handler.
 *
 * Both halves are asserted. Silence that also swallows the real event is not a fix, so
 * every "quiet" case here is paired with the state change that must still speak.
 */
final class SteadyStateRequestIsQuietTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SpyLogger $spy;
    private ResultHandler $handler;
    /** @var list<string> */
    private array $tempFiles = [];
    /** @var array<string, mixed> Entries the fake VersionedCache is holding. */
    private array $cacheStore = [];

    protected function setUp(): void
    {
        $this->spy = new SpyLogger();
        $this->handler = new ResultHandler($this->spy);
    }

    protected function tearDown(): void
    {
        $this->tempFiles = [];
    }

    // BackgroundSupervisor

    /**
     * The per-request backstop, and the reason the throttle alone was not enough.
     *
     * Both of these calls are what `WebKernel::ensureBackgroundRunner()` makes on every
     * request. The FIRST is not throttled. Under `php -S` and FrankenPHP-without-workers
     * the container is rebuilt per request, so the throttle is never reached and the full
     * lease read happens every time. Measured on the dev server before this: 20 requests,
     * 20 "heartbeat fresh" lines, 0 throttled ones.
     */
    public function testAnUnforcedSupervisorCheckIsSilentWhetherOrNotItWasThrottled(): void
    {
        $supervisor = $this->supervisorWithFreshLease();

        $supervisor->ensureRunning()->log($this->handler, __METHOD__);
        self::assertSame([], $this->spy->entries, 'the unthrottled backstop check is silent — this is the per-request one');

        $supervisor->ensureRunning()->log($this->handler, __METHOD__);
        self::assertSame([], $this->spy->entries, 'and so is the throttled one');
    }

    /**
     * The paired half. A FORCED check is somebody deliberately asking. A library
     * settings save. So it is rare and it speaks. Without this, the silence above
     * could be a supervisor that stopped checking and nothing would say so.
     */
    public function testAForcedSupervisorCheckStillReportsTheHeartbeat(): void
    {
        $this->supervisorWithFreshLease()->ensureRunning(true)->log($this->handler, __METHOD__);

        self::assertCount(1, $this->spy->entries, 'exactly one line for the deliberate check');
        $debug = $this->spy->messagesAt(LogLevel::Debug);
        self::assertCount(1, $debug);
        self::assertStringContainsString('heartbeat fresh', $debug[0]);
    }

    /**
     * The other half of going silent: the startup banner reads this Result's message,
     * so a silent outcome must not leave it printing `background=` with nothing after it.
     * That is what {@see BackgroundSupervisor::summarize()} exists for, and
     * `WebKernel::ensureBackgroundServices()` is its only caller.
     */
    public function testTheBannerGetsWordsForEverySilentOutcome(): void
    {
        $supervisor = $this->supervisorWithFreshLease();

        $alive = $supervisor->ensureRunning();
        self::assertSame('', $alive->getMessage(), 'precondition: the routine answer is silent');
        self::assertSame(BackgroundSupervisor::ALIVE_SUMMARY, BackgroundSupervisor::summarize($alive));

        $throttled = $supervisor->ensureRunning();
        self::assertSame('', $throttled->getMessage(), 'precondition: the throttled answer is silent');
        self::assertSame(BackgroundSupervisor::ALREADY_CHECKED_SUMMARY, BackgroundSupervisor::summarize($throttled));

        // An outcome that DID something keeps its own words rather than being relabeled.
        self::assertSame(
            'Background runner launched (pid=1234).',
            BackgroundSupervisor::summarize(Result::success('Background runner launched (pid=1234).')),
        );
    }

    // ConfigSettingsHydrator

    /**
     * A settled worker re-hydrates from cache on every request. Nothing changed, so
     * nothing is said.
     */
    public function testHydratingFromAWarmCacheLogsNothing(): void
    {
        $cache = $this->fakeCache();
        $hydrator = $this->hydratorWith($cache);
        $config = $this->configStub();

        // First hydrate fills the cache (and is itself silent. See below).
        $hydrator->hydrate($config)->log($this->handler, __METHOD__);
        $this->spy->entries = [];

        $hydrator->hydrate($config)->log($this->handler, __METHOD__);

        self::assertSame([], $this->spy->entries, 'a cache-hit hydrate writes no log line');
    }

    /**
     * The cold first hydrate is silent too, and that is what makes this hold under BOTH
     * execution models. Under the classic model the container is rebuilt per request, so
     * EVERY hydrate is a cache miss; without this, the fix would have swapped one
     * meaningless per-request line for another. A first load is a cold start, not a
     * reload, and the startup banner already announces the boot.
     */
    public function testTheFirstHydrateOfAProcessIsSilentEvenThoughItLoadsEverything(): void
    {
        $this->hydratorWith($this->fakeCache())->hydrate($this->configStub())
            ->log($this->handler, __METHOD__);

        self::assertSame([], $this->spy->entries, 'a cold first load is a boot, not a reload');
    }

    /**
     * The paired half, and the reason this line is worth keeping at all: a save in
     * this or another worker bumped the namespace, and the new values have now reached
     * this process. That is a real event. It is the mechanism by which a settings
     * change propagates across a FrankenPHP worker pool. And the log now says it
     * instead of saying "loaded" on every request whether or not anything loaded.
     */
    public function testAReloadAfterACacheBumpIsReported(): void
    {
        $cache = $this->fakeCache();
        $hydrator = $this->hydratorWith($cache);
        $config = $this->configStub();

        $hydrator->hydrate($config)->log($this->handler, __METHOD__);
        $this->bumpCache(CacheNamespace::APP_SETTINGS);
        $this->spy->entries = [];

        $hydrator->hydrate($config)->log($this->handler, __METHOD__);

        self::assertCount(1, $this->spy->entries, 'one line, not one per overlay');
        $debug = $this->spy->messagesAt(LogLevel::Debug);
        self::assertCount(1, $debug);
        self::assertStringContainsString('Reloaded', $debug[0]);
        self::assertStringContainsString('app_settings', $debug[0]);
        self::assertStringNotContainsString(
            'config.json',
            $debug[0],
            'only the overlay that actually reloaded is named',
        );
    }

    // Helpers

    private function supervisorWithFreshLease(): BackgroundSupervisor
    {
        $lease = self::createStub(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject(
            new ProcessLeaseStatus('tok', 1, 'host', gmdate('Y-m-d H:i:s', time())),
        ));

        return new BackgroundSupervisor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $lease,
            self::createStub(BackgroundLauncher::class),
            $this->handler,
            $this->spy,
        );
    }

    private function hydratorWith(VersionedCache $cache): ConfigSettingsHydrator
    {
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('getAll')->willReturn(Result::successWithArray([]));

        return new ConfigSettingsHydrator(
            $settingsRepo,
            $this->handler,
            $cache,
            new ConfigDocumentLoader(),
        );
    }

    /**
     * A stand-in for {@see VersionedCache} that keeps the half of its contract this
     * test turns on: the loader runs on a MISS and is skipped on a HIT. That is the
     * whole point. A double that always ran the loader (as the hydrator's own unit
     * test deliberately does) could not tell a settled worker from one that just
     * reloaded, and every assertion here is about exactly that difference.
     */
    private function fakeCache(): VersionedCache
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            function (string $namespace, string $key, callable $loader): mixed {
                $fullKey = $namespace . '::' . $key;
                if (!array_key_exists($fullKey, $this->cacheStore)) {
                    $this->cacheStore[$fullKey] = $loader();
                }

                return $this->cacheStore[$fullKey];
            },
        );

        return $cache;
    }

    /** Invalidate a namespace, the way a settings save bumps its version. */
    private function bumpCache(string $namespace): void
    {
        foreach (array_keys($this->cacheStore) as $fullKey) {
            if (str_starts_with($fullKey, $namespace . '::')) {
                unset($this->cacheStore[$fullKey]);
            }
        }
    }

    private function configStub(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->writeConfigJson());

        return $config;
    }

    private function writeConfigJson(): string
    {
        $path = $this->createTemporaryDirectory('steady-state-hydrator') . '/steady-state-hydrator.json';
        file_put_contents($path, (string) json_encode(['global_config' => []]));
        $this->tempFiles[] = $path;

        return $path;
    }
}
