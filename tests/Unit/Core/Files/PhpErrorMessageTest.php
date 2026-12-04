<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PhpErrorMessage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * PhpErrorMessage words the last PHP diagnostic without its call prefix.
 */
final class PhpErrorMessageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheCallPrefixIsDropped(): void
    {
        error_clear_last();
        self::assertFalse(@fopen($this->createTemporaryDirectory('php-error') . '/missing.bin', 'rb'));

        $message = PhpErrorMessage::last('fallback');

        self::assertStringStartsWith('Failed to open stream: ', $message);
        self::assertStringNotContainsString('fopen(', $message);
    }

    /** A title folder's year stands in parentheses. */
    public function testAPathWithParenthesesIsDroppedWhole(): void
    {
        error_clear_last();
        self::assertFalse(@fopen($this->createTemporaryDirectory('php-error') . '/Film (2001)/Film (2001).en.srt', 'r+b'));

        self::assertSame('Failed to open stream: No such file or directory', PhpErrorMessage::last('fallback'));
    }

    public function testTheFallbackStandsInWhenNothingWasRecorded(): void
    {
        error_clear_last();

        self::assertSame('it cannot be opened', PhpErrorMessage::last('it cannot be opened'));
    }
}
