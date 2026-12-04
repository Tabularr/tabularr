<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Core\Models\Result;
use App\Web\PresetBrowser\LibraryDrawTurn;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds that a drawing of a preset on the person's library stays dropped once its page no longer waits
 * for it, whatever the page drops or asks for after it, so a drawing nobody waits for never runs to its
 * end on one of the server's few workers, and never keeps the turn from the drawing the page waits for.
 */
final class LibraryDrawTurnTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PAGE = '0123456789abcdef';

    private const string OTHER_PAGE = 'fedcba9876543210';

    private string $lock;

    protected function setUp(): void
    {
        $this->lock = $this->createTemporaryDirectory('library-draw-turn') . '/' . LibraryDrawTurn::FILE_NAME;
    }

    /**
     * A page that steps through three presets drops its second drawing while the first still holds the
     * turn, and the third then drops the first. The second must stay dropped, or it draws in full once the
     * first stops while the third waits for it and gives up.
     */
    public function testADroppedDrawingStaysDroppedWhenAnotherIsDroppedAfterIt(): void
    {
        $turn = new LibraryDrawTurn($this->lock);

        $turn->drop(self::PAGE . '-2');
        $turn->drop(self::PAGE . '-1');

        self::assertTrue($turn->isDropped(self::PAGE . '-2'), 'The second drawing was dropped, and dropping the first undid that.');
        self::assertTrue($turn->isDropped(self::PAGE . '-1'));
        self::assertFalse($turn->isDropped(self::PAGE . '-3'), 'A drawing the page asked for after its drops was dropped with them.');
    }

    /** Another page's drop leaves this page's dropped drawing dropped, and drops none of this page's. */
    public function testAnotherPagesDropKeepsThisPagesDrop(): void
    {
        $turn = new LibraryDrawTurn($this->lock);

        $turn->drop(self::PAGE . '-4');
        $turn->drop(self::OTHER_PAGE . '-9');

        self::assertTrue($turn->isDropped(self::PAGE . '-4'), 'Another page dropping its own drawing undid this page\'s drop.');
        self::assertFalse($turn->isDropped(self::PAGE . '-5'));
        self::assertTrue($turn->isDropped(self::OTHER_PAGE . '-9'));
    }

    /**
     * A page asks for a drawing only for the preset it shows, so a newer drawing of the page drops every
     * older drawing of it: the one that holds the turn and one that still waits for it.
     */
    public function testANewerDrawingDropsEveryOlderDrawingOfItsPage(): void
    {
        $held = fopen($this->lock, 'c');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        file_put_contents(dirname($this->lock) . '/' . LibraryDrawTurn::HOLDER_FILE_NAME, self::PAGE . '-1');
        $turn = new LibraryDrawTurn($this->lock, 100);

        $waited = $turn->hold(static fn(): Result => Result::success(), self::PAGE . '-3');
        flock($held, LOCK_UN);
        fclose($held);

        self::assertTrue($waited->isFailure(), 'The older drawing still held the turn when the wait ended.');
        self::assertTrue($turn->isDropped(self::PAGE . '-1'), 'The drawing that held the turn was left to run.');
        self::assertTrue($turn->isDropped(self::PAGE . '-2'), 'A drawing that waited for the turn was left to run once it got it.');
        self::assertFalse($turn->isDropped(self::OTHER_PAGE . '-2'));
    }

    /** A drawing dropped before it gets the turn never starts, so it reads nothing for a page that moved on. */
    public function testADrawingDroppedBeforeItsTurnNeverStarts(): void
    {
        $turn = new LibraryDrawTurn($this->lock);
        $turn->drop(self::PAGE . '-2');
        $started = false;

        $answer = $turn->hold(static function () use (&$started): Result {
            $started = true;

            return Result::success();
        }, self::PAGE . '-2');

        self::assertFalse($started, 'A dropped drawing started once it had the turn.');
        self::assertTrue($answer->isFailure());
        self::assertStringContainsString('dropped', $answer->getMessage());
    }

    /** A drawing without an ID, or with a text that is no drawing ID, is never dropped. */
    public function testADrawingWithoutAnIdIsNeverDropped(): void
    {
        $turn = new LibraryDrawTurn($this->lock);
        $turn->drop(self::PAGE . '-7');

        self::assertFalse($turn->isDropped(''));
        self::assertFalse($turn->isDropped('not an id'));
        self::assertTrue($turn->hold(static fn(): Result => Result::success(), '')->isSuccess());
    }

    /** The record of drops stays small, because a page drops a drawing at each step through the presets. */
    public function testTheRecordOfDropsStaysSmall(): void
    {
        $turn = new LibraryDrawTurn($this->lock);
        for ($page = 0; $page < 500; $page++) {
            $turn->drop(sprintf('%016x-%d', $page, 1));
        }

        $size = filesize(dirname($this->lock) . '/' . LibraryDrawTurn::DROPPED_FILE_NAME);
        self::assertNotFalse($size);
        self::assertLessThan(4096, $size);
        self::assertTrue($turn->isDropped(sprintf('%016x-%d', 499, 1)), 'The newest drop was not kept.');
    }
}
