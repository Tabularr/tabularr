<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FileIcon;
use App\Web\Services\FileIconService;
use PHPUnit\Framework\TestCase;

/**
 * A file's icon outside the media table, where Edit Subtitles draws a subtitle file.
 *
 * The icon must be the one the filename column draws for the same extension, so these pin
 * the lookup by extension and the agreement with FileIconService.
 */
final class FileIconTest extends TestCase
{
    public function testASubtitleFileTakesItsExtensionsIconAndColor(): void
    {
        self::assertSame(
            '<i class="fa-solid fa-closed-captioning" style="color:#c8b040" aria-hidden="true"></i>',
            FileIcon::forFile('Dune (2021).en.srt'),
        );
    }

    public function testANameSuffixAndAnUppercaseExtensionResolveTheSameIcon(): void
    {
        self::assertSame(FileIcon::forFile('movie.ass'), FileIcon::forFile('.en.forced.ASS'));
    }

    /** A staged output and a trash copy take the icon of the file they are. */
    public function testAStagedOrTrashedFileTakesItsOwnIcon(): void
    {
        self::assertSame(FileIcon::forFile('Dune (2021).en.srt'), FileIcon::forFile('.Dune (2021).a1b2c3d4.en.srt.tabularr-part'));
        self::assertSame(FileIcon::forFile('Dune (2021).en.srt'), FileIcon::forFile('Dune (2021).en.srt.trashed'));
    }

    public function testAnUnknownExtensionIsTheGenericFile(): void
    {
        self::assertSame('<i class="fa-solid fa-file" aria-hidden="true"></i>', FileIcon::forFile('notes.zzz'));
        self::assertSame('<i class="fa-solid fa-file" aria-hidden="true"></i>', FileIcon::forFile('README'));
    }

    public function testItDrawsWhatTheFilenameColumnDraws(): void
    {
        $service = new FileIconService();
        foreach (['mkv', 'srt', 'flac', 'nfo', 'iso'] as $extension) {
            self::assertSame(
                $service->renderIconHtml($service->resolveIconSpec($extension, $service->buildExtensionMap())),
                FileIcon::forFile('file.' . $extension),
                $extension,
            );
        }
    }
}
