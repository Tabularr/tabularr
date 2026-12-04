<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;

final class TitleMetadataTest extends TestCase
{
    public function testConstructAndReadAllFields(): void
    {
        $meta = new TitleMetadata(
            titlePath  : '/media/shows/Breaking Bad (2008)',
            title      : 'Breaking Bad',
            releaseYear: 2008,
            tvdbId     : 81189,
            tmdbId     : 1396,
        );

        self::assertSame('/media/shows/Breaking Bad (2008)', $meta->getTitlePath());
        self::assertSame('Breaking Bad', $meta->getTitle());
        self::assertSame(2008, $meta->getReleaseYear());
        self::assertSame(81189, $meta->getTvdbId());
        self::assertSame(1396, $meta->getTmdbId());
    }

    public function testNullableFieldsCanBeNull(): void
    {
        $meta = new TitleMetadata(
            titlePath  : '/media/shows/Unknown Show',
            title      : 'Unknown Show',
            releaseYear: null,
            tvdbId     : null,
            tmdbId     : null,
        );

        self::assertNull($meta->getReleaseYear());
        self::assertNull($meta->getTvdbId());
        self::assertNull($meta->getTmdbId());
    }

    public function testTitlePathIsRequired(): void
    {
        $meta = new TitleMetadata('/path', 'Title', null, null, null);
        self::assertSame('/path', $meta->getTitlePath());
    }

    public function testKindDefaultsToNullAndIsCarriedWhenProvided(): void
    {
        self::assertNull((new TitleMetadata('/p', 'T', null, null, null))->getKind());
        self::assertSame('album', (new TitleMetadata('/p', 'T', null, null, null, 'album'))->getKind());
    }
}
