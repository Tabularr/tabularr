<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Library\Scanner\Parallel\MetadataProviderLaneRounds;
use PHPUnit\Framework\TestCase;

/** Which titles a provider lane's next round works. */
final class MetadataProviderLaneRoundsTest extends TestCase
{
    public function testEveryTitleIsDueUntilARoundWorksIt(): void
    {
        $rounds = new MetadataProviderLaneRounds([3, 1, 2]);

        self::assertSame([1, 2, 3], $rounds->due([]));
        $rounds->worked([1, 2, 3], [1 => 'a', 2 => 'b', 3 => 'c'], []);
        self::assertSame([], $rounds->due([1 => 'a', 2 => 'b', 3 => 'c']));
        self::assertFalse($rounds->isOpen(2), 'A round settled it.');
    }

    public function testALeftTitleStaysDueUntilARoundSettlesIt(): void
    {
        $rounds = new MetadataProviderLaneRounds([1, 2]);
        $rounds->worked([1, 2], [1 => 'a', 2 => 'b'], [2]);

        self::assertSame([2], $rounds->due([1 => 'a', 2 => 'b']));
        self::assertTrue($rounds->isOpen(2), 'A left title is still open, so a forced pass still forces it.');
        self::assertFalse($rounds->isOpen(1));
        $rounds->worked([2], [2 => 'b'], []);
        self::assertSame([], $rounds->due([1 => 'a', 2 => 'b']));
        self::assertFalse($rounds->isOpen(2));
    }

    public function testATitleWhoseAnchorInputsChangedIsDueAgain(): void
    {
        $rounds = new MetadataProviderLaneRounds([1, 2]);
        $rounds->worked([1, 2], [1 => 'a', 2 => 'b'], []);

        self::assertSame([2], $rounds->due([1 => 'a', 2 => 'changed']));
        self::assertSame([], $rounds->due([1 => 'a']), 'A title whose digest could not be read keeps its standing.');
    }

    /**
     * Rounds saved through JSON and read back answer every later question as the rounds that were
     * never saved, over random scopes, rounds, additions, and moved digests, so a lane that ends
     * and starts again works the same titles in every round.
     */
    public function testRoundsReadBackFromTheirSaveBehaveAsTheOriginalUnderRandomRounds(): void
    {
        mt_srand(20261129);
        for ($case = 0; $case < 300; $case++) {
            $original = new MetadataProviderLaneRounds(self::someIds(1, 30));
            $saved = $original;
            for ($step = 0; $step < 6; $step++) {
                $digests = [];
                foreach ($original->titleIds() as $titleId) {
                    $digests[$titleId] = mt_rand(0, 3) === 0 ? 'moved-' . $step : 'd' . $titleId;
                }
                $due = $original->due($digests);
                $left = array_values(array_filter($due, static fn(): bool => mt_rand(0, 2) === 0));
                $added = self::someIds(25, 40);
                foreach ([$original, $saved] as $rounds) {
                    $rounds->worked($due, $digests, $left);
                    $rounds->add($added);
                }
                $saved = MetadataProviderLaneRounds::fromSaved(self::stored($saved->toSaved()));
                $probe = [];
                foreach ($original->titleIds() as $titleId) {
                    $probe[$titleId] = mt_rand(0, 2) === 0 ? 'other' : $digests[$titleId] ?? 'new';
                }
                self::assertSame($original->due($probe), $saved->due($probe), 'Case ' . $case . ', step ' . $step);
                self::assertSame($original->titleIds(), $saved->titleIds());
                foreach ($original->titleIds() as $titleId) {
                    self::assertSame($original->isOpen($titleId), $saved->isOpen($titleId));
                }
            }
        }
    }

    /** A damaged save can only make a title due again, never drop one from the scope's rounds. */
    public function testADamagedSaveMakesTitlesDueAndNeverDropsOne(): void
    {
        $rounds = MetadataProviderLaneRounds::fromSaved(['scope' => [1, 2, 3], 'fresh' => 'broken', 'left' => [9], 'digests' => [1 => 'a', 9 => 'z']]);

        self::assertSame([2, 3], $rounds->due([1 => 'a']), 'The titles no round is known to have worked are due.');
        self::assertSame([1, 2, 3], $rounds->titleIds());
    }

    /** @return list<int> A few distinct ids in the range, in a random order. */
    private static function someIds(int $from, int $to): array
    {
        $ids = [];
        for ($i = mt_rand(0, 8); $i > 0; $i--) {
            $ids[mt_rand($from, $to)] = true;
        }

        return array_keys($ids);
    }

    public function testATitleAddedLaterIsDueOnceAndAnAddedTwiceTitleIsNotNew(): void
    {
        $rounds = new MetadataProviderLaneRounds([1]);
        $rounds->worked([1], [1 => 'a'], []);

        self::assertSame([2], $rounds->add([1, 2]));
        self::assertSame([2], $rounds->due([1 => 'a']));
        self::assertSame([1, 2], $rounds->titleIds());
        self::assertTrue($rounds->isOpen(2));
    }

    /**
     * Sends a saved state through JSON and back, as runtime.db stores it.
     *
     * @param array<string, mixed> $saved
     *
     * @return array<mixed>
     */
    private static function stored(array $saved): array
    {
        $decoded = json_decode((string) json_encode($saved), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
