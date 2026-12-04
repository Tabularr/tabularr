<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\FilterDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds semantic domains independently of the filter builder's menus. */
final class FieldComparisonCatalogTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function operands(): iterable
    {
        yield 'bytes' => ['file', 'file_size', 'bytes', 'number', true];
        yield 'filename' => ['file', 'filename', 'filename', 'text', false];
        yield 'path' => ['file', 'file_path', 'path', 'text', false];
        yield 'epoch' => ['file', 'file_mtime', 'timestamp', 'number', false];
        yield 'created' => ['file', 'created_at', 'timestamp', 'number', false];
        yield 'seconds' => ['general', 'duration', 'seconds', 'number', true];
        yield 'bitrate' => ['general', 'overall_bit_rate', 'bitrate', 'number', true];
        yield 'count' => ['general', 'audio_count', 'count', 'number', true];
        yield 'boolean' => ['general', 'is_streamable', 'boolean', 'boolean', false];
        yield 'title' => ['title', 'title', 'title-text', 'text', false];
        yield 'enum' => ['title', 'status', 'enum:status', 'text', false];
        yield 'text' => ['general', 'encoded_application', 'text:encoded_application', 'text', false];
        yield 'year' => ['title', 'release_year', 'year', 'number', false];
        yield 'rating' => ['plex_title', 'rating_imdb', 'rating_imdb', 'number', false];
        yield 'certification' => ['plex_title', 'content_rating', 'certification', 'text', false];
        yield 'sort title' => ['mediamanager_title', 'title_sort', 'media-manager-sort-title', 'text', false];
        yield 'calculated count' => ['calc_file', 'duplicate_group_size', 'count', 'number', true];
        yield 'calculated bytes' => ['calc_title', 'total_file_size', 'bytes', 'number', true];
        yield 'extension' => ['general', 'file_extension', 'extension', 'text', false];
        yield 'encoded date' => ['general', 'encoded_date', 'timestamp', 'number', false];
    }

    #[DataProvider('operands')]
    public function testOperandDomain(string $source, string $field, string $domain, string $kind, bool $percent): void
    {
        self::assertSame(['domain' => $domain, 'kind' => $kind, 'percent' => $percent], FieldComparisonCatalog::field($source, $field));
        self::assertNotNull(FieldComparisonCatalog::expression($source, $field));
    }

    public function testNonscalarAndUnknownFieldsHaveNoOperandOrExpression(): void
    {
        foreach ([['unknown', 'title'], ['file', 'library_id'], ['general', 'extra'], ['title', 'genres'],
            ['mediamanager_title', 'tags'], ['plex_file', 'file_size'], ['plex_title', 'genres'],
            ['calc_title', 'file_size_deviation'], ['calc_file', 'unknown'], ['plex_volume', 'title']] as [$source, $field]) {
            self::assertNull(FieldComparisonCatalog::field($source, $field), $source . '.' . $field);
            self::assertNull(FieldComparisonCatalog::expression($source, $field));
        }
    }

    public function testEpochStorageAndTitleDetailAliasesResolveIndependently(): void
    {
        self::assertSame('mf."file_mtime"', FieldComparisonCatalog::expression('file', 'file_mtime'));
        self::assertSame('CAST(' . FilterDate::instantSql('mf."created_at"') . ' AS INTEGER)', FieldComparisonCatalog::expression('file', 'created_at'));
        self::assertSame('mtd."duration"', FieldComparisonCatalog::expression('title', 'duration'));
        self::assertSame('mmt."album_type"', FieldComparisonCatalog::expression('mediamanager_title', 'sub_type'));
    }
}
