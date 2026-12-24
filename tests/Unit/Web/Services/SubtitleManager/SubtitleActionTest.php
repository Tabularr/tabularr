<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Web\Services\SubtitleManager\SubtitleAction;
use PHPUnit\Framework\TestCase;

final class SubtitleActionTest extends TestCase
{
    public function testTheButtonsKeepThePlansOrderAndNames(): void
    {
        self::assertSame(['name', 'clean', 'fix', 'edit', 'spelling', 'sync', 'speech', 'convert', 'cover', 'extract', 'embed', 'trash'], array_map(static fn(SubtitleAction $action): string => $action->value, SubtitleAction::cases()));
        self::assertSame(
            ['Label', 'Clean', 'Fix', 'Edit', 'Spelling', 'Basic Sync', 'Sync to Audio', 'Convert', 'Cover Burned-in Subtitles', 'Extract', 'Embed into the Video', 'Move to Trash'],
            array_map(static fn(SubtitleAction $action): string => $action->label(), SubtitleAction::cases()),
        );
    }

    public function testTheSecondaryActionsSitInTheMoreMenu(): void
    {
        $more = array_filter(SubtitleAction::cases(), static fn(SubtitleAction $action): bool => $action->inMoreMenu());

        self::assertSame([SubtitleAction::Sync, SubtitleAction::SpeechSync, SubtitleAction::Convert, SubtitleAction::Cover, SubtitleAction::Extract, SubtitleAction::Embed, SubtitleAction::Trash], array_values($more));
    }

    public function testEveryActionHasADecorativeIconAndAVerb(): void
    {
        foreach (SubtitleAction::cases() as $action) {
            self::assertStringContainsString('aria-hidden="true"', $action->iconHtml());
            self::assertNotSame('', $action->pastParticiple());
        }
        self::assertStringContainsString('fa-broom', SubtitleAction::Clean->iconHtml());
        self::assertStringContainsString('fa-right-left', SubtitleAction::Convert->iconHtml());
        self::assertStringContainsString('fa-paint-roller', SubtitleAction::Cover->iconHtml());
        self::assertSame('covered', SubtitleAction::Cover->pastParticiple());
        self::assertSame('cleaned', SubtitleAction::Clean->pastParticiple());
        self::assertStringContainsString('fa-stopwatch', SubtitleAction::Sync->iconHtml());
        self::assertSame('synced', SubtitleAction::Sync->pastParticiple());
    }

    /** Each session of wave 4 turns on its own action's step 2. */
    public function testTheActionsOfLandedSessionsHaveAStepTwo(): void
    {
        self::assertSame(
            ['name' => true, 'clean' => true, 'fix' => true, 'edit' => true, 'spelling' => true, 'sync' => true, 'speech' => true, 'convert' => true, 'cover' => true, 'extract' => true, 'embed' => true, 'trash' => true],
            array_combine(
                array_map(static fn(SubtitleAction $action): string => $action->value, SubtitleAction::cases()),
                array_map(static fn(SubtitleAction $action): bool => $action->hasStep(), SubtitleAction::cases()),
            ),
        );
    }
}
