<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\RoomKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** The kind of room a file needs is read from the file's own extension, under a waiting or a trashed name too. */
#[CoversClass(RoomKind::class)]
final class RoomKindTest extends TestCase
{
    public function testAFileIsOfTheKindOfItsOwnExtension(): void
    {
        self::assertSame(RoomKind::Media, RoomKind::ofPath('/media/Movies/Dune (2021)/Dune (2021).MKV'));
        self::assertSame(RoomKind::Small, RoomKind::ofPath('/media/Movies/Dune (2021)/Dune (2021).en.srt'));
        self::assertSame(RoomKind::Unknown, RoomKind::ofPath('/media/Movies/Dune (2021)/notes.zzz'));
    }

    public function testAStagedOrTrashedFileIsOfTheKindOfTheFileItIs(): void
    {
        self::assertSame(RoomKind::Media, RoomKind::ofPath('/media/Movies/Dune (2021)/.tmp/.Dune (2021).a1b2c3d4.mkv.tabularr-part'));
        self::assertSame(RoomKind::Small, RoomKind::ofPath('/media/Movies/Dune (2021)/.tmp/.Dune (2021).a1b2c3d4.en.srt.tabularr-part'));
        self::assertSame(RoomKind::Media, RoomKind::ofPath('/media/.trash/Movies/Dune (2021)/Dune (2021).mkv.trashed'));
    }
}
