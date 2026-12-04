<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerQualityChoice;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\FakeManagerReleaseTarget;

/** Verifies quality choices shared by every selected remote file. */
final class MediaManagerReleaseSelectionTest extends TestCase
{
    public function testEmptySelectionHasNoChoices(): void
    {
        self::assertSame([], (new MediaManagerReleaseSelection())->choices());
    }

    public function testIntersectionUsesKeysAndKeepsTheFirstConnectionsChoices(): void
    {
        $first = FakeManagerReleaseTarget::choice('First');
        $second = FakeManagerReleaseTarget::choice('Second');
        $extra = FakeManagerReleaseTarget::choice('Extra');
        $selection = new MediaManagerReleaseSelection([
            9 => $this->target(['shared' => $first, 'first-only' => $extra]),
            11 => $this->target(['shared' => $second, 'second-only' => $extra]),
            15 => $this->target(['shared' => $extra]),
        ]);
        self::assertSame(['shared' => $first], $selection->choices());
        self::assertSame(['shared' => $first], (new MediaManagerReleaseSelection([9 => $this->target(['shared' => $first])]))->choices());
    }

    public function testAnEmptyTargetEliminatesEveryChoiceInEitherOrder(): void
    {
        $choice = FakeManagerReleaseTarget::choice('Choice');
        foreach ([[[], ['choice' => $choice]], [['choice' => $choice], []]] as $choices) {
            self::assertSame([], (new MediaManagerReleaseSelection([
                $this->target($choices[0]), $this->target($choices[1]),
            ]))->choices());
        }
        self::assertSame([], (new MediaManagerReleaseSelection([
            $this->target(['one' => $choice]), $this->target(['two' => $choice]),
        ]))->choices());
    }

    public function testAQualityNameTakesTheFirstTargetsKeyOrTheReleaseQualityKey(): void
    {
        self::assertSame('fake:remux-1080p', (new MediaManagerReleaseSelection([3 => $this->target([])]))->qualityKey('Remux-1080p'));
        self::assertSame('remux-1080p', (new MediaManagerReleaseSelection())->qualityKey('  Bluray-1080p Remux '));
    }

    /** Builds a target with connection-specific choices.
     * @param array<string, MediaManagerQualityChoice> $choices
     */
    private function target(array $choices): FakeManagerReleaseTarget
    {
        return new FakeManagerReleaseTarget($choices);
    }
}
