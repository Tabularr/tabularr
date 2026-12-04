<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use PHPUnit\Framework\TestCase;

/**
 * Other Names is a column of each provider's Title group, which a connection that keeps Standard
 * shows, because every connection stores a title's other names and Detailed adds only each name's
 * language, country, or type. The Details group, which only Detailed brings, no longer lists it.
 */
final class OtherNamesTitleGroupTest extends TestCase
{
    public function testOtherNamesIsAColumnAndAFilterOfEachProvidersTitleGroup(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $filters = MediaTableMetadata::filterFields();
        foreach (MetadataProviderColumnGroups::types() as $type) {
            self::assertArrayHasKey($type . '_title.other_names', $columns, $type);
            self::assertArrayHasKey($type . '_title.other_names', $filters, $type);
            self::assertArrayNotHasKey($type . '_details.other_names', $columns, $type);
            self::assertArrayNotHasKey($type . '_details.other_names', $filters, $type);
            self::assertNotContains('other_names', MetadataProviderDetailFields::fieldsFor($type), $type);
        }
    }

    public function testOnlyTheTitleGroupReadsOtherNamesAsAList(): void
    {
        self::assertTrue(MetadataProviderDetailFields::isListField('themoviedb_title', 'other_names'));
        self::assertTrue(MetadataProviderDetailFields::isListField('thetvdb_details', 'keywords'));
        self::assertFalse(MetadataProviderDetailFields::isListField('themoviedb_details', 'other_names'));
        self::assertFalse(MetadataProviderDetailFields::isListField('themoviedb_title', 'keywords'));
        self::assertFalse(MetadataProviderDetailFields::isListField('title', 'other_names'));
        self::assertSame('other_names', MetadataProviderDetailFields::panelFields('themoviedb')[0]);
    }
}
