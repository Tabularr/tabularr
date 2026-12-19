<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\AppVersion;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateStatus;
use PHPUnit\Framework\TestCase;

/** Verifies the default installer handoff state. */
final class UpdateStatusTest extends TestCase
{
    /** Verifies the default handoff flag for every availability state. */
    public function testHandoffDefaultsToFalseForEveryAvailabilityState(): void
    {
        foreach (UpdateAvailability::cases() as $state) {
            $status = new UpdateStatus($state, '1.0.0', '', 'stable', '', '', '', false);
            self::assertFalse($status->appliesThroughTray);
            self::assertSame($state === UpdateAvailability::Available, $status->isAvailable());
        }
    }

    /** Verifies the feed's own notes win over the website's changelog. */
    public function testReleaseNotesAreTheFeedsNotesWhenItGivesThem(): void
    {
        $status = new UpdateStatus(UpdateAvailability::Available, '1.0.0', '1.1.0', 'stable', '', 'https://example.test/notes/1.1.0', '', false);

        self::assertSame('https://example.test/notes/1.1.0', $status->releaseNotesUrl());
    }

    /** Verifies an empty notes address falls back to the website's changelog. */
    public function testReleaseNotesFallBackToTheChangelogWhenTheFeedGivesNone(): void
    {
        $status = new UpdateStatus(UpdateAvailability::Available, '1.0.0', '1.1.0', 'stable', '', '', '', false);

        self::assertSame(AppVersion::CHANGELOG_URL, $status->releaseNotesUrl());
    }
}
