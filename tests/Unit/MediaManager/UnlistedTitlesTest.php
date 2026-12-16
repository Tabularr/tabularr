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
            $folder = '/media/' . $name . ' "a", b';
            $titles->add($name, $index + 1)->add($name, $index + 10, $folder)->noteFolder($name, $folder)
                ->noteElsewhere($name, $folder, $index + 2, ['/movies/' . $name, '/4']);
        }
        $titles->noteNone('4')->noteNone('Attic: Sonarr')->noteSome('Attic: Sonarr', '/media/x')->noteElsewhere('4', '', 3, ['/movies']);

        $read = UnlistedTitles::fromCounts(json_decode((string) json_encode($titles->toCounts()), true));

        self::assertEquals($titles, $read);
        self::assertSame([array_sum(range(1, 7)) + array_sum(range(10, 16)), 7], [$read->total(), count($read->byConnection())]);
        self::assertSame(['4' => 17], $read->connectionsWithoutAny());
        self::assertSame([3, ['/movies']], $read->elsewhere('4'));
        self::assertSame([8, ['/4', '/movies/ソナー']], $read->elsewhere('ソナー', '/media/ソナー "a", b'));
        self::assertSame($titles->toCounts(), $read->toCounts());
    }

    /** The counts of a lane hold other numbers too, and a saved value of another shape holds no title. */
    public function testOtherCountsAndOtherShapesAreNoTitles(): void
    {
        foreach ([null, 'x', ['updated' => 3, 'failed' => 1], ['folder:nonsense' => 4], ['notListed:Radarr' => 2], [1, 2]] as $counts) {
            self::assertEquals(new UnlistedTitles(), UnlistedTitles::fromCounts($counts));
        }
    }

    /** A connection that had a title in any pass does not lack every title, and the folders it lacks are then said by name. */
    public function testAConnectionThatHadATitleInAnyPassDoesNotLackThemAll(): void
    {
        $first = (new UnlistedTitles())->add('Radarr', 3, '/media/Movies')->add('Radarr', 12, '/media/Kids')->noteNone('Radarr')->noteFolder('Radarr', '/media/Kids');
        self::assertSame([['Radarr' => 15], [], []], [$first->connectionsWithoutAny(), $first->foldersWithoutAny(), $first->others()]);

        $both = (new UnlistedTitles())->absorb($first)->absorb((new UnlistedTitles())->add('Radarr', 2, '/media/Movies')->noteSome('Radarr', '/media/Movies')->add('Sonarr'));
        self::assertSame([[], ['Radarr' => ['/media/Kids' => 12]], ['Radarr' => 5, 'Sonarr' => 1]], [$both->connectionsWithoutAny(), $both->foldersWithoutAny(), $both->others()]);
        self::assertTrue($both->hintsAtAPathMapping());
        self::assertSame(15, $first->total(), 'What was added stays as it was.');
        self::assertFalse((new UnlistedTitles())->add('Sonarr', 40)->hintsAtAPathMapping());
    }

    /** A later pass that finds more titles of a named folder counts them in it, so no title of the folder is said to be in another one. */
    public function testTitlesALaterPassFoundInANamedFolderAreNotInOtherFolders(): void
    {
        $first = (new UnlistedTitles())->add('Radarr', 12, '/media/Kids')->noteSome('Radarr', '/media/Movies')->noteFolder('Radarr', '/media/Kids');
        $later = (new UnlistedTitles())->add('Radarr', 3, '/media/Kids')->noteSome('Radarr', '/media/Movies');
        $run = (new UnlistedTitles())->absorb($first)->absorb($later);

        self::assertSame([['Radarr' => ['/media/Kids' => 15]], []], [$run->foldersWithoutAny(), $run->others()]);
    }

    /** A folder in which any pass found a title the connection has, or did not answer for, is no folder it has none of. */
    public function testAFolderInWhichALaterPassFoundATitleIsNotNamed(): void
    {
        $first = (new UnlistedTitles())->add('Radarr', 12, '/media/Kids')->noteSome('Radarr', '/media/Movies')->noteFolder('Radarr', '/media/Kids');
        $later = (new UnlistedTitles())->noteSome('Radarr', '/media/Kids');
        $run = (new UnlistedTitles())->absorb($first)->absorb($later);

        self::assertSame([[], ['Radarr' => 12]], [$run->foldersWithoutAny(), $run->others()]);
    }

    /** What two passes found held under another path adds up, with every path of the manager's named once. */
    public function testTitlesHeldUnderAnotherPathAddUpOverPasses(): void
    {
        $run = (new UnlistedTitles())
            ->absorb((new UnlistedTitles())->add('Radarr', 12, '/media/Kids')->noteFolder('Radarr', '/media/Kids')->noteElsewhere('Radarr', '/media/Kids', 9, ['/movies/Kids']))
            ->absorb((new UnlistedTitles())->add('Radarr', 2, '/media/Kids')->noteElsewhere('Radarr', '/media/Kids', 2, ['/movies/Kids', '/films']));

        self::assertSame([[11, ['/films', '/movies/Kids']], null, null], [$run->elsewhere('Radarr', '/media/Kids'), $run->elsewhere('Radarr'), $run->elsewhere('Sonarr', '/media/Kids')]);
    }
}
