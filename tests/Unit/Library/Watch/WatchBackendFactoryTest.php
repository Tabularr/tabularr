<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Logging\LogChannel;
use App\Core\Platform\HostPlatform;
use App\Library\Watch\DirectoryChangeWatch;
use App\Library\Watch\InotifyWaitProcess;
use App\Library\Watch\WatchBackendFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/** Verifies each host's backend, path forwarding and a separate backend per generation. */
final class WatchBackendFactoryTest extends TestCase
{
    /** Construction forwards paths without opening them or starting a process. */
    public function testTheFactoryBuildsAnUnstartedInotifyBackendWithTheSuppliedPaths(): void
    {
        $paths = ['/media/Shows with spaces', '//server/Movies'];
        $backend = (new WatchBackendFactory(HostPlatform::Linux))->forPaths($paths);

        self::assertInstanceOf(InotifyWaitProcess::class, $backend);
        self::assertFalse($backend->isRunning());
        $command = (new ReflectionMethod(InotifyWaitProcess::class, 'command'))->invoke($backend);
        self::assertIsArray($command);
        self::assertSame($paths, array_slice($command, -count($paths)));
    }

    /** Windows reads through ReadDirectoryChangesW, and construction starts nothing. */
    public function testWindowsGetsAnUnstartedDirectoryChangeBackendWithTheSuppliedPaths(): void
    {
        $paths = ['C:/Media/Shows with spaces', '//server/Movies'];
        $backend = (new WatchBackendFactory(HostPlatform::Windows))->forPaths($paths);

        self::assertInstanceOf(DirectoryChangeWatch::class, $backend);
        self::assertSame(LogChannel::READ_DIRECTORY_CHANGES, $backend->name());
        self::assertFalse($backend->isRunning());
        self::assertSame($paths, (new ReflectionProperty(DirectoryChangeWatch::class, 'paths'))->getValue($backend));
    }

    /** @return iterable<string, array{HostPlatform}> */
    public static function hosts(): iterable
    {
        yield 'Linux' => [HostPlatform::Linux];
        yield 'Windows' => [HostPlatform::Windows];
    }

    /** Generations cannot share the process and buffering state of an earlier backend. */
    #[DataProvider('hosts')]
    public function testEachGenerationGetsItsOwnBackend(HostPlatform $host): void
    {
        $factory = new WatchBackendFactory($host);

        self::assertNotSame($factory->forPaths(['/media/Movies']), $factory->forPaths(['/media/Movies']));
    }
}
