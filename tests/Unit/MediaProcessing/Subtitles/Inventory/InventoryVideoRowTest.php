<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\InventoryVideoRow;
use PHPUnit\Framework\TestCase;

final class InventoryVideoRowTest extends TestCase
{
    public function testReadsARowAndKnowsItsFolder(): void
    {
        $row = InventoryVideoRow::fromRow([
            'id' => 4,
            'file_path' => '/tv/Show/Season 01/Show - S01E04.mkv',
            'filename' => 'Show - S01E04.mkv',
            'file_size' => 1000,
            'file_mtime' => 50,
            'title' => 'Show',
        ]);

        self::assertSame(4, $row->id);
        self::assertSame('/tv/Show/Season 01', $row->folder());
        self::assertSame(1000, $row->fileSize);
        self::assertSame(50, $row->fileMtime);
        self::assertSame('Show', $row->titleName);
    }
}
