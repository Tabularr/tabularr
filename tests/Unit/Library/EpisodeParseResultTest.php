<?php

declare(strict_types=1);

namespace Tests\Unit\Library;

use App\Library\ValueObjects\EpisodeParseResult;
use PHPUnit\Framework\TestCase;

final class EpisodeParseResultTest extends TestCase
{
    public function testGetSeason(): void
    {
        $r = new EpisodeParseResult(2, [5]);
        $this->assertSame(2, $r->getSeason());
    }

    public function testGetSeasonNullAllowed(): void
    {
        $r = new EpisodeParseResult(null, []);
        $this->assertNull($r->getSeason());
    }

    public function testGetEpisodes(): void
    {
        $r = new EpisodeParseResult(1, [3, 4, 5]);
        $this->assertSame([3, 4, 5], $r->getEpisodes());
    }

    public function testGetPrimaryEpisodeReturnFirstElement(): void
    {
        $r = new EpisodeParseResult(1, [3, 4, 5]);
        $this->assertSame(3, $r->getPrimaryEpisode());
    }

    public function testGetPrimaryEpisodeReturnsNullWhenEmpty(): void
    {
        $r = new EpisodeParseResult(null, []);
        $this->assertNull($r->getPrimaryEpisode());
    }

    public function testGetEpisodesEmpty(): void
    {
        $r = new EpisodeParseResult(1, []);
        $this->assertSame([], $r->getEpisodes());
    }

    public function testGetAbsoluteNumbers(): void
    {
        $result = new EpisodeParseResult(1, [1, 2, 3], [101, 102, 103]);

        self::assertSame([101, 102, 103], $result->getAbsoluteNumbers());
    }
}
