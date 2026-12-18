<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Library\Scanner\LibraryScanner;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that finds files another program moved into another title's folder says which of
 * those folders held files before the files arrived, so the media servers that read the titles they
 * hold are sent the folder rather than the whole library. A folder renamed whole holds nothing but
 * what arrived, so it is not among them.
 *
 * The scans run over the application's container and a migrated database, with the reconcile gate
 * alone, so nothing asks a connection or a provider.
 */
final class HeldMoveDestinationsScanTest extends EpisodeLibraryTest
{
    public function testAFolderThatHeldFilesBeforeIsNamedAndAFolderRenamedWholeIsNot(): void
    {
        $a = $this->series . '/Show A (2020)/Season 01';
        $b = $this->series . '/Show B (2021)/Season 01';
        $c = $this->series . '/Show C (2022)/Season 01';
        $this->write($a . '/Show A - S01E01.mkv', 'show a episode one');
        $this->write($a . '/Show A - S01E02.mkv', 'show a episode two');
        $this->write($b . '/Show B - S01E01.mkv', 'show b episode one');
        $this->write($c . '/Show C - S01E01.mkv', 'show c episode one');
        $this->scan();

        self::assertTrue(rename($a . '/Show A - S01E02.mkv', $b . '/Show B - S01E02.mkv'));
        self::assertTrue(rename($this->series . '/Show C (2022)', $this->series . '/Show D (2022)'));
        clearstatcache();
        $this->scan();

        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $destinations = array_merge(...array_values($scanner->moveDestinations()));
        sort($destinations);
        self::assertSame([$this->series . '/Show B (2021)', $this->series . '/Show D (2022)'], $destinations, 'Both folders are folders files went to.');
        self::assertSame([$this->series . '/Show B (2021)'], $scanner->heldMoveDestinations(), 'Only the folder that held a file before the scan is named.');
    }
}
