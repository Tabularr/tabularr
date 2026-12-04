<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Web\ValueCatalogs\CatalogEntry;
use PHPUnit\Framework\TestCase;

final class CatalogEntryTest extends TestCase
{
    public function testAnEntryEncodesItsValueLabelAndAliases(): void
    {
        self::assertSame(
            ['value' => 'de', 'label' => 'German', 'aliases' => ['deu', 'ger']],
            (new CatalogEntry('de', 'German', ['deu', 'ger']))->toArray(),
        );
        self::assertSame([], (new CatalogEntry('nf', 'Netflix'))->aliases);
    }

    public function testAnEntryWithMembersEncodesThemAndItsDetail(): void
    {
        self::assertSame(
            ['value' => '@audio', 'label' => '@audio', 'aliases' => [], 'members' => ['mka', 'flac'], 'detail' => '2 extensions'],
            (new CatalogEntry('@audio', '@audio', [], ['mka', 'flac'], '2 extensions'))->toArray(),
        );
        self::assertArrayNotHasKey('detail', (new CatalogEntry('mka', 'mka', [], [], 'ignored'))->toArray());
    }
}
