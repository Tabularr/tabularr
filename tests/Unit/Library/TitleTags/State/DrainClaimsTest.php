<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Library\TitleTags\State\DrainClaims;
use PHPUnit\Framework\TestCase;

/** Each send keeps its own count, up to three, beside its neighbors and across pages. */
final class DrainClaimsTest extends TestCase
{
    public function testEachSendIsCountedByItself(): void
    {
        $claims = new DrainClaims();
        foreach ([1, 2, 2, 3, 3, 3, 3, 16383, 16384, 16384, 9_000_000] as $id) {
            $claims->add($id);
        }

        foreach ([0 => 0, 1 => 1, 2 => 2, 3 => 3, 4 => 0, 16383 => 1, 16384 => 2, 16385 => 0, 9_000_000 => 1, 9_000_001 => 0] as $id => $count) {
            self::assertSame($count, $claims->of($id), 'send ' . $id);
        }
    }
}
