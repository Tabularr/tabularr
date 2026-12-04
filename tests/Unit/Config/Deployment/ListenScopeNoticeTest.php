<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ListenScopeNotice;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ListenScopeNoticeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** No record reads as no move, and a record creates its folder and keeps the latest move. */
    public function testAMoveIsRecordedWithItsTime(): void
    {
        $notice = new ListenScopeNotice($this->createTemporaryDirectory('listen-notice') . '/runtime/' . ListenScopeNotice::FILE_NAME);
        self::assertSame('', $notice->movedAt());

        self::assertTrue($notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());
        self::assertSame('2026-11-20T03:00:00+00:00', $notice->movedAt());

        self::assertTrue($notice->record(new DateTimeImmutable('2026-12-01T09:00:00+00:00'))->isSuccess());
        self::assertSame('2026-12-01T09:00:00+00:00', $notice->movedAt());
    }
}
