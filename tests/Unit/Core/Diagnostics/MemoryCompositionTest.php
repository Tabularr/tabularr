<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MemoryComponent;
use App\Core\Diagnostics\MemoryComponentKind;
use App\Core\Diagnostics\MemoryComposition;
use PHPUnit\Framework\TestCase;

/**
 * The three readers that split a composition by kind, and the share arithmetic behind
 * the bar widths.
 *
 * {@see MemoryComponentKind} is the load-bearing distinction: a configured *ceiling* and
 * a measured *reading* are both "a number of bytes" by the time they reach the view, and
 * showing a 390 MB SQLite cache limit as 390 MB of usage sends someone hunting a leak
 * that is really an unfilled cache. So the split has to be by kind and the lists have to
 * arrive renumbered. A `foreach` over a filtered array with holes still renders, and a
 * `list<MemoryComponent>` with gaps is a PHPStan lie that only shows up as a JSON object
 * where the endpoint promised an array.
 */
final class MemoryCompositionTest extends TestCase
{
    public function testCeilingsAreRenumberedWhenTheirFirstEntryFollowsAMeasuredComponent(): void
    {
        $measured = new MemoryComponent('PHP', 10, MemoryComponentKind::Measured);
        $ceiling = new MemoryComponent('SQLite', 20, MemoryComponentKind::Ceiling);
        $composition = new MemoryComposition(100, [$measured, $ceiling], false);

        self::assertSame([$ceiling], $composition->ceilings());
    }

    /**
     * `measured()` renumbers, and the fixture is arranged so a filter that does not would
     * be caught: the first Measured component sits at index 1, so the surviving keys are
     * [1, 3] unless they are re-indexed.
     */
    public function testMeasuredComponentsComeBackAsAListWithNoHoles(): void
    {
        $composition = $this->composition();

        $measured = $composition->measured();

        self::assertSame([0, 1], array_keys($measured));
        self::assertSame(['php arena', 'opcache'], array_map(
            static fn(MemoryComponent $c): string => $c->label,
            $measured,
        ));
    }

    /** Same for the ceilings, whose only Ceiling entry is last in the fixture. */
    public function testCeilingComponentsComeBackAsAListWithNoHoles(): void
    {
        $composition = $this->composition();

        $ceilings = $composition->ceilings();

        self::assertSame([0], array_keys($ceilings));
        self::assertSame('sqlite cache ceiling', $ceilings[0]->label);
    }

    /** The remainder is one component or none, never a list. */
    public function testTheRemainderIsTheSingleRemainderKindedComponent(): void
    {
        self::assertSame('unattributed', $this->composition()->remainder()?->label);
    }

    public function testACompositionWithNoRemainderReportsNull(): void
    {
        $composition = new MemoryComposition(
            processBytes: 1000,
            components: [new MemoryComponent('php arena', 400, MemoryComponentKind::Measured)],
            isMultiWorker: false,
        );

        self::assertNull($composition->remainder());
    }

    /**
     * The share is rounded to ONE place, which is the precision the bar labels show.
     *
     * 12,345 of 100,000 is 12.345%: a second place would read 12.35 and a whole number
     * 12, so the assertion pins the precision rather than merely the value.
     */
    public function testAComponentsShareOfTheProcessIsRoundedToOneDecimalPlace(): void
    {
        $component = new MemoryComponent('php arena', 12345, MemoryComponentKind::Measured);

        self::assertSame(12.3, $component->percentOf(100000));
    }

    /**
     * A process total of zero is not a division. It is the reading being unavailable,
     * and every bar is then zero wide.
     */
    public function testAShareOfAnUnreadableProcessTotalIsZero(): void
    {
        $component = new MemoryComponent('php arena', 12345, MemoryComponentKind::Measured);

        self::assertSame(0.0, $component->percentOf(0));
    }

    private function composition(): MemoryComposition
    {
        return new MemoryComposition(
            processBytes: 1000,
            components: [
                new MemoryComponent('sqlite cache ceiling', 500, MemoryComponentKind::Ceiling),
                new MemoryComponent('php arena', 300, MemoryComponentKind::Measured),
                new MemoryComponent('unattributed', 100, MemoryComponentKind::Remainder),
                new MemoryComponent('opcache', 100, MemoryComponentKind::Measured),
            ],
            isMultiWorker: true,
        );
    }
}
