<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\CloseSearchMatch;
use PHPUnit\Framework\TestCase;

/** Covers complete title recognition and candidate edit distances. */
final class CloseSearchMatchTest extends TestCase
{
    public function testExactWordsAndPrefixesHaveZeroDistance(): void
    {
        $matcher = new CloseSearchMatch();

        self::assertSame(0, $matcher->distance(['mandalorian'], 'The Mandalorian'));
        self::assertSame(0, $matcher->distance(['manda'], 'The Mandalorian'));
        self::assertFalse($matcher->matchesTitle(['manda'], 'The Mandalorian'));
        self::assertFalse($matcher->matchesTitle(['nolan'], 'Christopher Nolan'));
        self::assertFalse($matcher->matchesTitle(['burroughs'], 'Burroughs: The Movie'));
    }

    public function testTyposKeepTheirDistances(): void
    {
        $matcher = new CloseSearchMatch();

        self::assertSame(2, $matcher->distance(['burroughs'], 'The Boroughs'));
        self::assertSame(1, $matcher->distance(['frends'], 'Friends'));
        self::assertSame(1, $matcher->distance(['dark', 'knigth'], 'The Dark Knight'));
        self::assertNull($matcher->distance(['different'], 'The Boroughs'));
        self::assertNull($matcher->distance([], 'The Boroughs'));
    }
}
