<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeProof;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which proofs say which episode a file is without resting on a number. */
final class EpisodeProofTest extends TestCase
{
    /** @param list<EpisodeProof> $proofs */
    #[DataProvider('masks')]
    public function testAMaskIdentifiesTheEpisodeOnlyByANameADateOrAConvertedId(array $proofs, bool $identifies): void
    {
        $mask = array_reduce($proofs, static fn(int $mask, EpisodeProof $proof): int => $mask | $proof->value, 0);

        self::assertSame($identifies, EpisodeProof::identifies($mask));
    }

    /** @return iterable<string, array{list<EpisodeProof>, bool}> */
    public static function masks(): iterable
    {
        yield 'no proof' => [[], false];
        yield 'the number alone' => [[EpisodeProof::Number], false];
        yield 'the number and a server ID' => [[EpisodeProof::Number, EpisodeProof::ServerId], false];
        yield 'the number, its place, and its runtime' => [[EpisodeProof::Number, EpisodeProof::Place, EpisodeProof::Runtime], false];
        yield 'a conflict and Sonarr differing' => [[EpisodeProof::Conflict, EpisodeProof::SonarrDiffers], false];
        yield 'a name' => [[EpisodeProof::Name, EpisodeProof::Number], true];
        yield 'a similar name' => [[EpisodeProof::Similar], true];
        yield 'a date' => [[EpisodeProof::ServerId, EpisodeProof::Date], true];
        yield 'a converted ID' => [[EpisodeProof::ConvertedId], true];
    }
}
