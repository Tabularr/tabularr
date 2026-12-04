<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Connections\Plex\Services\PlexSectionContext;
use PHPUnit\Framework\TestCase;

final class PlexSectionContextTest extends TestCase
{
    public function testExposesAllConstructorFields(): void
    {
        $ctx = new PlexSectionContext(sectionKey: '3', sectionId: 42, sectionTitle: 'Movies');

        self::assertSame('3', $ctx->sectionKey);
        self::assertSame(42, $ctx->sectionId);
        self::assertSame('Movies', $ctx->sectionTitle);
        self::assertSame('42', $ctx->libraryId());
    }

    public function testSectionIdIsNullable(): void
    {
        $ctx = new PlexSectionContext(sectionKey: '', sectionId: null);

        self::assertNull($ctx->sectionId);
        self::assertNull($ctx->libraryId(), 'An omitted librarySectionID stores NULL, never the string "0".');
    }
}
