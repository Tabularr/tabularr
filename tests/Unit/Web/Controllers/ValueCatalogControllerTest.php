<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Web\Controllers\ValueCatalogController;
use App\Web\Http\Request;
use App\Web\ValueCatalogs\AudioCodecCatalogProvider;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\ValueCatalogProvider;
use App\Web\ValueCatalogs\ValueCatalogRegistry;
use PHPUnit\Framework\TestCase;

final class ValueCatalogControllerTest extends TestCase
{
    public function testItServesEveryNamedCatalogOnce(): void
    {
        $response = $this->controller()->catalogs($this->request('subtitle-format, audio-codec,subtitle-format'));
        $body = $this->decode($response->getBody());

        $catalogs = $body['catalogs'] ?? null;

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($catalogs);
        self::assertSame(['subtitle-format', 'audio-codec'], array_keys($catalogs));
        self::assertSame(
            ['entries' => [['value' => 'srt', 'label' => 'SubRip', 'aliases' => []]], 'library' => ['srt']],
            $catalogs['subtitle-format'],
        );
        $codecs = $catalogs['audio-codec'];
        self::assertIsArray($codecs);
        self::assertNull($codecs['library']);
        self::assertIsArray($codecs['entries']);
        self::assertSame(['value' => 'aac', 'label' => 'AAC', 'aliases' => []], $codecs['entries'][0]);
    }

    public function testAnUnknownIdRefusesTheRequestAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::stringContains('tracks'));
        $response = $this->controller($logger)->catalogs($this->request('subtitle-format,tracks'));
        $body = $this->decode($response->getBody());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'unknown_catalog', 'message' => 'No catalog is named tracks.', 'meta' => ['ids' => ['tracks']]]],
            $body,
        );
    }

    public function testARequestNamingNoCatalogIsRefused(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice');

        self::assertSame(422, $this->controller($logger)->catalogs($this->request(' , '))->getStatusCode());
    }

    public function testACatalogWithNoProviderIsAServerFailure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        self::assertSame(500, $this->controller($logger)->catalogs($this->request('title-tag'))->getStatusCode());
    }

    public function testEmptySegmentsAreIgnoredAndEveryUnknownIdIsReported(): void
    {
        $response = $this->controller()->catalogs($this->request(', subtitle-format, ,audio-codec, '));
        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response->getBody());
        self::assertIsArray($body['catalogs']);
        self::assertSame(['subtitle-format', 'audio-codec'], array_keys($body['catalogs']));

        $response = $this->controller()->catalogs($this->request('tracks,subtitle-format,other,tracks'));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => ['code' => 'unknown_catalog',
            'message' => 'No catalog is named tracks, other.', 'meta' => ['ids' => ['tracks', 'other']]]], $this->decode($response->getBody()));
    }

    public function testUnavailableCatalogCarriesItsErrorCodeAndName(): void
    {
        $response = $this->controller()->catalogs($this->request('title-tag'));
        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => ['code' => 'catalog_unavailable',
            'message' => 'The catalog title-tag could not be read.', 'meta' => []]], $this->decode($response->getBody()));
    }

    private function controller(?LoggerInterface $logger = null): ValueCatalogController
    {
        $logger ??= self::createStub(LoggerInterface::class);
        $subtitleFormats = new readonly class implements ValueCatalogProvider {
            public function catalog(): ValueCatalog
            {
                return ValueCatalog::SubtitleFormat;
            }

            public function supplied(): array
            {
                return [new CatalogEntry('srt', 'SubRip')];
            }

            public function library(): Result
            {
                return Result::successWithArray(['SRT', 'sup']);
            }
        };

        return new ValueCatalogController(
            new ValueCatalogRegistry([$subtitleFormats, new AudioCodecCatalogProvider()], new ResultHandler($logger)),
            $logger,
        );
    }

    private function request(string $ids): Request
    {
        return new Request('GET', '/ui/value-catalogs', ['ids' => $ids]);
    }

    /** @return array<string, mixed> */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
