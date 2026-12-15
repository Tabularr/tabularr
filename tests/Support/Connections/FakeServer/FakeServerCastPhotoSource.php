<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\Connections\Registry\Connection;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\MediaServer\MediaServerCastPhotoSource;

/** Serves `fakeserver` person photos from the first connection it is given, recording each request. */
final class FakeServerCastPhotoSource implements MediaServerCastPhotoSource
{
    /** @var list<array{url: string, connections: list<string>}> the requests, in order */
    public array $requests = [];

    public function types(): array
    {
        return [FakeServerModule::TYPE];
    }

    public function fetchPhoto(string $photoUrl, array $connections, ?ImageValidator $held = null, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        $this->requests[] = [
            'url' => $photoUrl,
            'connections' => array_map(static fn(Connection $connection): string => $connection->id, $connections),
        ];

        return $connections === [] ? null : new CoverImage('fakeserver-photo:' . $connections[0]->id, 'image/jpeg');
    }
}
