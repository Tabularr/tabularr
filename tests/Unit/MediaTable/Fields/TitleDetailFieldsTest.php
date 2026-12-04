<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\TitleDetailFields;
use PHPUnit\Framework\TestCase;

/** Keeps side-table fields separate from fields with matching names in other groups. */
final class TitleDetailFieldsTest extends TestCase
{
    public function testAliasesAndTablesRespectTheGroupAsWellAsTheField(): void
    {
        self::assertSame('media_title_details', TitleDetailFields::tableFor('title', 'duration'));
        self::assertSame('td', TitleDetailFields::alias('title', 'duration', 't'));
        self::assertNull(TitleDetailFields::tableFor('general', 'duration'));
        self::assertSame('g', TitleDetailFields::alias('general', 'duration', 'g'));
        self::assertNull(TitleDetailFields::tableFor('title', 'title'));
        self::assertSame('t', TitleDetailFields::alias('title', 'title', 't'));
        self::assertSame(' LEFT JOIN media_title_details td ON td.media_title_id = t.id', TitleDetailFields::joinSql('t'));
    }
}
