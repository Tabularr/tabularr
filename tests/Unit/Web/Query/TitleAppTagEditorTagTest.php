<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\TitleAppTagEditorTag;
use PHPUnit\Framework\TestCase;

/** Pins the catalog row's remote identity and title membership. */
final class TitleAppTagEditorTagTest extends TestCase
{
    public function testFromRowPreservesNumericKeysAsStrings(): void
    {
        self::assertEquals(
            new TitleAppTagEditorTag('33', 'Anime', true),
            TitleAppTagEditorTag::fromRow(['remote_key' => 33, 'name' => 'Anime', 'current' => 1]),
        );
        self::assertEquals(new TitleAppTagEditorTag('', '', false), TitleAppTagEditorTag::fromRow([]));
    }
}
