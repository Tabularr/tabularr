<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\ImageCache\ArtworkFetchDiagnostics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins which upstream answers count as a missing image rather than a source error. */
final class ArtworkFetchDiagnosticsTest extends TestCase
{
    /** @return iterable<string, array{int, string, string, list<string>}> */
    public static function answers(): iterable
    {
        yield 'image' => [200, 'bytes', 'image/png', []];
        yield 'not found' => [404, '', 'application/problem+json', []];
        yield 'Servarr miss under an image-only Accept' => [406, '', '', []];
        yield 'transport failure' => [0, '', '', ['Artwork request failed']];
        yield 'server error' => [503, '', 'text/html', ['Artwork request returned HTTP 503']];
        yield 'auth rejection' => [401, '', '', ['Artwork request returned HTTP 401']];
        yield 'empty body' => [200, '', 'image/png', ['Artwork request returned no image']];
        yield 'web page' => [200, '<html>', 'text/html', ['Artwork request returned no image']];
    }

    /** @param list<string> $errors */
    #[DataProvider('answers')]
    public function testOnlyRealFailuresAreErrors(int $status, string $body, string $contentType, array $errors): void
    {
        $diagnostics = new ArtworkFetchDiagnostics();
        $diagnostics->record($status, $body, $contentType);
        self::assertSame($errors, $diagnostics->errors);
    }
}
