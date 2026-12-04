<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Matching;

use App\Config\Model\MediaKind;
use App\Core\Utils\Json;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchQuery;
use PHPUnit\Framework\TestCase;

/** What a candidate was scored on: gathered from the query and the details, stored and read back. */
final class MatchCandidateFactsTest extends TestCase
{
    public function testGathersEveryNameTheTitleSignalComparedOnce(): void
    {
        $detail = new MatchDetail('70523', 'Dark', 'Dark', 2017, 'de', ['Dark', ' ', 'Dunkel'], 3420.0, [0 => 2, 1 => 10]);

        $facts = MatchCandidateFacts::of(new MatchQuery(MediaKind::Series, 'Dark', 2017, new MatchEvidence()), 'Dark', '', '', $detail);

        self::assertSame(['Dark', 'Dunkel'], $facts->names);
        self::assertSame([true, 3420.0, [0 => 2, 1 => 10]], [$facts->detailsRead, $facts->runtimeSeconds, $facts->seasonEpisodes]);
    }

    public function testReadsBackWhatItStored(): void
    {
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark', 'Dunkel'], true, 3420.0, [0 => 2, 1 => 10, 2 => 8], 'dark');

        $read = MatchCandidateFacts::fromArray(Json::decodeArrayOrEmpty(Json::encodeValue($facts->toArray()) ?? ''));

        self::assertEquals($facts, $read);
    }

    public function testACandidateStoredBeforeFactsWereKeptHasNone(): void
    {
        self::assertNull(MatchCandidateFacts::fromArray([]));
        self::assertNull(MatchCandidateFacts::fromArray(['ids' => ['tmdb' => '949']]));
    }
}
