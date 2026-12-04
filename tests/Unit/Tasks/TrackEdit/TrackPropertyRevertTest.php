<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\TrackPropertyRevert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The stored record holds only what an edit changed, and a damaged one reads as no record. */
final class TrackPropertyRevertTest extends TestCase
{
    public function testOnlyTheChangedPropertiesOfATrackAreRecorded(): void
    {
        $revert = TrackPropertyRevert::between(
            ['11' => ['title' => null, 'language' => 'eng', 'default' => true], '12' => ['title' => 'Same', 'language' => 'fre', 'default' => false]],
            ['11' => ['title' => 'New', 'language' => 'eng', 'default' => false], '12' => ['title' => 'Same', 'language' => 'fre', 'default' => false]],
            2048,
            1700000000,
        );

        self::assertNotNull($revert);
        self::assertSame([
            'file_size'  => 2048,
            'file_mtime' => 1700000000,
            'tracks'     => [['uid' => '11', 'changes' => [
                'title'   => ['before' => null, 'after' => 'New'],
                'default' => ['before' => true, 'after' => false],
            ]]],
        ], $revert->toArray());
    }

    public function testAnEditThatChangedNothingLeavesNoRecord(): void
    {
        $same = ['11' => ['title' => 'A', 'language' => 'eng']];

        self::assertNull(TrackPropertyRevert::between($same, $same, 1, 1));
    }

    public function testATrackMissingAfterTheEditReadsItsValuesAsGone(): void
    {
        $revert = TrackPropertyRevert::between(['11' => ['title' => 'A']], [], 1, 1);

        self::assertNotNull($revert);
        self::assertSame(['title' => ['before' => 'A', 'after' => null]], $revert->tracks[0]['changes']);
    }

    public function testARecordSurvivesItsJson(): void
    {
        $revert = new TrackPropertyRevert(4096, 1700000001, [
            ['uid' => '18446744073709551615', 'changes' => [
                'title'    => ['before' => null, 'after' => 'New'],
                'language' => ['before' => 'eng', 'after' => 'fre'],
                'forced'   => ['before' => false, 'after' => true],
            ]],
        ]);

        $read = TrackPropertyRevert::fromJson((string) json_encode($revert->toArray()), $problem);

        self::assertNull($problem);
        self::assertEquals($revert, $read);
    }

    #[DataProvider('damagedRecords')]
    public function testADamagedRecordIsNoRecordAndNamesItsProblem(string $json): void
    {
        self::assertNull(TrackPropertyRevert::fromJson($json, $problem));
        self::assertNotEmpty($problem);
    }

    /** @return array<string, array{string}> */
    public static function damagedRecords(): array
    {
        return [
            'not json'        => ['{'],
            'not an object'   => ['12'],
            'no tracks'       => ['{"file_size":1}'],
            'track no uid'    => ['{"tracks":[{"changes":{}}]}'],
            'track no change' => ['{"tracks":[{"uid":"1"}]}'],
            'change a scalar' => ['{"tracks":[{"uid":"1","changes":{"title":"x"}}]}'],
        ];
    }
}
