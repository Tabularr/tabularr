<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\ColumnDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColumnDraftTest extends TestCase
{
    /** @return array<int, array<string, bool|string>> */
    private function preset(): array
    {
        return MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'file.file_size', 'label' => 'Weight', 'width' => '120px'],
            ['key' => 'video.width', 'enabled' => false],
        ]);
    }

    public function testTheDraftOrdersHidesShowsPinsAndHighlightsTheColumns(): void
    {
        $columns = ColumnDraft::apply($this->preset(), '^video.width,^*file.filename,-file.file_size');

        self::assertSame(['video.width', 'file.filename', 'file.file_size'], array_column($columns, 'key'));
        self::assertSame([true, true, false], array_column($columns, 'enabled'));
        self::assertSame([true, true, false], array_column($columns, 'pinned'));
        self::assertTrue($columns[1]['highlight'] ?? false);
        self::assertArrayNotHasKey('highlight', $columns[0]);
    }

    public function testAColumnKeepsItsOwnSettingsFromThePreset(): void
    {
        $columns = ColumnDraft::apply($this->preset(), 'file.file_size,file.filename');

        self::assertSame('Weight', $columns[0]['label']);
        self::assertSame('120px', $columns[0]['width']);
        self::assertFalse($columns[1]['pinned']);
    }

    public function testAColumnThePresetDoesNotHoldTakesTheCatalogsDefaults(): void
    {
        $columns = ColumnDraft::apply($this->preset(), '^file.filename,file.file_extension');

        self::assertSame('file.file_extension', $columns[1]['key']);
        self::assertSame(
            MediaColumnReferenceCatalog::normalizePresetColumns(['file.file_extension'])[0]['label'],
            $columns[1]['label'],
        );
        self::assertSame('auto', $columns[1]['width']);
        self::assertTrue($columns[1]['enabled']);
    }

    public function testAHiddenColumnNoLongerSortsTheTable(): void
    {
        $preset = MediaColumnReferenceCatalog::normalizePresetColumns([
            ['key' => 'file.filename'], ['key' => 'file.file_size', 'sort' => 'desc'],
        ]);

        self::assertNotNull(MediaColumnReferenceCatalog::presetSort(ColumnDraft::apply($preset, 'file.file_size,file.filename')));
        self::assertNull(MediaColumnReferenceCatalog::presetSort(ColumnDraft::apply($preset, 'file.filename,-file.file_size')));
    }

    /** @return array<string, array{string}> */
    public static function draftsThatShowNothing(): array
    {
        return [
            'empty'           => [''],
            'only separators' => [', ,'],
            'only flags'      => ['^-*'],
            'unknown keys'    => ['no.such,nor.this'],
            'all hidden'      => ['-file.filename,-file.file_size'],
            // An unknown column that is shown leaves every known one hidden.
            'shown unknown'   => ['no.such,-file.filename'],
        ];
    }

    #[DataProvider('draftsThatShowNothing')]
    public function testADraftThatShowsNoKnownColumnChangesNothing(string $draft): void
    {
        self::assertSame($this->preset(), ColumnDraft::apply($this->preset(), $draft));
    }

    /** A request carries a draft of each preset it names, and one of another preset is none. */
    public function testADraftIsOfThePresetItNames(): void
    {
        $drafts = '5:^file.filename,-title.title;__posters__:file.filename';

        self::assertSame('^file.filename,-title.title', ColumnDraft::ofPreset($drafts, '5'));
        self::assertSame('file.filename', ColumnDraft::ofPreset($drafts, '__posters__'));
        self::assertSame('', ColumnDraft::ofPreset($drafts, '6'));
        self::assertSame('', ColumnDraft::ofPreset('file.filename', '5'));
    }
}
