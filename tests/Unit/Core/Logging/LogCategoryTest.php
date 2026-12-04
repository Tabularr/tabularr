<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

/** Pins the class-derived category and its rendered identity beside declared channels. */
final class LogCategoryTest extends TestCase
{
    public function testClassIdentityProducesItsShortName(): void
    {
        self::assertSame('LogCategoryTest', LogCategory::forClass(self::class));
        self::assertSame('DateTimeImmutable', LogCategory::forClass(\DateTimeImmutable::class));
    }

    public function testDerivedAndDeclaredCategoriesRenderAsTheirShortLabels(): void
    {
        $classRecord = new LogRecord(LogLevel::Info, 'message', 'timestamp', category: LogCategory::forClass(self::class));
        $channelRecord = new LogRecord(LogLevel::Info, 'message', 'timestamp', category: LogChannel::HLS);

        self::assertSame('[LogCategoryTest] message', $classRecord->renderedMessage());
        self::assertSame('[HLS] message', $channelRecord->renderedMessage());
    }
}
