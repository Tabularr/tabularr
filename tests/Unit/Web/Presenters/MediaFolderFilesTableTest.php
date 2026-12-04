<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Repositories\MediaFolderFile;
use PHPUnit\Framework\TestCase;

/**
 * A folder's Files list every file as a file: its place under the folder, its kind and
 * extension, the subtitle files beside a video, and the extension or the subtitles unlike most
 * of its kind. The folder's own subfolders each hold a part of the list.
 */
final class MediaFolderFilesTableTest extends TestCase
{
    private const string SEASON = '/tv/Show/Season 01';

    /** The files directly in the folder come first, then each subfolder's, each by name in natural order. */
    public function testTheFolderComesBeforeItsSubfoldersAndNamesSortNaturally(): void
    {
        $table = self::table([
            self::file(1, 'Extras/Trailer.mkv'),
            self::file(2, 'E10.mkv'),
            self::file(3, 'E2.mkv'),
        ], ['folder']);

        self::assertSame(['E2.mkv', 'E10.mkv', 'Trailer.mkv'], array_column($table->rows, 'name'));
        self::assertSame(['', '', 'Extras/'], array_map(static fn(array $row): string => $row['cells']['folder']['value'], $table->rows));
    }

    /** A video names its subtitle files by what follows its own name, and a subtitle names none. */
    public function testAVideoNamesTheSubtitleFilesBesideIt(): void
    {
        $table = self::table([
            self::file(1, 'E01.mkv'),
            self::file(2, 'E01.en.srt'),
            self::file(3, 'E01.ja.ass'),
            self::file(4, 'E01 Extended.mkv'),
        ], ['subtitle_files']);

        $byName = array_combine(array_column($table->rows, 'name'), array_map(static fn(array $row): string => $row['cells']['subtitle_files']['value'], $table->rows));
        self::assertSame('en.srt, ja.ass', $byName['E01.mkv']);
        self::assertSame('', $byName['E01 Extended.mkv']);
        self::assertSame('', $byName['E01.en.srt']);
    }

    /**
     * The one MP4 among MKV videos is marked, and the subtitles are not set against the videos.
     * The video without the subtitle file the others have is marked too.
     */
    public function testAnExtensionOrMissingSubtitleUnlikeItsKindIsMarked(): void
    {
        $table = self::table([
            self::file(1, 'E01.mkv'),
            self::file(2, 'E01.en.srt'),
            self::file(3, 'E02.mkv'),
            self::file(4, 'E02.en.srt'),
            self::file(5, 'E03.mp4'),
        ], ['extension', 'subtitle_files']);

        $odd = [];
        foreach ($table->rows as $row) {
            foreach ($row['cells'] as $key => $cell) {
                if ($cell['odd']) {
                    $odd[] = $row['name'] . ' ' . $key . ' (' . $cell['usual'] . ')';
                }
            }
        }
        self::assertSame(['E03.mp4 extension (MKV)', 'E03.mp4 subtitle_files (en.srt)'], $odd);
    }

    /** Each row has its kind for the filter, and the kinds present are counted in the filter's order. */
    public function testKindsAreCountedInTheFiltersOrder(): void
    {
        $table = self::table([
            self::file(1, 'poster.jpg'),
            self::file(2, 'E01.mkv'),
            self::file(3, 'E01.en.srt'),
            self::file(4, 'release.torrent'),
            self::file(5, 'notes.weird'),
        ], ['type']);

        self::assertSame(['video' => 1, 'subtitle' => 1, 'image' => 1, 'other' => 2], $table->kindCounts);
        $types = array_combine(array_column($table->rows, 'name'), array_map(static fn(array $row): string => $row['cells']['type']['value'], $table->rows));
        self::assertSame('Torrent', $types['release.torrent']);
        self::assertSame('Other', $types['notes.weird']);
        self::assertSame('Image', $types['poster.jpg']);
    }

    /** The extra columns read the file's format, exact size and path. */
    public function testTheExtraColumnsReadTheFileItself(): void
    {
        $row = self::table([self::file(1, 'E01.mkv', 1234567)], ['format', 'bytes', 'path'])->rows[0];

        self::assertSame('Matroska Video', $row['cells']['format']['value']);
        self::assertSame('1,234,567', $row['cells']['bytes']['value']);
        self::assertSame(self::SEASON . '/E01.mkv', $row['cells']['path']['value']);
    }

    /**
     * The folder's subfolders each hold a part, the files directly in it first as This Folder, and
     * a numeric name sorts with the rest. Files all in one place need no choice.
     */
    public function testTheSubfoldersEachHoldAPart(): void
    {
        $files = [self::file(1, 'Season 10/E01.mkv'), self::file(2, 'Season 2/E01.mkv'), self::file(3, 'Season 2/E02.mkv'), self::file(4, '2019/x.mkv'), self::file(5, 'poster.jpg')];

        $groups = MediaFolderFilesTable::groups($files, self::SEASON);

        self::assertSame(['.', '2019', 'Season 2', 'Season 10'], array_column($groups, 'key'));
        self::assertSame(['This Folder', '2019', 'Season 2', 'Season 10'], array_column($groups, 'label'));
        self::assertSame([1, 1, 2, 1], array_column($groups, 'count'));
        self::assertSame('Season 2', MediaFolderFilesTable::openingGroup('Season 2', $groups));
        self::assertSame('.', MediaFolderFilesTable::openingGroup('Gone', $groups));
        self::assertSame([], MediaFolderFilesTable::groups([self::file(1, 'Season 2/E01.mkv')], self::SEASON));
    }

    public function testAStoredChoiceKeepsTheKnownColumnsInCatalogOrder(): void
    {
        self::assertSame(['folder', 'size', 'path'], MediaFolderFilesTable::chosenColumns('path, size,unknown,folder'));
    }

    private static function file(int $id, string $relative, int $size = 1000): MediaFolderFile
    {
        $filename = basename($relative);

        return new MediaFolderFile($id, self::SEASON . '/' . $relative, $filename, strtolower(pathinfo($filename, PATHINFO_EXTENSION)), $size, 1700000000, '2026-10-28 00:00:00');
    }

    /**
     * @param list<MediaFolderFile> $files
     * @param list<string> $columns
     */
    private static function table(array $files, array $columns): MediaFolderFilesTable
    {
        return MediaFolderFilesTable::build($files, $columns, self::SEASON, new ByteFormatter(), null);
    }
}
