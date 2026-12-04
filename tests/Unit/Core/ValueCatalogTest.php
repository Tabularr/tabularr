<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\RowReference;
use App\Core\ValueCatalog;
use PHPUnit\Framework\TestCase;

final class ValueCatalogTest extends TestCase
{
    public function testTheIdsAreTheCatalogInventory(): void
    {
        self::assertSame(
            [
                'language', 'audio-language', 'subtitle-language', 'subtitle-format', 'track-role', 'audio-codec',
                'channel-layout', 'video-format-level', 'streaming-service', 'extension', 'file-type', 'connection',
                'library', 'title-tag', 'release-group',
            ],
            array_map(static fn(ValueCatalog $catalog): string => $catalog->value, ValueCatalog::cases()),
        );
    }

    public function testACaseEncodesAsItsIdInJson(): void
    {
        self::assertSame('{"suggest":"subtitle-language"}', json_encode(['suggest' => ValueCatalog::SubtitleLanguage]));
    }

    public function testOnlyRowIdAndRoleCatalogsHideTheirValues(): void
    {
        $hiding = array_filter(ValueCatalog::cases(), static fn(ValueCatalog $catalog): bool => $catalog->hidesValues());

        self::assertSame([ValueCatalog::TrackRole, ValueCatalog::Connection, ValueCatalog::Library], array_values($hiding));
    }

    /** A field of row ids reads what is typed as a name, in the page as on the server. */
    public function testThePageNamesTheSameCatalogsOfRowIds(): void
    {
        $ids = [];
        foreach (ValueCatalog::cases() as $catalog) {
            if ($catalog->holdsRowIds()) {
                self::assertNotNull(RowReference::tryFrom($catalog->value));
                self::assertSame(RowReference::from($catalog->value), RowReference::ofField(['suggest' => $catalog]));
                $ids[] = '"' . $catalog->value . '"';
            }
        }
        $script = file_get_contents(dirname(__DIR__, 3) . '/web/assets/js/app/value-catalogs.js');

        self::assertIsString($script);
        self::assertStringContainsString('export const ROW_ID_CATALOGS = Object.freeze([' . implode(', ', $ids) . ']);', $script);
        self::assertNull(RowReference::ofField(['suggest' => ValueCatalog::TrackRole]));
    }

    public function testTheEnumImportsNothingSoAnyLayerMayNameIt(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Core/ValueCatalog.php');

        self::assertIsString($source);
        self::assertDoesNotMatchRegularExpression('/^use /m', $source);
    }
}
