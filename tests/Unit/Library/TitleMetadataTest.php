<?php

declare(strict_types=1);

namespace Tests\Unit\Library;

use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;

final class TitleMetadataTest extends TestCase
{
    public function testGetters(): void
    {
        $m = new TitleMetadata('/Shows/MyShow', 'My Show', 2020, 12345, 67890);

        $this->assertSame('/Shows/MyShow', $m->getTitlePath());
        $this->assertSame('My Show', $m->getTitle());
        $this->assertSame(2020, $m->getReleaseYear());
        $this->assertSame(12345, $m->getTvdbId());
        $this->assertSame(67890, $m->getTmdbId());
    }

    public function testNullableFieldsAllowNull(): void
    {
        $m = new TitleMetadata('/Movies/Film', 'Film', null, null, null);

        $this->assertNull($m->getReleaseYear());
        $this->assertNull($m->getTvdbId());
        $this->assertNull($m->getTmdbId());
    }

    public function testTitlePathAndTitleAreAlwaysRequired(): void
    {
        $m = new TitleMetadata('/path', 'Title', null, null, null);
        $this->assertSame('/path', $m->getTitlePath());
        $this->assertSame('Title', $m->getTitle());
    }
}
