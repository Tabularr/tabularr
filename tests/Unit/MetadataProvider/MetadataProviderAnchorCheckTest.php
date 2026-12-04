<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\MetadataProvider\MetadataProviderAnchorCheck;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use PHPUnit\Framework\TestCase;

/** Which holders of one provider record lose it to the others. */
final class MetadataProviderAnchorCheckTest extends TestCase
{
    public function testWhenTwoTitlesTheManagerTellsApartEachConfirmTheRecordEveryHolderIsRefused(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, 2, '2:10', ['tmdb' => '467113', 'imdb' => 'tt6900001'], true),
            self::holder(2, 3, '2:11', ['tmdb' => '681483', 'imdb' => 'tt7000002'], true),
            self::holder(3, 0, '2:12', ['tmdb' => '999999'], false),
        ]);

        self::assertSame([1 => true, 2 => true, 3 => true], $refused);
    }

    public function testAPersonsMatchKeepsTheRecordWhenAnotherTitleAlsoConfirmsIt(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, MetadataProviderAnchor::PERSON_RANK, '2:10', ['tmdb' => '1'], true),
            self::holder(2, 3, '2:11', ['tmdb' => '2'], true),
        ]);

        self::assertSame([2 => true], $refused);
    }

    public function testWithOneConfirmingTitleEachHolderAStrongerAnchorOutranksIsRefused(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, 2, '2:10', ['tmdb' => '1'], true),
            self::holder(2, 1, '2:11', ['tmdb' => '2'], false),
            self::holder(3, 1, '2:12', ['tmdb' => '3'], false),
        ]);

        self::assertSame([2 => true, 3 => true], $refused);
    }

    public function testOneWorkInTwoManagerInstancesIsNeverRefusedForSharingItsRecord(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, 3, '2:10', ['tmdb' => '329865', 'imdb' => 'tt2543164'], true),
            self::holder(2, 2, '4:77', ['tmdb' => '329865', 'imdb' => 'tt2543164'], true),
        ]);

        self::assertSame([], $refused);
    }

    public function testTwoTitlesOfOneManagerEntryAreNotToldApart(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, 3, '2:10', ['tmdb' => '1'], true),
            self::holder(2, 0, '2:10', ['tmdb' => '1'], true),
        ]);

        self::assertSame([], $refused);
    }

    public function testAFilesRecordIsRefusedForAnotherTitlesAndTakesItFromNone(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, 2, '2:10', ['tmdb' => '1'], true),
            self::holder(2, MetadataProviderAnchor::NFO_RANK, '2:11', ['tmdb' => '2'], true),
        ]);

        self::assertSame([2 => true], $refused);
    }

    public function testTwoTitlesThatConfirmOneRecordByTheirFilesLoseItBoth(): void
    {
        $refused = MetadataProviderAnchorCheck::refusedHolders([
            self::holder(1, MetadataProviderAnchor::NFO_RANK, '2:10', ['tmdb' => '1'], true),
            self::holder(2, MetadataProviderAnchor::NFO_RANK, '2:11', ['tmdb' => '2'], true),
            self::holder(3, 0, '2:12', ['tmdb' => '3'], false),
        ]);

        self::assertEquals([1 => true, 2 => true, 3 => true], $refused);
    }

    public function testAFilesIdRanksBelowAMediaServersWithTheConflictFlagAndAboveASearch(): void
    {
        $server = new MetadataProviderAnchor('1', MetadataProviderMatchKind::SourceId, 'plex', ExternalIdScheme::Tmdb, true);
        $search = new MetadataProviderAnchor('1', MetadataProviderMatchKind::Search, null, null);
        foreach ([MetadataProviderMatchKind::SourceId, MetadataProviderMatchKind::ConvertedId] as $kind) {
            $file = new MetadataProviderAnchor('1', $kind, MetadataProviderAnchor::NFO_SOURCE, ExternalIdScheme::Tmdb);
            self::assertLessThan($server->rank(), $file->rank());
            self::assertGreaterThan($search->rank(), $file->rank());
        }
    }

    /**
     * @param array<string, string> $managerIds
     * @return array{titleId: int, rank: int, managerKey: string, managerIds: array<string, string>, confirmed: bool, row: null}
     */
    private static function holder(int $titleId, int $rank, string $managerKey, array $managerIds, bool $confirmed): array
    {
        return ['titleId' => $titleId, 'rank' => $rank, 'managerKey' => $managerKey, 'managerIds' => $managerIds, 'confirmed' => $confirmed, 'row' => null];
    }
}
