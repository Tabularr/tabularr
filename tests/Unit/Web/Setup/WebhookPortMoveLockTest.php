<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\WebhookPortMoveLock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The lock one move of the webhooks Setup added holds, so a second click or a click after a reload
 * moves nothing while the first runs, and the page drawn meanwhile can tell that a move is at work.
 */
final class WebhookPortMoveLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testASecondHolderWaitsForNothingAndRunsNothingWhileTheFirstHoldsIt(): void
    {
        $runtime = $this->createTemporaryDirectory('webhook-move-lock') . '/runtime';
        $first = WebhookPortMoveLock::in($runtime);
        $second = WebhookPortMoveLock::in($runtime);
        self::assertFalse($second->isHeld());

        $inside = $first->whileHeld(static fn(): array => [
            $second->isHeld(),
            $second->whileHeld(static fn(): string => 'ran'),
        ]);

        self::assertSame([true, null], $inside, 'a second holder sees the move at work and runs nothing');
        self::assertFalse($second->isHeld(), 'the lock is released when the work ends');
        self::assertSame('ran', $second->whileHeld(static fn(): string => 'ran'));
    }

    /** A data root whose runtime folder does not exist yet still locks, because the lock makes the folder. */
    public function testTheLockMakesItsFolder(): void
    {
        $runtime = $this->createTemporaryDirectory('webhook-move-lock-folder') . '/runtime/new';
        $lock = WebhookPortMoveLock::in($runtime);

        self::assertSame([true], $lock->whileHeld(static fn(): array => [WebhookPortMoveLock::in($runtime)->isHeld()]));
        self::assertFileExists($runtime . '/' . WebhookPortMoveLock::FILE_NAME);
    }
}
