<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\CueSheet;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Files/CueSheet.php
 *
 * A cue sheet gives each file it names with its tracks in order and their titles, and the disc, in
 * UTF-8 with or without its mark and in Windows-1252, and a sheet's file is found by its name, by
 * its name with another extension, or by the sheet's own name.
 */
final class CueSheetTest extends TestCase
{
    private const string SHEET = "\xEF\xBB\xBFREM GENRE Rock\r\nREM DISCNUMBER 2\r\nPERFORMER \"The Band\"\r\nTITLE \"The Album\"\r\n"
        . "FILE \"CDImage.wav\" WAVE\r\n  TRACK 01 AUDIO\r\n    TITLE \"Opening\"\r\n    PERFORMER \"The Band\"\r\n    INDEX 01 00:00:00\r\n"
        . "  TRACK 02 AUDIO\r\n    TITLE \"Café\"\r\n    INDEX 00 03:58:10\r\n    INDEX 01 04:00:00\r\n  TRACK 03 AUDIO\r\n    INDEX 01 08:12:40\r\n";

    public function testASheetGivesItsFileItsTracksInOrderAndTheDisc(): void
    {
        $sheet = CueSheet::parse(self::SHEET);

        self::assertSame(2, $sheet->disc);
        self::assertSame([[
            'name' => 'CDImage.wav',
            'tracks' => [['number' => 1, 'title' => 'Opening'], ['number' => 2, 'title' => 'Café'], ['number' => 3, 'title' => null]],
        ]], $sheet->files);
    }

    public function testASheetInWindows1252IsReadAsSuch(): void
    {
        $sheet = CueSheet::parse("FILE Album.flac WAVE\nTRACK 01 AUDIO\nTITLE \"Caf\xE9\"\n");

        self::assertSame([['name' => 'Album.flac', 'tracks' => [['number' => 1, 'title' => 'Café']]]], $sheet->files);
        self::assertSame(1, $sheet->disc);
    }

    public function testASheetOfSeveralFilesKeepsEachFilesTracks(): void
    {
        $sheet = CueSheet::parse("FILE \"01 One.flac\" WAVE\nTRACK 01 AUDIO\nFILE \"02 Two.flac\" WAVE\nTRACK 02 AUDIO\n");

        self::assertSame([['01 One.flac', [1]], ['02 Two.flac', [2]]], array_map(
            static fn(array $file): array => [$file['name'], array_column($file['tracks'], 'number')],
            $sheet->files,
        ));
    }

    public function testASheetsFileIsFoundByItsNameByAnotherExtensionOrByTheSheetsName(): void
    {
        $exact = static fn(string $name): string => $name;
        $sheet = CueSheet::parse(self::SHEET);

        self::assertCount(3, $sheet->fileFor('CDImage.wav', 'Album.cue', $exact) ?? []);
        self::assertCount(3, $sheet->fileFor('CDImage.flac', 'Album.cue', $exact) ?? []);
        self::assertCount(3, $sheet->fileFor('Album.flac', 'Album.cue', $exact) ?? []);
        self::assertNull($sheet->fileFor('Other.flac', 'Album.cue', $exact));
        self::assertNull($sheet->fileFor('cdimage.flac', 'Album.cue', $exact), 'A folder that tells case apart keeps the names apart.');
        self::assertCount(3, $sheet->fileFor('cdimage.flac', 'Album.cue', static fn(string $name): string => mb_strtolower($name)) ?? []);
    }
}
