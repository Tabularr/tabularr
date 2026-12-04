<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagSyncConnectionOutcome;
use PHPUnit\Framework\TestCase;

/** The sentence each connection contributes to a reconcile's outcome, and what it changed. */
final class TagSyncConnectionOutcomeTest extends TestCase
{
    private const array NONE = ['created' => 0, 'linked' => 0, 'skipped' => 0, 'review' => 0, 'renamed' => 0, 'remote_deleted' => 0, 'archived_in_use' => 0, 'titles' => 0];

    public function testASyncNamesEveryCountItHasAndTheAssignmentsItPulled(): void
    {
        $outcome = new TagSyncConnectionOutcome(1, 'Radarr Main', [
            'created' => 19, 'linked' => 27, 'skipped' => 3, 'review' => 0, 'renamed' => 1, 'remote_deleted' => 2, 'archived_in_use' => 0, 'titles' => 900,
        ], 130220, null);

        self::assertSame(
            'Radarr Main: 19 created, 27 linked by name, 3 skipped, 1 renamed, 2 deleted there, 130220 assignment(s) pulled.',
            $outcome->sentence(),
        );
        self::assertSame(49, $outcome->changed());
        self::assertFalse($outcome->failed());
    }

    public function testATagArchivedBecauseItIsStillUsedIsNamedAfterTheDeletions(): void
    {
        $outcome = new TagSyncConnectionOutcome(2, 'Sonarr A', ['skipped' => 1, 'remote_deleted' => 2, 'archived_in_use' => 1] + self::NONE, 0, null);

        self::assertSame(
            'Sonarr A: 1 skipped, 2 deleted there, 1 of them archived because the tag is still used.',
            $outcome->sentence(),
        );
        self::assertSame(2, $outcome->changed());
    }

    public function testASyncThatFoundNothingSaysSo(): void
    {
        $outcome = new TagSyncConnectionOutcome(1, 'Sonarr Main', self::NONE, 0, null);

        self::assertSame('Sonarr Main: nothing new.', $outcome->sentence());
        self::assertSame(0, $outcome->changed());
    }

    public function testReviewRowsAreNotChanges(): void
    {
        $outcome = new TagSyncConnectionOutcome(4, 'Plex Main', ['review' => 485] + self::NONE, 0, null);

        self::assertSame('Plex Main: 485 for review.', $outcome->sentence());
        self::assertSame(0, $outcome->changed());
    }

    public function testAConnectionThatIsOffWasOnlyRead(): void
    {
        self::assertSame('Sonarr Main: read.', (new TagSyncConnectionOutcome(1, 'Sonarr Main', null, 0, null))->sentence());
    }

    public function testAFailureNamesTheConnectionAndItsReason(): void
    {
        $outcome = new TagSyncConnectionOutcome(2, 'Sonarr Anime', null, 0, 'Sonarr Anime is off or has no address or key.');

        self::assertTrue($outcome->failed());
        self::assertSame('Sonarr Anime stopped: Sonarr Anime is off or has no address or key.', $outcome->sentence());
    }
}
