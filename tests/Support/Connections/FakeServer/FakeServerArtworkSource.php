<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;
use App\MediaServer\MediaServerArtworkSource;

/** Serves `fakeserver` art by recording each request and answering with a body that names it. */
final class FakeServerArtworkSource implements MediaServerArtworkSource
{
    /** @var list<array{base_url: string, remote_id: string, kind: string}> the requests, in order */
    public array $requests = [];

    public function types(): array
    {
        return [FakeServerModule::TYPE];
    }

    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, string $remoteId, ArtworkKind $kind, ?ArtworkFetchDiagnostics $diagnostics = null, bool $original = false, ?ImageValidator $held = null): CoverImage
    {
        $this->requests[] = ['base_url' => $baseUrl, 'remote_id' => $remoteId, 'kind' => $kind->value];

        return new CoverImage('fakeserver:' . $remoteId . ':' . $kind->value, 'image/png');
    }
}
