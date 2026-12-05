<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\LibraryDefaultView;
use App\Config\Model\MediaKind;
use App\MediaTable\Presets\MediaControlRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see LibraryDefaultView}, the view the Media page switches to when a library is picked.
 */
final class LibraryDefaultViewTest extends TestCase
{
    /** Every view the Media page has is an option, and Last Used is the one more. */
    public function testTheOptionsAreLastUsedAndEveryViewOfTheMediaPage(): void
    {
        $views = array_values(array_filter(array_map(static fn(LibraryDefaultView $option): ?string => $option->view(), LibraryDefaultView::cases())));

        self::assertSame(array_keys(MediaControlRegistry::VIEWS), $views);
        self::assertNull(LibraryDefaultView::LastUsed->view());
        self::assertSame(['Last Used', 'Flat', 'Folder', 'Tree', 'Posters'], array_map(static fn(LibraryDefaultView $option): string => $option->label(), LibraryDefaultView::cases()));
    }

    /** A movie library has a file in each folder, so Flat, and a TV library reads best in Folder view. */
    public function testAMediaTypeNamesTheViewItReadsBestIn(): void
    {
        self::assertSame(LibraryDefaultView::Flat, LibraryDefaultView::forMediaKind(MediaKind::Movie));
        self::assertSame(LibraryDefaultView::Folder, LibraryDefaultView::forMediaKind(MediaKind::Series));
        self::assertSame(LibraryDefaultView::LastUsed, LibraryDefaultView::forMediaKind(MediaKind::Music));
        self::assertSame(LibraryDefaultView::LastUsed, LibraryDefaultView::forMediaKind(null));
    }

    /** A value config.json does not know, or none, reads as Last Used. */
    public function testAnUnknownOrMissingValueReadsAsLastUsed(): void
    {
        self::assertSame(LibraryDefaultView::Tree, LibraryDefaultView::fromConfig(' Tree '));
        self::assertSame(LibraryDefaultView::LastUsed, LibraryDefaultView::fromConfig('titles'));
        self::assertSame(LibraryDefaultView::LastUsed, LibraryDefaultView::fromConfig(null));
        self::assertSame(LibraryDefaultView::LastUsed, LibraryDefaultView::fromConfig(['flat']));
    }
}
