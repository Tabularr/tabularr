<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Naming\SubtitleFileNameChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use PHPUnit\Framework\TestCase;

final class SubtitleNameChangeTest extends TestCase
{
    public function testAnEmptyChangeKeepsEverythingAndMatchesTheVideo(): void
    {
        $change = SubtitleNameChange::fromArray([]);

        self::assertTrue($change->isSuccess(), $change->getMessage());
        self::assertSame(
            ['language' => '', 'role' => 'keep', 'sdh' => 'keep', 'ad' => 'keep', 'commentary' => 'keep', 'original' => 'keep', 'title' => null, 'file_name' => 'video', 'on_conflict' => 'skip'],
            $change->getValue()->toArray(),
        );
    }

    public function testEveryValueIsRead(): void
    {
        $change = SubtitleNameChange::fromArray([
            'language' => 'FR', 'role' => 'forced', 'sdh' => 'on', 'ad' => 'off', 'commentary' => 'on', 'original' => 'off',
            'title' => '  French - SDH ', 'file_name' => 'keep', 'on_conflict' => 'keep_both',
        ]);

        self::assertTrue($change->isSuccess(), $change->getMessage());
        $value = $change->getValue();
        self::assertSame('fr', $value->language);
        self::assertSame(SubtitleRoleChoice::Forced, $value->role);
        self::assertSame([SubtitleFlagChoice::On, SubtitleFlagChoice::Off, SubtitleFlagChoice::On, SubtitleFlagChoice::Off], [$value->sdh, $value->ad, $value->commentary, $value->original]);
        self::assertSame('French - SDH', $value->title);
        self::assertSame(SubtitleFileNameChoice::Keep, $value->fileName);
        self::assertSame(SubtitleNameConflict::KeepBoth, $value->onConflict);
    }

    public function testAnEmptyTitleClearsTheTitleAndNullKeepsIt(): void
    {
        self::assertSame('', SubtitleNameChange::fromArray(['title' => ''])->getValue()->title);
        self::assertNull(SubtitleNameChange::fromArray(['title' => null])->getValue()->title);
    }

    public function testAnUnknownKeyAValueAndALanguageThatIsNotACodeAreRefused(): void
    {
        self::assertTrue(SubtitleNameChange::fromArray(['type' => 'forced'])->isFailure());
        self::assertTrue(SubtitleNameChange::fromArray(['role' => 'full'])->isFailure());
        self::assertTrue(SubtitleNameChange::fromArray(['sdh' => 'yes'])->isFailure());
        self::assertTrue(SubtitleNameChange::fromArray(['language' => 'English'])->isFailure());
        self::assertTrue(SubtitleNameChange::fromArray(['language' => 'pt-BR'])->isFailure());
    }
}
