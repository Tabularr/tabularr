<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Http;

use App\Config\SettingsRegistry;
use App\Web\Api\V1\Http\Cursor;
use PHPUnit\Framework\TestCase;

/** A cursor is the keyset of the last row of a page, and nothing longer than one is decoded. */
final class CursorTest extends TestCase
{
    public function testACursorReadsBackAsItsKeyset(): void
    {
        $keyset = ['name' => str_repeat('A long title ', 300), 'id' => 42];

        self::assertSame($keyset, Cursor::decode(Cursor::encode($keyset)));
    }

    /** No page answers a cursor this long, so a caller made it, and decoding it could take seconds. */
    public function testACursorLongerThanAnyPageAnswersIsNotDecoded(): void
    {
        $members = [];
        for ($i = 0; count($members) < 2_000; $i++) {
            $members['k' . $i] = 0;
        }
        $long = Cursor::encode($members);

        self::assertGreaterThan(SettingsRegistry::API_CURSOR_MAX_LENGTH, strlen($long));
        self::assertNull(Cursor::decode($long));
        self::assertNotNull(Cursor::decode(Cursor::encode(['id' => 1])));
    }
}
