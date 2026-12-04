<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteTagItemState;
use PHPUnit\Framework\TestCase;

/** Pins that an item state matches tag keys exactly. */
final class RemoteTagItemStateTest extends TestCase
{
    public function testCarriesMatchesAKeyExactly(): void
    {
        $state = new RemoteTagItemState(10, '101', ['208', 'Anime']);

        self::assertSame(
            [true, true, false, false, false],
            [$state->carries('208'), $state->carries('Anime'), $state->carries('20'), $state->carries('anime'), $state->carries('')],
        );
    }
}
