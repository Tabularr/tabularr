<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ShareRootCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The disk question child passes on a false answer only once the share root answers. A test
 * cannot silence a real share, so a root that is not there stands in for one that does not
 * open, and the SMB connection check is left to the lab.
 */
final class ShareRootCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testARootThatOpensAnswers(): void
    {
        $root = $this->createTemporaryDirectory('share-root');

        self::assertTrue(ShareRootCheck::state($root, false));
        self::assertTrue(ShareRootCheck::await($root, false, static fn(): bool => true, 1.0));
    }

    /** A mount point that is gone, or a drive letter whose share does not open, is silent rather than an answer. */
    public function testARootThatDoesNotOpenIsSilent(): void
    {
        $missing = $this->createTemporaryDirectory('share-root') . '/unmounted';

        self::assertNull(ShareRootCheck::state($missing, false));
        self::assertNull(ShareRootCheck::state($missing, true), 'A root that names no server has nothing to connect to.');
    }

    /** The wait ends when the parent stops listening, and when the share stays silent past its limit. */
    public function testTheWaitEndsWhenTheParentGoesOrTheShareStaysSilent(): void
    {
        $missing = $this->createTemporaryDirectory('share-root') . '/unmounted';
        $asked = 0;

        self::assertFalse(ShareRootCheck::await($missing, false, static function () use (&$asked): bool {
            $asked++;

            return $asked < 3;
        }, 30.0));
        self::assertSame(3, $asked);

        $startedAt = hrtime(true);
        self::assertFalse(ShareRootCheck::await($missing, false, static fn(): bool => true, 0.3));
        self::assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
    }

    public function testTheFolderAndServerOfEachRootSpelling(): void
    {
        self::assertSame('\\\\nas\\media\\', ShareRootCheck::folder('//nas/media', true));
        self::assertSame('Z:\\', ShareRootCheck::folder('Z:', true));
        self::assertSame('/mnt/media', ShareRootCheck::folder('/mnt/media', false));
        self::assertSame('/Volumes/share1', ShareRootCheck::folder('/Volumes/share1', false));
        self::assertSame('nas', ShareRootCheck::host('//nas/media'));
        self::assertSame('192.168.1.20', ShareRootCheck::host('\\\\192.168.1.20\\media'));
        self::assertSame('', ShareRootCheck::host('Z:'));
        self::assertSame('', ShareRootCheck::host('/mnt/media'));
    }
}
