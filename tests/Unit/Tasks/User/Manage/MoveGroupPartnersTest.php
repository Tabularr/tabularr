<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Tasks\Plans\MovePlan;
use App\Tasks\User\Manage\MoveGroupPartners;
use PHPUnit\Framework\TestCase;

/**
 * A plan's video and the sidecars beside it that the plan names are one group, which each of
 * them names from either end, and a file of another video or of no video is not in it.
 */
final class MoveGroupPartnersTest extends TestCase
{
    public function testAVideoAndItsSidecarsNameEachOtherAndNothingElse(): void
    {
        $plan = $this->plan([
            '/lib/Show/Season 01/Show - S01E01.mkv',
            '/lib/Show/Season 01/Show - S01E01.en.srt',
            '/lib/Show/Season 01/Show - S01E01.en.forced.srt',
            '/lib/Show/Season 01/Show - S01E10.mkv',
            '/lib/Show/Season 01/Show - S01E10.en.srt',
            '/lib/Show/Season 01/notes.txt',
            '/lib/Show/Season 02/Show - S01E01.en.srt',
        ]);
        $partners = new MoveGroupPartners();

        self::assertSame(
            ['/lib/Show/Season 01/Show - S01E01.en.srt', '/lib/Show/Season 01/Show - S01E01.en.forced.srt'],
            $partners->partnersOf('/lib/Show/Season 01/Show - S01E01.mkv', $plan),
        );
        self::assertSame(
            ['/lib/Show/Season 01/Show - S01E01.mkv', '/lib/Show/Season 01/Show - S01E01.en.forced.srt'],
            $partners->partnersOf('/lib/Show/Season 01/Show - S01E01.en.srt', $plan),
        );
        self::assertSame(['/lib/Show/Season 01/Show - S01E10.en.srt'], $partners->partnersOf('/lib/Show/Season 01/Show - S01E10.mkv', $plan));
        self::assertSame([], $partners->partnersOf('/lib/Show/Season 01/notes.txt', $plan));
        self::assertSame([], $partners->partnersOf('/lib/Show/Season 02/Show - S01E01.en.srt', $plan), 'a subtitle in another folder is not the video\'s');
    }

    /** Every member of a group names the same others, so the check is the same from whichever file the run reaches first. */
    public function testEveryMemberOfAGroupNamesTheSameOthers(): void
    {
        $paths = ['/d/A.mkv', '/d/A.en.srt', '/d/A-poster.jpg', '/d/A 2.mkv', '/d/A 2.en.srt', '/d/B.mkv'];
        $plan = $this->plan($paths);
        $partners = new MoveGroupPartners();

        foreach ($paths as $path) {
            foreach ($partners->partnersOf($path, $plan) as $partner) {
                self::assertContains($path, $partners->partnersOf($partner, $plan), $partner . ' does not name ' . $path);
            }
        }
        self::assertSame([], $partners->partnersOf('/d/B.mkv', $plan));
    }

    /** A new plan is worked out anew rather than answered from the plan before it. */
    public function testANewPlanIsWorkedOutAnew(): void
    {
        $partners = new MoveGroupPartners();

        self::assertSame(['/d/A.en.srt'], $partners->partnersOf('/d/A.mkv', $this->plan(['/d/A.mkv', '/d/A.en.srt'])));
        self::assertSame([], $partners->partnersOf('/d/A.mkv', $this->plan(['/d/A.mkv'])));
    }

    /** @param list<string> $paths */
    private function plan(array $paths): MovePlan
    {
        $plan = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => '/elsewhere',
            'entries'         => array_map(static fn(string $path, int $id): array => ['media_file_id' => $id + 1, 'path' => $path], $paths, array_keys($paths)),
        ])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);

        return $plan;
    }
}
