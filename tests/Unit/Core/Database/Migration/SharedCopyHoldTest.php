<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\SharedCopyHold;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The hold the config.json sync asks follows the marker in the folder of the database this
 * process opens, so a data root with no marker of its own that names a marked folder is held, an
 * install with no marker anywhere is not, and the checkout the marker names is not. A held root
 * without a marker of its own saves no connection and no library into the copy.
 */
final class SharedCopyHoldTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFolderWithoutAMarkerHoldsNothing(): void
    {
        $root = $this->createTemporaryDirectory('hold-root');

        self::assertFalse((new SharedCopyHold($root, self::checkout(), $root . '/databases/tabularr.db'))->holdsThisCode());
    }

    public function testTheMarkerInTheDatabasesFolderHoldsAnotherCheckoutOnly(): void
    {
        $root = $this->createTemporaryDirectory('hold-root');
        $copies = $this->createTemporaryDirectory('hold-shared-databases');
        $main = $this->createTemporaryDirectory('hold-main');
        self::assertTrue(SharedCopyGuard::writeMarker($copies, $main));

        $held = new SharedCopyHold($root, self::checkout(), $copies . '/tabularr.db');

        self::assertTrue($held->holdsThisCode());
        self::assertSame($copies . '/tabularr.db', $held->databasePath());
        self::assertFalse((new SharedCopyHold($root, $main, $copies . '/tabularr.db'))->holdsThisCode(), 'The checkout the marker names is not held.');
    }

    /**
     * Saves are refused only where the hold applies and the data root holds no marker of its own,
     * a root that names another root's copy. The main checkout's root, marked as the copy's folder
     * is, keeps its saves, and so does an install, which is never held.
     */
    public function testSavesAreRefusedOnlyOnAHeldRootWithoutItsOwnMarker(): void
    {
        $root = $this->createTemporaryDirectory('hold-root');
        $copies = $this->createTemporaryDirectory('hold-shared-databases');
        $main = $this->createTemporaryDirectory('hold-main');

        self::assertFalse((new SharedCopyHold($root, self::checkout(), $copies . '/tabularr.db'))->refusesSaves(), 'An install with no marker anywhere saves.');

        self::assertTrue(SharedCopyGuard::writeMarker($copies, $main));
        self::assertTrue((new SharedCopyHold($root, self::checkout(), $copies . '/tabularr.db'))->refusesSaves(), 'A root that names another root\'s copy saves nothing.');
        self::assertFalse((new SharedCopyHold($root, $main, $copies . '/tabularr.db'))->refusesSaves(), 'The checkout the marker names saves.');

        self::assertTrue(SharedCopyGuard::writeMarker($root, $main));
        self::assertFalse((new SharedCopyHold($root, self::checkout(), $copies . '/tabularr.db'))->refusesSaves(), 'A worktree on the main root saves.');
    }

    /** This test's checkout, a git checkout the marker does not name. */
    private static function checkout(): string
    {
        $checkout = dirname(__DIR__, 5);
        self::assertFileExists($checkout . '/.git', 'The suite runs from a git checkout.');

        return $checkout;
    }
}
