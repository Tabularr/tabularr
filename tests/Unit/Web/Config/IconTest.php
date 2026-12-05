<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;

/** Verifies decorative icon markup and preview controls. */
final class IconTest extends TestCase
{
    public function testStylesAndMarkupPreserveTheIconAndExtraClasses(): void
    {
        self::assertSame('fa-regular', Icon::CopyOutline->style());
        self::assertSame('fa-solid', Icon::CopyAction->style());
        self::assertSame('<i class="fa-solid fa-copy" aria-hidden="true"></i>', Icon::CopyAction->html());
        self::assertSame('<i class="fa-regular fa-copy button-icon" aria-hidden="true"></i>', Icon::CopyOutline->html('button-icon'));
    }

    public function testPlayableFilesUseThePlayPreviewControl(): void
    {
        self::assertSame(Icon::PlayOutline, Icon::previewControl(true));
        self::assertSame(Icon::PreviewOutline, Icon::previewControl(false));
    }

    public function testAnAlbumWithNoCoverIsADisc(): void
    {
        self::assertSame(Icon::AlbumType, Icon::ofNoPoster(true));
        self::assertSame(Icon::Title, Icon::ofNoPoster(false));
    }

    /** The top bar's More Pages button is the three dots, which hold the alerts that fold into it. */
    public function testTheMorePagesButtonIsTheThreeDots(): void
    {
        self::assertSame('fa-solid fa-ellipsis', Icon::MorePages->classes());
    }

    /** Posters View in the media table's view switch is the outlined picture. */
    public function testPostersViewIsTheOutlinedPicture(): void
    {
        self::assertSame('fa-regular fa-image', Icon::PostersView->classes());
    }
}
