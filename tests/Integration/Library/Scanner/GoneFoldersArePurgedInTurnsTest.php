<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\WriteLockTurns;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Cleanup\MissingFilesMarkedInTurns;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\MediaInfoDerivation;

use function DI\autowire;

use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that finds many folders gone marks their files deleted and purges their
 * regenerable data a piece of folders at a time, and lets other writers take the write lock between
 * two transactions, so a page, a task, or the background runner never waits for the whole purge.
 * Each folder is marked and purged whole or not at all: a scan that ends between two transactions
 * leaves the folders before marked and purged and the rest live with their data, and the next scan
 * marks and purges the rest.
 *
 * Here a piece holds one folder and a transaction one piece, so the purge of the one folder still
 * there and the four gone folders takes five transactions.
 */
final class GoneFoldersArePurgedInTurnsTest extends EpisodeLibraryTest
{
    private const int FOLDERS = 5;

    /** The files of the four folders that go and of the one that stays, which keeps the share gone below the guard's half. */
    private const int FILES = 4 * 2 + 10;

    private ?OnePieceTurns $turns = null;

    protected function definitions(): array
    {
        $this->turns = new OnePieceTurns($this->root . '/tabularr.db');

        return [
            WriteLockTurns::class => $this->turns,
            MissingFilesMarkedInTurns::class => autowire()->constructorParameter('foldersPerPiece', 1),
        ];
    }

    public function testAnotherWriterTakesTheLockBetweenTwoPiecesOfThePurge(): void
    {
        $this->foldersScannedAndGone();

        $this->scan();

        $this->assertEveryGoneFileIsMarkedAndPurged(8);
        self::assertSame([0, 2, 4, 6], $this->turns()->goneWhenAnotherWroteIn, 'Another writer took the lock after each folder.');
    }

    public function testAScanThatEndsBetweenTwoPiecesLeavesNoFolderHalfPurgedAndTheNextScanPurgesTheRest(): void
    {
        $this->foldersScannedAndGone();
        $this->turns()->endTheProcessAtTurn = 3;

        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $ended = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertStringStartsWith('The process ended.', $ended->getMessage());

        self::assertSame(4, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NOT NULL'), 'The first two gone folders are marked, and the other two wait.');
        $this->assertEveryGoneFileIsMarkedAndPurged(4);
        self::assertSame(self::FILES - 4, $this->number('SELECT COUNT(*) FROM media_files f WHERE f.deleted_at IS NULL AND EXISTS (SELECT 1 FROM mediainfo_general_tracks t WHERE t.media_file_id = f.id)'), 'The files of the folders that wait keep their MediaInfo.');

        $this->turns()->endTheProcessAtTurn = 0;
        $this->scan();

        $this->assertEveryGoneFileIsMarkedAndPurged(8);
        self::assertSame(self::FOLDERS, $this->number('SELECT COUNT(*) FROM media_titles'), 'No title is deleted.');
        self::assertSame(self::FILES, $this->number('SELECT COUNT(*) FROM media_items'), 'No item is deleted.');
    }

    /**
     * Four folders of two episodes each and one of ten, scanned and given MediaInfo, and then the
     * four deleted.
     */
    private function foldersScannedAndGone(): void
    {
        for ($folder = 1; $folder <= self::FOLDERS; $folder++) {
            for ($episode = 1; $episode <= ($folder === self::FOLDERS ? 10 : 2); $episode++) {
                $this->write(sprintf('%s/Show %d (2015)/Show %d - S01E%02d.mkv', $this->series, $folder, $folder, $episode), str_repeat('video ' . $folder . ' ' . $episode . ' ', 40));
            }
        }
        $this->scan();
        $this->db()->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, derivation_version)
            SELECT id, file_mtime, file_size, \'Matroska\', ' . MediaInfoDerivation::VERSION . ' FROM media_files');
        self::assertSame(self::FILES, $this->number('SELECT COUNT(*) FROM mediainfo_general_tracks'));
        for ($folder = 1; $folder < self::FOLDERS; $folder++) {
            array_map(unlink(...), glob(sprintf('%s/Show %d (2015)/*.mkv', $this->series, $folder)) ?: []);
            rmdir(sprintf('%s/Show %d (2015)', $this->series, $folder));
        }
        clearstatcache();
        // The first scan purged in turns too, though it found nothing gone.
        $this->turns()->forget();
    }

    /** Exactly `$gone` files are marked deleted, none of them keeps its MediaInfo, and every live file keeps its own. */
    private function assertEveryGoneFileIsMarkedAndPurged(int $gone): void
    {
        self::assertSame($gone, $this->number("SELECT COUNT(*) FROM media_files WHERE deleted_reason = 'missing'"));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM media_files f WHERE f.deleted_at IS NOT NULL AND EXISTS (SELECT 1 FROM mediainfo_general_tracks t WHERE t.media_file_id = f.id)'), 'No gone file keeps its MediaInfo.');
        self::assertSame(self::FILES - $gone, $this->number('SELECT COUNT(*) FROM media_files f WHERE f.deleted_at IS NULL AND EXISTS (SELECT 1 FROM mediainfo_general_tracks t WHERE t.media_file_id = f.id)'), 'Every live file keeps its MediaInfo.');
    }

    private function turns(): OnePieceTurns
    {
        self::assertNotNull($this->turns);

        return $this->turns;
    }
}

/**
 * Commits a transaction after each piece, and between two transactions writes from a connection of
 * its own that waits for no lock, as another process would, and notes how many files were marked
 * deleted by then. It ends the process at the turn `$endTheProcessAtTurn` names, counted from 1.
 */
final class OnePieceTurns extends WriteLockTurns
{
    /** @var list<int> */
    public array $goneWhenAnotherWroteIn = [];

    public int $endTheProcessAtTurn = 0;

    private int $turn = 0;

    public function __construct(private readonly string $database)
    {
        parent::__construct(new SystemMonotonicClock());
    }

    public function forget(): void
    {
        $this->goneWhenAnotherWroteIn = [];
        $this->turn = 0;
    }

    public function begin(): float
    {
        return 0.0;
    }

    public function held(float $since): bool
    {
        return true;
    }

    public function letOthersIn(): void
    {
        $this->turn++;
        if ($this->endTheProcessAtTurn > 0 && $this->turn === $this->endTheProcessAtTurn) {
            $this->turn = 0;
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends between two transactions)
            throw new \RuntimeException('The process ended.');
        }
        $other = new \SQLite3($this->database);
        $other->busyTimeout(0);
        if (@$other->exec('BEGIN IMMEDIATE') && $other->exec('UPDATE app_table_changes SET changes = changes WHERE 0') && $other->exec('COMMIT')) {
            $this->goneWhenAnotherWroteIn[] = (int) $other->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NOT NULL');
        }
        $other->close();
    }
}
