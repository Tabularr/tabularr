<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Factories;

use App\Core\Logging\LoggerInterface;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Scanner\EpisodeParser;
use PHPUnit\Framework\TestCase;

final class EpisodeParserFactoryTest extends TestCase
{
    private EpisodeParserFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new EpisodeParserFactory(self::createStub(LoggerInterface::class));
    }

    public function testCreateReturnsEpisodeParser(): void
    {
        $result = $this->factory->create('/S(\d+)E(\d+)/i');

        $this->assertInstanceOf(EpisodeParser::class, $result);
    }

    public function testCreateReturnsDistinctInstances(): void
    {
        $a = $this->factory->create('/S(\d+)E(\d+)/i');
        $b = $this->factory->create('/S(\d+)E(\d+)/i');

        $this->assertNotSame($a, $b);
    }

    public function testCreatePassesRangePatternToParser(): void
    {
        // The named-group range pattern is what the factory must hand to the parser.
        // Proof it arrived: a range filename expands to every episode in the span
        // (1,2,3). Had the pattern not reached the parser, only the built-in
        // single-episode fallback would fire and yield just [1].
        $pattern = '/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i';
        $parser = $this->factory->create($pattern);

        $result = $parser->parse('Show - S01E01-E03.mkv');

        $this->assertSame(1, $result->getSeason());
        $this->assertSame([1, 2, 3], $result->getEpisodes());
    }
}
