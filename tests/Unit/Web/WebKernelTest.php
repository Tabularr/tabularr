<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Config\AppDataRoot;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Events\EventFlusher;
use App\Core\Logging\BootError;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\RequestLogContext;
use App\Core\Models\LogLevel;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\WebKernel;
use DI\Container;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `handle()` against a stubbed container.
 *
 * TABULARR_DATA_DIR, plus dropping resolve()'s process-lifetime memo, keeps anything the kernel
 * writes out of `<checkout>/data`, and a separate process keeps the process-wide state
 * from leaking into the rest of the run. The session rules are tested through a real boot
 * in `Tests\Integration\Web\KernelNetworkAccessTest`, because the session starts past
 * the network gate, which a stubbed container never reaches.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WebKernelTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDataRoot;

    protected function setUp(): void
    {
        $this->tempDataRoot = $this->createTemporaryDirectory('webkernel');

        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        // Close the session first: while it is active the handler holds the sess_*
        // file open, and on Windows an open file cannot be unlinked, so the tree
        // would survive the cleanup below.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

    }

    public function testDispatchRequestCallsBeginRequestOnVersionedCache(): void
    {
        $cache = $this->createMock(VersionedCache::class);
        $cache->expects($this->once())
            ->method('beginRequest');

        $requestLog = new RequestLogContext();
        $container = self::createStub(Container::class);
        $container->method('get')->willReturnCallback(
            static fn(string $id): mixed => match ($id) {
                VersionedCache::class => $cache,
                RequestLogContext::class => $requestLog,
                default => null,
            },
        );

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getStringSetting')->willReturn('');
        $config->method('getLogDir')->willReturn(sys_get_temp_dir());
        $config->method('getLogFile')->willReturn(sys_get_temp_dir() . '/test.log');
        $config->method('getMainLogFile')->willReturn(sys_get_temp_dir() . '/main.log');
        $config->method('getScriptName')->willReturn('test');
        $runOptions->method('isDebug')->willReturn(false);
        $runOptions->method('isLogReasoning')->willReturn(false);
        $runOptions->method('isSilent')->willReturn(true);
        $config->method('getDbDir')->willReturn(sys_get_temp_dir());

        $bootstrap = self::createStub(Bootstrap::class);
        $bootstrap->method('initialize')->willReturn($config);
        $bootstrap->method('getContainer')->willReturn($container);

        $kernel = new WebKernel($bootstrap);
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(false);

        // handle() should not throw. The response may be a 500 but we only care
        // that beginRequest() was called inside dispatchRequest().
        try {
            $kernel->handle($request);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // Expected. The mock environment is incomplete, but beginRequest()
            // should have been called before any failure.
        }
    }

    public function testANewerConfigSchemaRendersTheGateBeforeContainerBoot(): void
    {
        file_put_contents($this->tempDataRoot . '/config.json', json_encode([
            'schema_version' => ConfigSchema::VERSION + 1,
            'global_config'  => [],
        ], JSON_THROW_ON_ERROR));

        $bootstrap = $this->createMock(Bootstrap::class);
        $bootstrap->expects(self::once())->method('deferMigrationsToRunner');
        $bootstrap->expects(self::never())->method('initialize');
        $bootstrap->method('restoreOfferContainer')->willReturn((new Bootstrap())->restoreOfferContainer(['silent' => true]));
        // The browser is on this computer, because the offer refuses a request that names no client.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = (new WebKernel($bootstrap))->handle(new Request('GET', '/media'));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('This Data Comes from a Newer Version', $response->getBody());
        self::assertStringContainsString('No Backup to Go Back To', $response->getBody());
        self::assertStringNotContainsString('Application Error', $response->getBody());
    }

    /** The refusal that answers before the container carries the browser defenses in each of its shapes. */
    public function testEveryPreContainerRefusalCarriesTheHeaderPolicy(): void
    {
        file_put_contents($this->tempDataRoot . '/config.json', json_encode([
            'schema_version' => ConfigSchema::VERSION + 1,
            'global_config'  => [],
        ], JSON_THROW_ON_ERROR));
        $bootstrap = self::createStub(Bootstrap::class);
        $bootstrap->method('restoreOfferContainer')->willReturn((new Bootstrap())->restoreOfferContainer(['silent' => true]));
        $kernel = new WebKernel($bootstrap);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        foreach ([
            'the uptime probe' => new Request('GET', '/api/health'),
            'a JSON client'    => new Request('GET', '/ui/media', [], ['Accept' => 'application/json']),
            'a page'           => new Request('GET', '/media'),
        ] as $shape => $request) {
            $response = $kernel->handle($request);

            self::assertSame(503, $response->getStatusCode(), $shape);
            self::assertSame('nosniff', $response->getHeaders()['X-Content-Type-Options'] ?? null, $shape);
            self::assertSame('DENY', $response->getHeaders()['X-Frame-Options'] ?? null, $shape);
        }
    }

    /**
     * A database directory with the old file name alone is refused before the container,
     * so nothing opens the directory and no empty database appears beside the old file.
     */
    public function testADatabaseUnderItsOldFileNameAloneRendersTheRefusalBeforeContainerBoot(): void
    {
        putenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE);
        $databases = $this->tempDataRoot . '/databases';
        mkdir($databases);
        file_put_contents($databases . '/' . DatabaseDirectoryPreflight::RENAMED_DATABASE_FILE, 'x');

        $bootstrap = $this->createMock(Bootstrap::class);
        $bootstrap->expects(self::never())->method('initialize');
        $kernel = new WebKernel($bootstrap);
        $logged = [];
        BootError::setStderrSink(function (string $line) use (&$logged): void {
            $logged[] = $line;
        });

        try {
            // `php -S` writes the banner before the first request, so it has to hold too.
            $bannerWritten = $kernel->logStartupBanner('background=x');
            $response = $kernel->handle(new Request('GET', '/media'));
            $kernel->warmRuntimeBootstrap();
            $background = $kernel->ensureBackgroundServices();
        } finally {
            BootError::setStderrSink(null);
        }

        self::assertFalse($bannerWritten);
        self::assertStringContainsString('rename media_library.db to tabularr.db', implode('', $logged));
        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('The database file needs its new name', $response->getBody());
        self::assertStringContainsString('rename media_library.db to tabularr.db', $response->getBody());
        self::assertStringContainsString('database file needs its new name', $background);
        self::assertFileDoesNotExist($databases . '/' . MainDatabase::DEFAULT_FILE_NAME);
    }

    /**
     * A migration still pending at the boot check holds the background runner without
     * touching the container, because the lease table it reads is one a migration may
     * reshape. `bin/migrate.php` starts the runner once the migration is done.
     */
    public function testAPendingMigrationHoldsTheBackgroundRunnerWithoutReadingTheLease(): void
    {
        $bootstrap = $this->createMock(Bootstrap::class);
        $bootstrap->method('databaseRefused')->willReturn(false);
        $bootstrap->method('migrationPending')->willReturn(true);
        $bootstrap->expects(self::never())->method('getContainer');

        $background = (new WebKernel($bootstrap))->ensureBackgroundServices();

        self::assertSame('background=Background runner starts when the database migration finishes.', $background);
    }

    /**
     * The work a sent response carries runs in order under the request's log id, a step that
     * throws is logged and the next still runs, and the events the work raised are flushed.
     */
    public function testTheWorkAfterTheResponseRunsEveryStepAndLogsAThrow(): void
    {
        $logger = new SpyLogger();
        $requestLog = new RequestLogContext();
        $flusher = $this->createMock(EventFlusher::class);
        $flusher->expects(self::once())->method('flush');
        $container = self::createStub(Container::class);
        $container->method('get')->willReturnCallback(
            static fn(string $id): mixed => match ($id) {
                LoggerInterface::class => $logger,
                RequestLogContext::class => $requestLog,
                EventFlusher::class => $flusher,
                default => null,
            },
        );
        $bootstrap = self::createStub(Bootstrap::class);
        $bootstrap->method('getContainer')->willReturn($container);
        $thrower = self::createStub(\Countable::class);
        $thrower->method('count')->willThrowException(new \RuntimeException('step failed'));
        $ran = [];
        $response = Response::json(['ok' => true])
            ->afterSend(static function () use (&$ran, $requestLog): void {
                $ran[] = 'first ' . $requestLog->requestId();
            })
            ->afterSend(static function () use ($thrower): void {
                $thrower->count();
            })
            ->afterSend(static function () use (&$ran): void {
                $ran[] = 'third';
            });

        (new WebKernel($bootstrap))->runAfterSend(new Request('POST', '/ui/media/disk-check', requestId: 'abc123'), $response);

        self::assertSame(['first abc123', 'third'], $ran);
        self::assertSame('', $requestLog->requestId());
        self::assertCount(1, $logger->messagesAt(LogLevel::Error));
        self::assertStringContainsString('after the response was sent: step failed', $logger->messagesAt(LogLevel::Error)[0]);
    }

    /** A client that left must not end the request before the work it carries. */
    public function testAResponseWithWorkIsSentThroughToItsEnd(): void
    {
        $container = self::createStub(Container::class);
        $container->method('get')->willReturnCallback(static fn(string $id): mixed => match ($id) {
            LoggerInterface::class => new SpyLogger(),
            RequestLogContext::class => new RequestLogContext(),
            EventFlusher::class => self::createStub(EventFlusher::class),
            default => null,
        });
        $bootstrap = self::createStub(Bootstrap::class);
        $bootstrap->method('getContainer')->willReturn($container);
        $before = ignore_user_abort(false);
        $during = [];
        try {
            ob_start();
            (new WebKernel($bootstrap))->send(new Request('GET', '/'), Response::json([])->afterSend(static function () use (&$during): void {
                $during[] = ignore_user_abort();
            }));
            (new WebKernel($bootstrap))->send(new Request('GET', '/'), Response::json([]));
            $during[] = ignore_user_abort();
        } finally {
            ob_end_clean();
            ignore_user_abort((bool) $before);
        }

        self::assertSame([1, 0], $during, 'the setting covers the work and no request after it');
    }

    /** A response with no work for after it is sent never reaches the container. */
    public function testAResponseWithNoWorkAfterItIsSentTouchesNothing(): void
    {
        $bootstrap = $this->createMock(Bootstrap::class);
        $bootstrap->expects(self::never())->method('getContainer');

        (new WebKernel($bootstrap))->runAfterSend(new Request('GET', '/'), Response::json(['ok' => true]));
    }
}
