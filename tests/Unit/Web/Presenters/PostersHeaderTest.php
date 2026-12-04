<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Presenters\PostersHeader;
use App\Web\Query\PostersViewColumns;
use PHPUnit\Framework\TestCase;

/** Pins what the Posters view's headers read and whether titles sort by them. */
final class PostersHeaderTest extends TestCase
{
    /** The five fixed columns read their own names, sort, and are marked fixed, and the preset's follow. */
    public function testTheFixedColumnsReadTheirNames(): void
    {
        $headers = self::headers(PostersViewColumns::compose([['key' => 'file.filename', 'label' => 'Name'], ['key' => 'title.genres']]));

        self::assertSame(['Title', 'Year', 'Date Added', 'File Count', 'Total Size', 'Genres'], array_column($headers, 'label'));
        self::assertSame([true, true, true, true, true, false], array_column($headers, 'fixed'));
        self::assertSame([true, true, true, true, true, true], array_column($headers, 'sorts'));
        self::assertSame('Sorts by the name of the title', $headers[0]->tooltip);
    }

    /** A preset column named as a fixed one is told apart, as two columns of one name are in the table. */
    public function testAPresetColumnNamedAsAFixedOneIsToldApart(): void
    {
        $headers = self::headers(PostersViewColumns::compose([['key' => 'title.title']]));

        self::assertSame('Title', $headers[0]->label);
        self::assertNotSame('Title', $headers[5]->label);
    }

    /** A column that differs from file to file says so, and one that sorts keeps the tooltip the table has. */
    public function testAColumnThatDiffersFromFileToFileSaysSo(): void
    {
        [$path, $size] = self::headers([['key' => 'file.file_path', 'label' => 'Where'], ['key' => 'file.file_size']]);

        self::assertSame([false, 'Where differs from file to file'], [$path->sorts, $path->tooltip]);
        self::assertSame([true, 'File: File Size'], [$size->sorts, $size->tooltip]);
    }

    /**
     * A Not Sent by Tabularr column and the Episode Order column sort nothing, and the tooltip says
     * why rather than that the value differs by file.
     */
    public function testAColumnWorkedOutAfterThePageIsReadSaysSo(): void
    {
        $headers = self::headers([['key' => 'plex_title.not_sent', 'label' => 'Not Sent'], ['key' => 'plex_entry.not_sent', 'label' => 'Episode Not Sent'], ['key' => 'title.episode_order', 'label' => 'Order']]);

        self::assertSame([false, 'Not Sent is worked out after the page is read, so titles cannot be sorted by it'], [$headers[0]->sorts, $headers[0]->tooltip]);
        self::assertSame([false, 'Episode Not Sent is worked out after the page is read, so titles cannot be sorted by it'], [$headers[1]->sorts, $headers[1]->tooltip]);
        self::assertSame([false, 'Order is worked out after the page is read, so titles cannot be sorted by it'], [$headers[2]->sorts, $headers[2]->tooltip]);
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return list<PostersHeader>
     */
    private static function headers(array $columns): array
    {
        $metadata = [];
        foreach (MediaTableMetadata::columns() as $column) {
            $metadata[Cast::toString($column['key'] ?? '')] = $column;
        }

        return PostersHeader::of($columns, $metadata);
    }
}
