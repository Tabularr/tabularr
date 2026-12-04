<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\MediaManager\MediaManagerPathContext;
use PHPUnit\Framework\TestCase;

/** The Servarr adapter describes the connection that owns a path in the media manager's terms. */
final class ServarrPathContextsTest extends TestCase
{
    public function testItDescribesTheOwningConnection(): void
    {
        self::assertEquals(
            new MediaManagerPathContext('sonarr', 'Main', notifiesOnChanges: true),
            $this->contextsAnswering($this->context('sonarr', 'Main', true))->contextFor('/series/show'),
        );
        self::assertEquals(
            new MediaManagerPathContext('radarr', '', notifiesOnChanges: false),
            $this->contextsAnswering($this->context('radarr', '', false))->contextFor('/movies/movie'),
        );
    }

    public function testALidarrPathHasAContext(): void
    {
        $context = $this->contextsAnswering($this->context('lidarr', 'Music', true))->contextFor('/music/artist/album');

        self::assertNotNull($context);
    }

    public function testAPathNoConnectionOwnsHasNoContext(): void
    {
        self::assertNull($this->contextsAnswering(null)->contextFor('/nowhere'));
    }

    public function testItsLibraryPathsAreThoseAssignedToTheType(): void
    {
        $processor = $this->createMock(ServarrContextProcessor::class);
        $processor->expects(self::once())->method('assignedLibraryPaths')->with('sonarr')->willReturn(['/series']);

        self::assertSame(['/series'], (new ServarrPathContexts($processor))->libraryPathsOf('Sonarr'));
    }

    private function contextsAnswering(?ServarrContext $context): ServarrPathContexts
    {
        $processor = self::createStub(ServarrContextProcessor::class);
        $processor->method('create')->willReturn($context);

        return new ServarrPathContexts($processor);
    }

    private function context(string $type, string $name, bool $notifies): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/title', 'http://' . $type . '.test', 'api-key', 1, $name, [], ($notifies ? \App\Connections\Registry\ScanRequests::All : \App\Connections\Registry\ScanRequests::Off));
    }
}
