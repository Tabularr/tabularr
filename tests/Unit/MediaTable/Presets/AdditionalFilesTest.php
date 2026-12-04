<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\MediaControlRegistry;
use PHPUnit\Framework\TestCase;

/**
 * {@see AdditionalFiles} is the `additional_files` control's vocabulary, and Matching files is the
 * registry default, so a clean URL stays the plain filtered table.
 */
final class AdditionalFilesTest extends TestCase
{
    public function testEachModeIsItsRequestValue(): void
    {
        self::assertSame(['', 'folder', 'title'], array_map(static fn(AdditionalFiles $mode): string => $mode->value, AdditionalFiles::cases()));
        foreach (AdditionalFiles::cases() as $mode) {
            self::assertSame($mode, AdditionalFiles::fromRequestValue($mode->value));
        }
    }

    /** A combobox reads '' as no selection, so the menu names Matching files `matches`. */
    public function testTheMenuListsEachModeByNameWithMatchingFilesAsMatches(): void
    {
        self::assertSame([
            ['value' => 'matches', 'label' => 'Only Matching Files'],
            ['value' => 'folder', 'label' => 'Files in the Same Folder'],
            ['value' => 'title', 'label' => 'Files for the Same Title'],
        ], AdditionalFiles::menuOptions());
        foreach (AdditionalFiles::cases() as $mode) {
            self::assertSame($mode, AdditionalFiles::fromRequestValue($mode->menuValue()));
        }
    }

    public function testTheRegistryDefaultIsMatchingFiles(): void
    {
        $descriptor = MediaControlRegistry::descriptor('additional_files');
        self::assertNotNull($descriptor);

        self::assertSame(AdditionalFiles::MatchingFiles, AdditionalFiles::fromRequestValue($descriptor['default']));
        self::assertSame(['additional_files', 'ephemeral', true], [$descriptor['queryParam'], $descriptor['scope'], $descriptor['inShareableUrl']]);
    }
}
