<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory\PutBack;

use App\Core\Files\TempDirectoryNames;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Files that trade names each take the path of another, so the ledger follows each file by what the disk gives it,
 * its size, its time, and its number, and puts each one's marks on the path it has at the end. A run that stopped in
 * the middle of a trade leaves a file at every path either way, so a ledger without the line that the trade was made
 * tells it by the files themselves.
 */
#[CoversClass(WatchPutBackLedger::class)]
#[CoversClass(WatchPutBackLedgers::class)]
final class WatchPutBackLedgerTradeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    private string $one;

    private string $two;

    #[\Override]
    protected function setUp(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('ledger-trade'));
        $this->directory = $root . '/owed';
        mkdir($this->directory, 0o777, true);
        mkdir($root . '/Show');
        $this->one = $root . '/Show/S01E01.mkv';
        $this->two = $root . '/Show/S01E02.mkv';
    }

    /** A trade the ledger says was made puts the marks of each file on the path the file took, through a path of its own meanwhile. */
    public function testATradeThatWasMadeMovesEachFilesMarksToTheOthersPath(): void
    {
        $this->files('one', 'second');
        $ledger = $this->ledger();
        $ledger->trading([[$this->one, $this->two], [$this->two, $this->one]]);
        $this->trade();
        $ledger->traded();

        $part = $ledger->contents()->parts[0];

        self::assertTrue($part->owes());
        self::assertSame([$this->two, $this->one], $part->expected(), 'the first file listed is at the second path now');
        $waiting = static fn(string $path): string => $path . TempDirectoryNames::TRADING_NAMES_SUFFIX;
        self::assertSame([
            [$this->one, $waiting($this->one)],
            [$this->two, $waiting($this->two)],
            [$waiting($this->one), $this->two],
            [$waiting($this->two), $this->one],
        ], $part->moves, 'no two files are at one path at any step');
    }

    /** A trade written down as made counts as made, whatever the disk shows later, because files can move again after it. */
    public function testATradeWrittenDownAsMadeCountsAsMadeWhateverTheDiskShowsLater(): void
    {
        $this->files('one', 'second');
        $ledger = $this->ledger();
        $ledger->trading([[$this->one, $this->two], [$this->two, $this->one]]);
        $this->trade();
        $ledger->traded();
        $this->trade();

        self::assertSame([$this->two, $this->one], $ledger->contents()->parts[0]->expected());
    }

    public function testATradeThatStayedMovesNothing(): void
    {
        $this->files('one', 'second');
        $ledger = $this->ledger();
        $ledger->trading([[$this->one, $this->two], [$this->two, $this->one]]);
        $ledger->stayed();

        self::assertFalse($ledger->contents()->parts[0]->owes());
    }

    /**
     * A run that stopped after it wrote the trade down and before it wrote that the trade was made: the files at the
     * two paths tell whether it was, by their sizes and times, and by the disk's numbers where those are alike.
     */
    #[DataProvider('stoppedTrades')]
    public function testATradeARunStoppedInIsToldByTheFilesThemselves(string $first, string $second, bool $isTraded, bool $wanted): void
    {
        $this->files($first, $second);
        $ledger = $this->ledger();
        $ledger->trading([[$this->one, $this->two], [$this->two, $this->one]]);
        if ($isTraded) {
            $this->trade();
        }

        $part = $ledger->contents()->parts[0];

        self::assertSame($wanted, $part->owes());
        self::assertSame($wanted ? [$this->two, $this->one] : [$this->one, $this->two], $part->expected());
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function stoppedTrades(): iterable
    {
        yield 'not yet traded, files of two sizes' => ['one', 'second', false, false];
        yield 'traded, files of two sizes' => ['one', 'second', true, true];
        yield 'not yet traded, files alike in size and time' => ['same', 'same', false, false];
        yield 'traded, files alike in size and time' => ['same', 'same', true, true];
    }

    /** A disk that is away does not answer, and its trade counts as made, because a put back that waits for it is not given up. */
    public function testATradeOnADiskThatIsAwayCountsAsMade(): void
    {
        $this->files('one', 'second');
        $ledger = $this->ledger();
        $ledger->trading([[$this->one, $this->two], [$this->two, $this->one]]);
        unlink($this->one);
        unlink($this->two);

        self::assertTrue($ledger->contents()->parts[0]->owes());
    }

    /**
     * A ledger whose title holds a file that a stopped run left in the middle of a trade waits, because the media
     * server lists the file only once it has its name, and a ledger touched a moment ago may still be in use.
     */
    public function testALedgerWaitsWhileItsTitleHoldsAnUnfinishedTradeOrWasJustTouched(): void
    {
        $this->files('one', 'second');
        $ledger = $this->ledger();
        $ledger->title(dirname($this->one));
        $ledger->release();
        $unfinished = [];
        $ledgers = new WatchPutBackLedgers($this->directory, new SpyLogger(), static function () use (&$unfinished): array {
            return $unfinished;
        });

        self::assertSame([], $ledgers->waiting(), 'a ledger touched a moment ago');
        touch($ledger->path, time() - 60);
        $unfinished = [$this->one . TempDirectoryNames::TRADING_NAMES_SUFFIX];
        self::assertSame([], $ledgers->waiting(), 'a title with a file in the middle of a trade');
        $unfinished = [];
        $waiting = $ledgers->waiting();
        self::assertSame([$ledger->path], array_map(static fn(WatchPutBackLedger $one): string => $one->path, $waiting));
        $waiting[0]->release();
    }

    private function files(string $first, string $second): void
    {
        file_put_contents($this->one, $first);
        file_put_contents($this->two, $second);
        touch($this->one, 1_700_000_000);
        touch($this->two, 1_700_000_000);
        clearstatcache();
    }

    /** Each file takes the other's name. */
    private function trade(): void
    {
        rename($this->one, $this->one . '.aside');
        rename($this->two, $this->one);
        rename($this->one . '.aside', $this->two);
        clearstatcache();
    }

    private function ledger(): WatchPutBackLedger
    {
        $ledger = (new WatchPutBackLedgers($this->directory, new SpyLogger()))->start();
        self::assertNotNull($ledger);
        $ledger->saved('plex-1', 'save-1', [$this->one, $this->two]);

        return $ledger;
    }
}
