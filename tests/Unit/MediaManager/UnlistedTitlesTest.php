<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\UnlistedTitles;
use PHPUnit\Framework\TestCase;

/** What several passes of a run found that their media managers do not have, and what those titles have in common. */
final class UnlistedTitlesTest extends TestCase
{
    /** A name may hold a colon, start as another count does, be digits alone, or be in any script, and a folder may hold quotes. */
    public function testEveryNameAndFolderComesBackFromTheCountsOfALane(): void
    {
        $names = ['Attic: Sonarr', 'notListed:Sonarr', 'folder:["x","y"]', '4', '0', 'Büro "4K"', 'ソナー'];
        $titles = new UnlistedTitles();
        foreach ($names as $index => $name) {
            $titles->add($name, $index + 1)->noteFolder($name, '/media/' . $name . ' "a", b', $index + 10);
        }
        $titles->noteNone('4')->noteNone('Attic: Sonarr')->noteSome('Attic: Sonarr');

        $read = UnlistedTitles::fromCounts(json_decode((string) json_encode($titles->toCounts()), true));

        self::assertEquals($titles, $read);
        self::assertSame([array_sum(range(1, 7)), 7], [$read->total(), count($read->byConnection())]);
        self::assertSame(['4' => 4], $read->connectionsWithoutAny());
        self::assertSame($titles->toCounts(), $read->toCounts());
    }

    /** The counts of a lane hold other numbers too, and a saved value of another shape holds no title. */
    public function testOtherCountsAndOtherShapesAreNoTitles(): void
    {
        foreach ([null, 'x', ['updated' => 3, 'failed' => 1], ['folder:nonsense' => 4], [1, 2]] as $counts) {
            self::assertEquals(new UnlistedTitles(), UnlistedTitles::fromCounts($counts));
        }
    }

    /** A connection that had a title in any pass does not lack every title, and the folders it lacks are then said by name. */
    public function testAConnectionThatHadATitleInAnyPassDoesNotLackThemAll(): void
    {
        $first = (new UnlistedTitles())->add('Radarr', 15)->noteNone('Radarr')->noteFolder('Radarr', '/media/Kids', 12);
        self::assertSame([['Radarr' => 15], [], []], [$first->connectionsWithoutAny(), $first->foldersWithoutAny(), $first->others()]);

        $both = (new UnlistedTitles())->absorb($first)->absorb((new UnlistedTitles())->add('Radarr', 2)->noteSome('Radarr')->add('Sonarr'));
        self::assertSame([[], ['Radarr' => ['/media/Kids' => 12]], ['Radarr' => 5, 'Sonarr' => 1]], [$both->connectionsWithoutAny(), $both->foldersWithoutAny(), $both->others()]);
        self::assertTrue($both->hintsAtAPathMapping());
        self::assertSame(15, $first->total(), 'What was added stays as it was.');
        self::assertFalse((new UnlistedTitles())->add('Sonarr', 40)->hintsAtAPathMapping());
    }
}
