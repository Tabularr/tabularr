<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ProviderSourceFacts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProviderSourceFacts::class)]
final class ProviderSourceFactsTest extends TestCase
{
    /**
     * A TheTVDB trailer is kept as "name (language): address", and the Sources tab shows it as a
     * link named by the part before the address, so a person can open the trailer. A trailer whose
     * address is no http or https address stays as its text, because only a web address may be a
     * link.
     */
    public function testATrailerWithAWebAddressIsALinkAndAnyOtherStaysText(): void
    {
        $facts = ProviderSourceFacts::of('thetvdb', [], [
            'trailers' => [
                'Official Trailer (eng): https://www.youtube.com/watch?v=abc123',
                'Teaser: Part 2: http://example.com/teaser.mp4',
                'Trailer: javascript:alert(1)',
                'Trailer: ftp://example.com/trailer.mp4',
            ],
        ]);

        self::assertSame([
            ['label' => 'Official Trailer (eng)', 'url' => 'https://www.youtube.com/watch?v=abc123'],
            ['label' => 'Teaser: Part 2', 'url' => 'http://example.com/teaser.mp4'],
            ['label' => 'Trailer: javascript:alert(1)', 'url' => ''],
            ['label' => 'Trailer: ftp://example.com/trailer.mp4', 'url' => ''],
        ], $facts['trailers']);
        self::assertSame([], $facts['detail_lists']);
    }

    /** The trailers never show as a Details list of their own beside the other Details. */
    public function testTrailersLeaveTheOtherDetailsAsTheyAre(): void
    {
        $facts = ProviderSourceFacts::of('thetvdb', [], [
            'trailers' => ['Trailer: https://www.youtube.com/watch?v=one'],
            'awards' => ['Emmy 2020: Drama, won'],
        ]);

        self::assertSame([['label' => 'Trailer', 'url' => 'https://www.youtube.com/watch?v=one']], $facts['trailers']);
        self::assertSame([['label' => 'Awards', 'values' => ['Emmy 2020: Drama, won']]], $facts['detail_lists']);
    }
}
