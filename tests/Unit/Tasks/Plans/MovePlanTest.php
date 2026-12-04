<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\CopyPlan;
use App\Tasks\Plans\MovePlan;
use PHPUnit\Framework\TestCase;

final class MovePlanTest extends TestCase
{
    public function testAcceptsValidPlan(): void
    {
        $result = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => 'D:/Media/Movies',
            'ask_connections_to_rescan' => true,
            'entries'         => [
                ['media_file_id' => 1, 'path' => 'D:/Downloads/a.mkv'],
                ['media_file_id' => 2, 'path' => 'D:/Downloads/b.srt'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        self::assertSame('D:/Media/Movies', $plan->destinationDir);
        self::assertTrue($plan->askConnections);
        self::assertSame(['D:/Downloads/a.mkv', 'D:/Downloads/b.srt'], $plan->targetPaths());
        self::assertCount(2, $plan->entries());
    }

    public function testRejectsMissingDestination(): void
    {
        $result = MovePlan::fromArray([
            'version' => 1,
            'entries' => [['media_file_id' => 1, 'path' => 'a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testRejectsWrongVersion(): void
    {
        $result = MovePlan::fromArray([
            'version'         => 2,
            'destination_dir' => 'D:/x',
            'entries'         => [['media_file_id' => 1, 'path' => 'a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testRejectsEmptyEntries(): void
    {
        $result = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => 'D:/x',
            'entries'         => [],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testRejectsBadMediaFileId(): void
    {
        $result = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => 'D:/x',
            'entries'         => [['media_file_id' => 0, 'path' => 'a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testParsesPerEntryNewPathAndPruneRoots(): void
    {
        $result = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => 'D:/dest',
            'entries'         => [
                ['media_file_id' => 1, 'path' => 'D:/src/show/a.mkv', 'new_path' => 'D:/dest/show/a.mkv'],
                ['media_file_id' => 2, 'path' => 'D:/src/b.mkv'],
            ],
            'prune_roots'     => ['D:/src/show', ''],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $entries = $plan->entries();
        self::assertSame('D:/dest/show/a.mkv', $entries[0]->newPath);
        self::assertNull($entries[1]->newPath); // plain file entry, no override
        self::assertSame(['D:/src/show'], $plan->pruneRoots); // empty root dropped
    }

    /**
 * `trim()` around destination_dir is not decoration: a form that posts a
 * space is a plan with no destination, and unwrapping the trim lets it
 * through to become the move target.
 */
    public function testRejectsAWhitespaceOnlyDestination(): void
    {
        $result = MovePlan::fromArray([
            'version' => 1,
            'destination_dir' => "  \t ",
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv']],
        ]);

        self::assertTrue($result->isFailure(), 'a blank destination is no destination');
    }

    /**
 * Both side-effect switches default OFF. `?? false` flipped to `?? true`
 * makes a plan that says nothing about Servarr rewrite the *arr library and
 * ping every media server.
 */
    public function testTheSideEffectSwitchesDefaultOffAndCarryWhatIsStated(): void
    {
        $base = [
            'version' => 1,
            'destination_dir' => 'D:/dest',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv']],
        ];

        $silent = MovePlan::fromArray($base)->getValue();
        self::assertInstanceOf(MovePlan::class, $silent);
        self::assertFalse($silent->askConnections, 'an unstated choice is off');

        $loud = MovePlan::fromArray($base + ['ask_connections_to_rescan' => true])->getValue();
        self::assertInstanceOf(MovePlan::class, $loud);
        self::assertTrue($loud->askConnections);
    }

    /**
     * A prune root is kept exactly, because a folder name may end in a space, and a blank
     * one is dropped. The list drives "remove the empty subdirectories under this", and ''
     * is the whole library.
     */
    public function testPruneRootsAreKeptExactlyAndBlanksDropped(): void
    {
        $result = MovePlan::fromArray([
            'version' => 1,
            'destination_dir' => 'D:/dest',
            'entries' => [['media_file_id' => 1, 'path' => '/src/Show /a.mkv ']],
            'prune_roots' => ['/src/Show ', '   ', '/src/Other'],
        ]);

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        self::assertSame(['/src/Show ', '/src/Other'], $plan->pruneRoots);
        self::assertSame('/src/Show /a.mkv ', $plan->entries()[0]->path);
    }

    /**
 * CopyPlan is MovePlan minus the prune roots, and "shares the same shape"
 * was asserted only for the happy path - its own trim and its own two
 * `?? false` defaults were ungraded.
 */
    public function testCopyPlanRejectsAWhitespaceOnlyDestination(): void
    {
        $result = CopyPlan::fromArray([
            'version' => 1,
            'destination_dir' => "  \t ",
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv']],
        ]);

        self::assertTrue($result->isFailure(), 'a blank destination is no destination');
    }

    public function testCopyPlanSideEffectSwitchesDefaultOffAndCarryWhatIsStated(): void
    {
        $base = [
            'version' => 1,
            'destination_dir' => 'D:/dest',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv']],
        ];

        $silentResult = CopyPlan::fromArray($base);
        self::assertTrue($silentResult->isSuccess(), (string) $silentResult->getMessage());
        $silent = $silentResult->getValue();
        self::assertInstanceOf(CopyPlan::class, $silent);
        self::assertFalse($silent->askConnections, 'an unstated choice is off');

        $loudResult = CopyPlan::fromArray($base + ['ask_connections_to_rescan' => true]);
        self::assertTrue($loudResult->isSuccess(), (string) $loudResult->getMessage());
        $loud = $loudResult->getValue();
        self::assertInstanceOf(CopyPlan::class, $loud);
        self::assertTrue($loud->askConnections);
    }

    public function testCopyPlanSharesTheSameShape(): void
    {
        $result = CopyPlan::fromArray([
            'version'         => 1,
            'destination_dir' => 'D:/Media/Movies',
            'entries'         => [['media_file_id' => 1, 'path' => 'D:/Downloads/a.mkv']],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(CopyPlan::class, $plan);
        self::assertFalse($plan->askConnections);
        self::assertSame(['D:/Downloads/a.mkv'], $plan->targetPaths());
    }
}
