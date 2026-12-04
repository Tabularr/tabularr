<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\FolderEvents;

use App\Web\Services\FolderEvents\FolderEvent;
use App\Web\Services\FolderEvents\FolderEventGroup;
use App\Web\Services\FolderEvents\FolderEventGroups;
use App\Web\Services\FolderEvents\FolderEventKind;
use App\Web\Services\FolderEvents\FolderFile;
use PHPUnit\Framework\TestCase;

/** Events of one kind from one scan or job are one group, newest first. */
final class FolderEventGroupsTest extends TestCase
{
    private const int T = 1_790_000_000;

    private static function event(FolderEventKind $kind, int $at, int $id, ?int $job = null, string $task = '', string $reason = ''): FolderEvent
    {
        $file = new FolderFile($id, 1, 'entry', '/t/' . $id . '.mkv', $id . '.mkv', 'mkv', 1, null, '', self::T + $at, null, '');

        return new FolderEvent($kind, self::T + $at, null, $file, $job, $task, reason: $reason);
    }

    /**
     * @param list<FolderEventGroup> $groups
     * @return list<string> `kind count@last`
     */
    private static function shape(array $groups): array
    {
        return array_map(static fn(FolderEventGroup $group): string => $group->kind->value . ' ' . $group->fileCount() . '@' . ($group->lastAt() - self::T), $groups);
    }

    /** Each row may follow the last by a minute, so a long scan stays one group. */
    public function testAScansRowsChainByTheGapBetweenThem(): void
    {
        $groups = FolderEventGroups::from([
            self::event(FolderEventKind::Missing, 0, 1),
            self::event(FolderEventKind::Missing, 60, 2),
            self::event(FolderEventKind::Missing, 120, 3),
            self::event(FolderEventKind::Missing, 181, 4),
        ]);

        self::assertSame(['missing 1@181', 'missing 3@120'], self::shape($groups));
    }

    /** A job's events are its own however long it ran, and two jobs do not merge. */
    public function testAJobsEventsAreOneGroup(): void
    {
        $groups = FolderEventGroups::from([
            self::event(FolderEventKind::Task, 0, 1, 7, 'k'),
            self::event(FolderEventKind::Task, 1, 2, 8, 'k'),
            self::event(FolderEventKind::Task, 9000, 3, 7, 'k'),
        ]);

        self::assertSame(['task 2@9000', 'task 1@1'], self::shape($groups));
        self::assertSame([7, 8], array_map(static fn(FolderEventGroup $group): ?int => $group->jobId(), $groups));
    }

    public function testKindsTasksAndReasonsStayApart(): void
    {
        $groups = FolderEventGroups::from([
            self::event(FolderEventKind::Task, 0, 1, null, 'a'),
            self::event(FolderEventKind::Task, 0, 2, null, 'b'),
            self::event(FolderEventKind::Removed, 0, 3, reason: 'library_deleted'),
            self::event(FolderEventKind::Removed, 0, 4, reason: 'rolled_back'),
        ]);

        self::assertCount(4, $groups);
    }

    public function testTheFirstFilesFoundAreAdded(): void
    {
        $groups = FolderEventGroups::from([
            self::event(FolderEventKind::Found, 500, 3),
            self::event(FolderEventKind::Found, 0, 1),
            self::event(FolderEventKind::Found, 2, 2),
        ]);

        self::assertSame(['found 1@500', 'added 2@2'], self::shape($groups));
    }

    /** Files that moved into the folder first were not found first. */
    public function testFilesFoundAfterAnotherEventAreFound(): void
    {
        self::assertSame(['found 1@500', 'moved 1@0'], self::shape(FolderEventGroups::from([
            self::event(FolderEventKind::Moved, 0, 1),
            self::event(FolderEventKind::Found, 500, 2),
        ])));
    }

    public function testAFileOfSeveralEventsCountsOnce(): void
    {
        self::assertSame(['tagged 1@5'], self::shape(FolderEventGroups::from([
            self::event(FolderEventKind::Tagged, 5, 1, 7, 'k'),
            self::event(FolderEventKind::Tagged, 5, 1, 7, 'k'),
        ])));
    }

    public function testNoEventsMakeNoGroups(): void
    {
        self::assertSame([], FolderEventGroups::from([]));
    }

    /** A page starts after the last group shown, even when several groups end at one second. */
    public function testPagesCoverEveryGroupOnce(): void
    {
        $events = [];
        for ($id = 1; $id <= 9; $id++) {
            $events[] = self::event(FolderEventKind::Task, intdiv($id, 3) * 100, $id, $id, 'k');
        }
        $groups = FolderEventGroups::from($events);
        $seen = [];
        $rest = $groups;
        while ($rest !== []) {
            $page = array_slice($rest, 0, 2);
            $seen = [...$seen, ...$page];
            $last = $page[count($page) - 1];
            $rest = FolderEventGroups::after($groups, $last->lastAt(), $last->key());
        }

        self::assertSame(self::keys($groups), self::keys($seen));
        self::assertCount(9, array_unique(self::keys($seen)));
    }

    /** New events sit above the cursor, so the next page starts where the last one ended. */
    public function testNewEventsDoNotMoveTheNextPage(): void
    {
        $events = [
            self::event(FolderEventKind::Task, 0, 1, 1, 'k'),
            self::event(FolderEventKind::Task, 100, 2, 2, 'k'),
            self::event(FolderEventKind::Task, 200, 3, 3, 'k'),
        ];
        $shown = FolderEventGroups::from($events)[1];
        $later = FolderEventGroups::from([...$events, self::event(FolderEventKind::Task, 900, 4, 4, 'k'), self::event(FolderEventKind::Missing, 901, 5)]);

        self::assertSame(['task 1@0'], self::shape(FolderEventGroups::after($later, $shown->lastAt(), $shown->key())));
    }

    /** A group that grows keeps its name, so its files still load. */
    public function testAGroupKeepsItsKeyAsItGrows(): void
    {
        $first = self::event(FolderEventKind::Missing, 0, 1);

        self::assertSame(
            FolderEventGroups::from([$first])[0]->key(),
            FolderEventGroups::from([$first, self::event(FolderEventKind::Missing, 30, 2)])[0]->key(),
        );
    }

    /**
     * @param list<FolderEventGroup> $groups
     * @return list<string>
     */
    private static function keys(array $groups): array
    {
        return array_map(static fn(FolderEventGroup $group): string => $group->key(), $groups);
    }
}
