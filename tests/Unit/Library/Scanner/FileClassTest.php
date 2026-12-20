<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\FileClass;
use PHPUnit\Framework\TestCase;

final class FileClassTest extends TestCase
{
    public function testEnumValues(): void
    {
        self::assertSame('unreadable', FileClass::Unreadable->value);
        self::assertSame('fast_path', FileClass::FastPath->value);
        self::assertSame('restored', FileClass::Restored->value);
        self::assertSame('renamed', FileClass::Renamed->value);
        self::assertSame('moved', FileClass::Moved->value);
        self::assertSame('relinked', FileClass::Relinked->value);
        self::assertSame('changed', FileClass::Changed->value);
        self::assertSame('new', FileClass::New->value);
        self::assertSame('unanswered', FileClass::Unanswered->value);
        self::assertSame('in_trade', FileClass::InTrade->value);
        self::assertSame('held', FileClass::Held->value);
    }

    public function testEnumCount(): void
    {
        self::assertCount(11, FileClass::cases());
    }
}
