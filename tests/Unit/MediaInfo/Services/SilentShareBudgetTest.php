<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Core\Models\LogLevel;
use App\MediaInfo\Services\SilentShareBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class SilentShareBudgetTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function shares(): iterable
    {
        yield 'a UNC path, lowercased' => ['//NAS/Films/A (2001)/a.mkv', '//nas/films'];
        yield 'a long UNC spelling' => ['//?/UNC/NAS/Films/A (2001)/a.mkv', '//nas/films'];
        yield 'a backslashed UNC path' => ['\\\\nas\\films\\A (2001)\\a.mkv', '//nas/films'];
        yield 'a Windows drive' => ['Z:\\Films\\A (2001)\\a.mkv', 'z:'];
        yield 'a Linux mount' => ['/mnt/nfs/Films/A (2001)/a.mkv', '/mnt/nfs'];
        yield 'the root mount, which is not one share' => ['/srv/films/A (2001)/a.mkv', '/srv/films/A (2001)'];
        yield 'a Mac volume' => ['/Volumes/Media/Films/a.mkv', '/Volumes/Media'];
    }

    /** A share is what goes silent as one, so a share is given up as one. */
    #[DataProvider('shares')]
    public function testAShareIsWhatGoesSilentAsOne(string $path, string $share): void
    {
        self::assertSame($share, $this->budget()->shareOf($path));
    }

    /**
     * Each wait spends from the share's budget for the whole pass. Giving the share up holds
     * every file under it, and only it, and grows the hold once.
     */
    public function testAShareSilentPastItsBudgetHoldsItsFilesAndNoOthers(): void
    {
        $budget = $this->budget();
        $budget->spend('//nas/films', 50.0);
        $budget->spend('//nas/films', 40.0);
        $before = $budget->version();
        $budget->giveUp('//nas/films');
        $budget->giveUp('//nas/films');

        self::assertSame(
            [30.0, 120.0, $before + 1, true, true, false],
            [
                $budget->remainingSeconds('//nas/films'),
                $budget->remainingSeconds('//nas/tv'),
                $budget->version(),
                $budget->holds('//nas/films/A (2001)/a.mkv'),
                $budget->holds('//NAS/Films/B (2002)/b.mkv'),
                $budget->holds('//nas/tv/S (2003)/s.mkv'),
            ],
        );
    }

    /** A root the scan found lost is held from the start, by the root and not its share. */
    public function testARootTheScanFoundLostIsHeldFromTheStart(): void
    {
        $budget = new SilentShareBudget(lostRoots: ['//nas/films/Kids'], mounts: [], asksBeforeStat: false);

        self::assertSame(
            ['//nas/films/Kids', null],
            [$budget->holderOf('//nas/films/Kids/A (2001)/a.mkv'), $budget->holderOf('//nas/films/B (2002)/b.mkv')],
        );
    }

    /**
     * The pass names each share in one line: a warning for a share that stopped answering in
     * the pass, and an info line for a root the scan already warned about. A forced refresh
     * says its files keep what they had.
     */
    public function testEachShareThatLeftFilesUnreadIsOneLine(): void
    {
        $budget = new SilentShareBudget(lostRoots: ['/mnt/lost'], mounts: [], asksBeforeStat: false);
        $budget->spend('//nas/films', 121.0);
        $budget->giveUp('//nas/films');
        foreach (['//NAS/Films/A/a.mkv', '//nas/films/B/b.mkv', '//nas/films/C/c.mkv', '/mnt/lost/D/d.mkv'] as $path) {
            $budget->defer($path);
        }
        $spy = new SpyLogger();
        $budget->report($spy, 'test', false);
        $forced = new SpyLogger();
        $budget->report($forced, 'test', true);

        self::assertSame(
            [
                ['Media info skips 3 files under //NAS/Films, because it stopped answering for 2 minutes during the media info pass. The next scan that reaches it reads them.'],
                ['Media info skips 1 file under /mnt/lost, because the scan found it lost. The next scan that reaches it reads it.'],
                ['Media info skips 3 files under //NAS/Films, because it stopped answering for 2 minutes during the media info pass. Each keeps the media info it had. Refresh again once it is back.'],
                ['Media info skips 1 file under /mnt/lost, because the scan found it lost. It keeps the media info it had. Refresh again once it is back.'],
            ],
            [
                $spy->messagesAt(LogLevel::Warning),
                $spy->messagesAt(LogLevel::Info),
                $forced->messagesAt(LogLevel::Warning),
                $forced->messagesAt(LogLevel::Info),
            ],
        );
    }

    /** A pass with nothing left unread says nothing. */
    public function testAPassThatLeftNothingUnreadSaysNothing(): void
    {
        $spy = new SpyLogger();
        $this->budget()->report($spy, 'test', false);

        self::assertSame([], $spy->entries);
    }

    /** Each file is asked about before a stat, except where a stat on a silent share fails by itself. */
    public function testEachFileIsAskedBeforeAStatUnlessThePlatformFailsTheStat(): void
    {
        self::assertSame(
            [true, false],
            [
                (new SilentShareBudget(mounts: [], asksBeforeStat: true))->asksBeforeStat(),
                (new SilentShareBudget(mounts: [], asksBeforeStat: false))->asksBeforeStat(),
            ],
        );
    }

    /**
     * A stat held for a patience or more is kept for its share until a wait counts it once. A
     * shorter one is a file that is not there, and is not kept.
     */
    public function testAStatHeldForAPatienceIsCountedOnceByTheNextWait(): void
    {
        $budget = $this->budget();
        $budget->statHeld('//nas/films/A (2001)/a.mkv', 2.9);
        $budget->statHeld('//nas/films/A (2001)/b.mkv', 85.0);
        $budget->statHeld('//NAS/Films/B (2002)/c.mkv', 4.0);

        self::assertSame(
            [89.0, 0.0, 0.0],
            [
                $budget->takeHeldStatSeconds('//nas/films'),
                $budget->takeHeldStatSeconds('//nas/films'),
                $budget->takeHeldStatSeconds('//nas/tv'),
            ],
        );
    }

    private function budget(): SilentShareBudget
    {
        return new SilentShareBudget(
            mounts: [['/', 'ext4', '/dev/sda1'], ['/mnt/nfs', 'nfs4', 'nas:/export']],
            asksBeforeStat: false,
        );
    }
}
