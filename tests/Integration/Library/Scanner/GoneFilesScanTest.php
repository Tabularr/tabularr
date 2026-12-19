<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Library\Scanner\LibraryScanner;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that finds files gone names each one, so the media servers are sent a library scan
 * of each title's folder for them, as they are for a file the scan finds added. A title that only
 * lost files stays out of the changed-title ledger, because it needs no source read again.
 *
 * The scans run over the application's container and a migrated database, with the reconcile gate
 * alone, so nothing asks a connection or a provider.
 */
final class GoneFilesScanTest extends EpisodeLibraryTest
{
    public function testAScanNamesTheFilesItFoundGoneAndKeepsThemOutOfTheLedger(): void
    {
        $a = $this->series . '/Show A (2020)/Season 01';
        $b = $this->series . '/Show B (2021)/Season 01';
        $this->write($a . '/Show A - S01E01.mkv', 'show a episode one');
        $this->write($a . '/Show A - S01E02.mkv', 'show a episode two');
        $this->write($b . '/Show B - S01E01.mkv', 'show b episode one');
        // Files that stay, so the two gone are a small share of the library, under what the
        // Bulk Delete Guard holds back.
        for ($episode = 1; $episode <= 20; $episode++) {
            $this->write(sprintf('%s/Show C (2022)/Season 01/Show C - S01E%02d.mkv', $this->series, $episode), 'show c episode ' . $episode);
        }
        $this->scan();

        self::assertTrue(unlink($a . '/Show A - S01E02.mkv'));
        self::assertTrue(unlink($b . '/Show B - S01E01.mkv'));
        self::assertTrue(rmdir($b));
        self::assertTrue(rmdir($this->series . '/Show B (2021)'));
        clearstatcache();
        $this->scan();

        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $gone = $scanner->goneFiles();
        sort($gone);
        self::assertSame([$a . '/Show A - S01E02.mkv', $b . '/Show B - S01E01.mkv'], $gone);
        self::assertSame([], $scanner->changedTitlePaths(), 'A title that only lost files entered the changed-title ledger.');
    }
}
