<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\OwedNameTradesFactory;

/** A library scan leaves the files of an unfinished trade, what lies beside them included, and no other. */
final class UnfinishedTradeFilesTest extends TestCase
{
    private const string SEASON = '/tv/Show/Season 01/';

    public function testTheVideosAndWhatLiesBesideThemAreHeldUntilTheTradeIsOver(): void
    {
        $owed = new OwedNameTradesFactory();
        $files = $owed->files();
        $member = static fn(string $old, string $new): NameTradeMember => new NameTradeMember(self::SEASON . $old . '.mkv', self::SEASON . $new . '.mkv', expected: [
            new SidecarMove(self::SEASON . $old . '.en.srt', self::SEASON . $new . '.en.srt'),
            new SidecarMove(self::SEASON . $old . '.trickplay', self::SEASON . $new . '.trickplay', true),
        ]);
        $id = $owed->repository->write([$member('a', 'b'), $member('b', 'a')], new ProcessIdentity(42, 'mark'), 1)->getValue();
        $aside = new NameTradeAside(0, self::SEASON . 'a.nfo', self::SEASON . '.0123abcd.trading-names/a.nfo', self::SEASON . 'a.mkv');
        self::assertTrue($owed->repository->update($id, [$aside], [])->isSuccess());
        $inTrade = [self::SEASON . 'a.mkv', self::SEASON . 'b.mkv', self::SEASON . 'b.en.srt', self::SEASON . 'a.trickplay/320/0.jpg', self::SEASON . 'a.nfo'];
        $others = [self::SEASON . 'c.mkv', self::SEASON . 'a.mkv.txt', self::SEASON . 'ab.en.srt'];

        self::assertSame($others, $files->without([...$inTrade, ...$others]));
        self::assertSame([true, false], [$files->holds($inTrade[0]), $files->holds($others[0])]);

        self::assertTrue($owed->repository->rows->delete($id)->isSuccess());
        self::assertSame($inTrade, $files->without($inTrade));
    }

    /** A file the database did not answer about is left for the next scan. */
    public function testEveryFileIsHeldWhileTheDatabaseDoesNotAnswer(): void
    {
        $owed = new OwedNameTradesFactory();
        $files = $owed->files();
        self::assertTrue($owed->db->exec('DROP VIEW IF EXISTS temp.scan_owed_work_items'));
        self::assertTrue($owed->db->exec('DROP TABLE IF EXISTS scan_owed_work_items'));

        self::assertSame([], $files->without([self::SEASON . 'a.mkv']));
        self::assertTrue($files->holds(self::SEASON . 'a.mkv'));
    }
}
