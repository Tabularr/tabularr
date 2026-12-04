<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\TestCase;

final class SubtitleApplyActionTest extends TestCase
{
    /** The table of docs/SUBTITLE_MANAGER.md "Tasks". */
    public function testEachActionHasOneTaskPerFileKind(): void
    {
        self::assertSame(CleanSubtitleFiles::class, SubtitleApplyAction::Clean->taskClass(SubtitleOrigin::External));
        self::assertSame(CleanEmbeddedSubtitles::class, SubtitleApplyAction::Clean->taskClass(SubtitleOrigin::Embedded));
        self::assertSame(FixSubtitleFiles::class, SubtitleApplyAction::Fix->taskClass(SubtitleOrigin::External));
        self::assertSame(FixEmbeddedSubtitles::class, SubtitleApplyAction::Fix->taskClass(SubtitleOrigin::Embedded));
        self::assertSame(ConvertSubtitles::class, SubtitleApplyAction::Convert->taskClass(SubtitleOrigin::External));
        self::assertSame(ConvertAssToSrt::class, SubtitleApplyAction::Convert->taskClass(SubtitleOrigin::Embedded, SubtitleFormat::Ass));
        self::assertSame(ConvertVttToSrt::class, SubtitleApplyAction::Convert->taskClass(SubtitleOrigin::Embedded, SubtitleFormat::WebVtt));
        self::assertSame(CoverBurnedInSubtitles::class, SubtitleApplyAction::Cover->taskClass(SubtitleOrigin::External));
        self::assertSame(CoverBurnedInSubtitles::class, SubtitleApplyAction::Cover->taskClass(SubtitleOrigin::Embedded));
        self::assertSame(ExtractSubtitles::class, SubtitleApplyAction::Extract->taskClass(SubtitleOrigin::Embedded));
        self::assertSame(EmbedSubtitles::class, SubtitleApplyAction::Embed->taskClass(SubtitleOrigin::External));
        self::assertSame(MoveToTrash::class, SubtitleApplyAction::Trash->taskClass(SubtitleOrigin::External));
        self::assertSame(EditTracks::class, SubtitleApplyAction::Trash->taskClass(SubtitleOrigin::Embedded), 'A track leaves its video through Edit Tracks.');
    }

    public function testOnlyCleanTakesLineChoices(): void
    {
        self::assertTrue(SubtitleApplyAction::Clean->acceptsLineOverrides());
        self::assertFalse(SubtitleApplyAction::Fix->acceptsLineOverrides());
    }

    public function testUploadAndNameExposeTheirTaskAndRefusalVerbs(): void
    {
        self::assertSame(UploadSubtitles::class, SubtitleApplyAction::Upload->taskClass(SubtitleOrigin::External));
        self::assertSame('uploaded', SubtitleApplyAction::Upload->pastParticiple());
        self::assertSame('renamed or retagged', SubtitleApplyAction::Name->pastParticiple());
    }

    public function testTheRouteNamesTheAction(): void
    {
        self::assertSame(SubtitleApplyAction::Clean, SubtitleApplyAction::tryFrom('clean'));
        self::assertSame(SubtitleApplyAction::Fix, SubtitleApplyAction::tryFrom('fix'));
        self::assertSame(SubtitleApplyAction::Convert, SubtitleApplyAction::tryFrom('convert'));
        self::assertSame('cleaned', SubtitleApplyAction::Clean->pastParticiple());
        self::assertSame('fixed', SubtitleApplyAction::Fix->pastParticiple());
        self::assertSame('converted', SubtitleApplyAction::Convert->pastParticiple());
        self::assertSame('covered', SubtitleApplyAction::Cover->pastParticiple());
        self::assertSame(SubtitleApplyAction::Trash, SubtitleApplyAction::tryFrom('trash'));
        self::assertSame('moved to the trash', SubtitleApplyAction::Trash->pastParticiple());
        self::assertSame('extracted', SubtitleApplyAction::Extract->pastParticiple());
        self::assertSame('embedded', SubtitleApplyAction::Embed->pastParticiple());
    }
}
