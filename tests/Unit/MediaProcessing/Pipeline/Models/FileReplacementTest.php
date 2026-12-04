<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use PHPUnit\Framework\TestCase;

final class FileReplacementTest extends TestCase
{
    public function testMakeDerivesRenamedTrueWhenPathChanges(): void
    {
        $r = FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', '/trash/a.mkv');

        self::assertSame('/lib/a.mkv', $r->originalPath);
        self::assertSame('/lib/a [CMv1].mkv', $r->installedPath);
        self::assertSame('/trash/a.mkv', $r->trashPath);
        self::assertTrue($r->renamed);
    }

    public function testMakeDerivesRenamedFalseWhenPathKept(): void
    {
        $r = FileReplacement::make('/lib/a.mkv', '/lib/a.mkv', '/trash/a.mkv');

        self::assertFalse($r->renamed);
    }

    /** A sidecar both passes moved is one move from its first path to its last, beside the ones moved once. */
    public function testChainedWithJoinsTheSidecarMovesOfBothPasses(): void
    {
        $first = FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', null, [
            new SidecarMove('/lib/a.en.srt', '/lib/a [CMv1].en.srt'),
        ]);
        $second = FileReplacement::make('/lib/a [CMv1].mkv', '/lib/a [CMv2].mkv', null, [
            new SidecarMove('/lib/a [CMv1].en.srt', '/lib/a [CMv2].en.srt'),
            new SidecarMove('/lib/a [CMv1].nfo', '/lib/a [CMv2].nfo'),
        ]);

        self::assertEquals([
            new SidecarMove('/lib/a.en.srt', '/lib/a [CMv2].en.srt'),
            new SidecarMove('/lib/a [CMv1].nfo', '/lib/a [CMv2].nfo'),
        ], $first->chainedWith($second)->sidecarMoves);
    }

    public function testChainedWithCollapsesToFirstOriginLatestInstalled(): void
    {
        $first = FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', '/trash/a1.mkv');
        $second = FileReplacement::make('/lib/a [CMv1].mkv', '/lib/a [CMv2].mkv', '/trash/a2.mkv');

        $chained = $first->chainedWith($second);

        self::assertSame('/lib/a.mkv', $chained->originalPath);
        self::assertSame('/lib/a [CMv2].mkv', $chained->installedPath);
        // The FIRST trash path, because it is the one holding the file named by the
        // originalPath this record keeps: pass 1 trashed the pristine input, pass 2
        // trashed pass 1's intermediate. Taking a2 here would pair /lib/a.mkv with the
        // bytes of a [CMv1], so an undo would restore the intermediate, not the input.
        self::assertSame('/trash/a1.mkv', $chained->trashPath);
        self::assertTrue($chained->renamed);
    }

    public function testChainedWithAdoptsTheNextTrashPathWhenTheFirstPassKeptNothing(): void
    {
        // Pass 1 was a bare rename-in-place (nothing trashed); pass 2 did the install
        // swap, so its trash path is the only copy of the original content there is.
        $first = FileReplacement::make('/lib/a.mkv', '/lib/a [CMv1].mkv', null);
        $second = FileReplacement::make('/lib/a [CMv1].mkv', '/lib/a [CMv2].mkv', '/trash/a2.mkv');

        $chained = $first->chainedWith($second);

        self::assertSame('/lib/a.mkv', $chained->originalPath);
        self::assertSame('/trash/a2.mkv', $chained->trashPath);
        self::assertTrue($chained->renamed);
    }
}
