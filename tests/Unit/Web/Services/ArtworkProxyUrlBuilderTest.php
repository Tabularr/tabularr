<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\ArtworkProxyUrlBuilder;
use PHPUnit\Framework\TestCase;

/** Verifies the canonical, source-agnostic artwork route shape. */
final class ArtworkProxyUrlBuilderTest extends TestCase
{
    public function testBuildsArtworkUrlFromCanonicalTitleId(): void
    {
        $builder = new ArtworkProxyUrlBuilder();

        self::assertSame('/media/42/artwork?type=poster', $builder->build(42, 'poster'));
        self::assertSame('/media/42/artwork?type=fanart', $builder->build(42, 'fanart'));
        self::assertSame('/media/42/artwork?type=banner', $builder->build(42, 'banner'));
    }

    public function testRejectsMissingTitleId(): void
    {
        $builder = new ArtworkProxyUrlBuilder();

        self::assertSame('', $builder->build(null, 'poster'));
        self::assertSame('', $builder->build(0, 'poster'));
    }
}
