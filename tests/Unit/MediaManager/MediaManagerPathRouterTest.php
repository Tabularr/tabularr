<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\LogLevel;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerPathRouter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;

/** A path reaches the service its covering connection's type has, and a path nothing covers reaches none. */
final class MediaManagerPathRouterTest extends TestCase
{
    public function testACoveredPathReachesTheServiceOfItsType(): void
    {
        $service = MediaManagerPorts::servarrRecords(self::createStub(ServarrProcessor::class));
        $readers = new MediaManagerFileReaders(MediaManagerPorts::keyed($service));

        self::assertSame($service, MediaManagerPorts::router(new SpyLogger(), 'lidarr')->serviceFor($readers, '/music/Artist'));
    }

    public function testATypeWithNoServiceReachesNone(): void
    {
        $readers = new MediaManagerFileReaders([]);

        self::assertNull(MediaManagerPorts::router(new SpyLogger(), 'sonarr')->serviceFor($readers, '/tv/Show'));
    }

    /** A path no media manager covers says so in the debug line the operation always wrote. */
    public function testAnUncoveredPathReachesNoneAndNamesTheOperation(): void
    {
        $logger = new SpyLogger();
        $router = new MediaManagerPathRouter(MediaManagerPorts::pathContexts(null), $logger);

        self::assertNull($router->serviceFor(new MediaManagerFileReaders([]), '/other/Show', 'getTags'));
        self::assertNull($router->serviceFor(new MediaManagerFileReaders([]), '/other/Show'));

        self::assertSame(
            [[LogLevel::Debug, 'Skipping getTags for unsupported media path: /other/Show']],
            array_map(static fn(array $entry): array => [$entry['level'], $entry['message']], $logger->entries),
        );
    }
}
