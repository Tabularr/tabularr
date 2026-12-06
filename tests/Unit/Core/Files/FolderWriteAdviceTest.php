<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FolderWriteAdvice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A folder on a full disk, or past its quota, is told to free some space, and every other refusal
 * to check ownership and permissions, whatever the case of the operating system's words.
 */
final class FolderWriteAdviceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function reasons(): iterable
    {
        yield 'a full disk, as PHP words it' => ['Failed to open stream: No space left on device', 'Free some space on the disk that holds it'];
        yield 'a used-up quota' => ['fopen(): Disk quota exceeded', 'Free some space on the disk that holds it'];
        yield 'a refusal' => ['Permission denied', 'Check ownership and permissions on it'];
        yield 'a read-only mount' => ['Read-only file system', 'Check ownership and permissions on it'];
        yield 'no reason' => ['', 'Check ownership and permissions on it'];
    }

    #[DataProvider('reasons')]
    public function testTheAdviceFollowsTheReason(string $detail, string $advice): void
    {
        self::assertSame($advice, FolderWriteAdvice::forDetail($detail));
        self::assertSame(str_starts_with($advice, 'Free'), FolderWriteAdvice::saysNoRoom($detail));
    }
}
