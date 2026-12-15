<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleRefusal;
use App\MediaManager\Models\MediaManagerTitleState;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleEditOutcomeTest extends TestCase
{
    public function testAnAcceptedSaveThatKeptEverythingAndChangedNoTagKeptEverything(): void
    {
        $outcome = MediaManagerTitleEditOutcome::accepted('Sonarr Main', ['monitored'], [], [], [], self::state());

        self::assertTrue($outcome->isAccepted());
        self::assertTrue($outcome->keptEverything());
        self::assertTrue($outcome->refreshSettled);
        self::assertSame([], $outcome->fieldErrors);
    }

    public function testARefusedFieldOrAChangedTagIsNotKeepingEverything(): void
    {
        $refusal = new MediaManagerTitleRefusal('seriesType', 'Series type', 'standard', 'Standard');

        self::assertFalse(MediaManagerTitleEditOutcome::accepted('S', [], [$refusal], [], [], self::state())->keptEverything());
        self::assertFalse(MediaManagerTitleEditOutcome::accepted('S', [], [], [new MediaManagerTitleFieldOption('3', 'hd')], [], self::state())->keptEverything());
        self::assertFalse(MediaManagerTitleEditOutcome::accepted('S', [], [], [], [new MediaManagerTitleFieldOption('1', 'anime')], self::state())->keptEverything());
    }

    public function testARejectedSaveCarriesOnlyItsFieldErrors(): void
    {
        $outcome = MediaManagerTitleEditOutcome::rejected('Radarr Main', ['qualityProfileId' => ['Quality Profile does not exist']]);

        self::assertFalse($outcome->isAccepted());
        self::assertFalse($outcome->keptEverything());
        self::assertNull($outcome->state);
        self::assertSame([], $outcome->kept);
        self::assertSame('Radarr Main', $outcome->connectionName);
        self::assertSame(['qualityProfileId' => ['Quality Profile does not exist']], $outcome->fieldErrors);
    }

    public function testAnUnsettledRefreshIsCarried(): void
    {
        self::assertFalse(MediaManagerTitleEditOutcome::accepted('S', [], [], [], [], self::state(), false)->refreshSettled);
    }

    public function testTheHeldValuesAreCarriedAndARejectedSaveHasNone(): void
    {
        $values = ['monitored' => false, 'qualityProfileId' => '4'];

        self::assertSame($values, MediaManagerTitleEditOutcome::accepted('S', [], [], [], [], self::state(), true, $values)->values);
        self::assertSame([], MediaManagerTitleEditOutcome::rejected('S', ['' => ['No.']])->values);
    }

    private static function state(): MediaManagerTitleState
    {
        return new MediaManagerTitleState(true, 'HD-1080p', null, null, null, 'daily', ['1']);
    }
}
