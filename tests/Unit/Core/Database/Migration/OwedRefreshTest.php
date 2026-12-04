<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use PHPUnit\Framework\TestCase;

/** The payload an owed refresh row stores, and which library paths make a library owe it. */
final class OwedRefreshTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    public function testThePayloadIsASortedListOfDistinctIds(): void
    {
        self::assertSame('[1,3,7]', OwedRefresh::encodeLibraryIds([7, 1, 3, 7]));
        self::assertSame([1, 3, 7], OwedRefresh::decodeLibraryIds('[1,3,7]', $jsonProblem));
    }

    public function testAPayloadThatIsNoListOfIdsNamesNone(): void
    {
        self::assertSame([], OwedRefresh::decodeLibraryIds(null, $jsonProblem));
        self::assertSame([], OwedRefresh::decodeLibraryIds('not json', $jsonProblem));
        self::assertSame([], OwedRefresh::decodeLibraryIds('{"a":"x"}', $jsonProblem));
        self::assertSame([2], OwedRefresh::decodeLibraryIds('[0,-1,"2",2]', $jsonProblem));
    }

    public function testAKindListAffectsOnlyPathsOfThoseKinds(): void
    {
        $refresh = self::refresh([MediaKind::Series]);

        self::assertTrue($refresh->affectsPathType('series'));
        self::assertFalse($refresh->affectsPathType('movie'));
        self::assertFalse($refresh->affectsPathType('unknown'));
    }

    public function testAnEmptyKindListAffectsEveryPath(): void
    {
        $refresh = self::refresh([]);

        self::assertTrue($refresh->affectsPathType('movie'));
        self::assertTrue($refresh->affectsPathType('unknown'));
    }

    /** @param list<MediaKind> $kinds */
    private static function refresh(array $kinds): OwedRefresh
    {
        return new OwedRefresh('key', 'scan-and-update', $kinds, 'Title', 'Benefit.', OwedRefreshCost::Heavy);
    }
}
