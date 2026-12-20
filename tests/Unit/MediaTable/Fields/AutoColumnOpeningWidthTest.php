<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\HeaderLabelWidth;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * An Auto column opens at a width its usual values need, which it keeps while Auto-Expand Columns is
 * off, so a count does not open at 160 pixels over one digit.
 *
 * Version 333 set to Auto the columns of the shipped column templates that had a fixed width for no
 * reason but their usual values, which `tests/Fixtures/TemplateCopies/templates-at-v332.json` keeps.
 * With the setting off none of them opens wider than it did, unless its header needs more, and the
 * widths an Auto column may grow to stay as they were, so a file with several tracks keeps its room.
 */
#[CoversClass(MediaColumnReferenceCatalog::class)]
#[ReadsFolders('web/assets/templates/column')]
final class AutoColumnOpeningWidthTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../../web/assets/templates/';
    private const string AT_V332 = __DIR__ . '/../../../Fixtures/TemplateCopies/templates-at-v332.json';

    /** The left and right padding of a header cell, `--space-5` on each side in table.css. */
    private const int HEADER_PADDING = 20;

    /** @return iterable<string, array{string}> */
    public static function changedTemplates(): iterable
    {
        foreach (array_keys(Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::AT_V332), true))) as $id) {
            yield $id => [$id];
        }
    }

    #[DataProvider('changedTemplates')]
    public function testNoColumnSetToAutoOpensWiderThanItsFixedWidthWas(string $id): void
    {
        $then = Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::AT_V332), true));
        $before = self::columns($then[$id] ?? []);
        $now = self::columns(json_decode((string) file_get_contents(self::TEMPLATES . $id . '.json'), true));
        $checked = 0;
        foreach ($before as $key => $column) {
            $fixed = (int) Cast::toString($column['width'] ?? '');
            if ($fixed === 0 || ($now[$key]['width'] ?? null) !== 'auto') {
                continue;
            }
            $checked++;
            $label = Cast::toString($now[$key]['label'] ?? '');
            $provider = MediaColumnReferenceCatalog::providerAutoWidths($key, $label);
            $opens = (int) ($provider['default_width'] ?? MediaColumnReferenceCatalog::openingWidthInFormat($key, Cast::toString($now[$key]['format'] ?? '')));
            $header = $provider['header_width'] ?? (int) ceil(HeaderLabelWidth::label($label)) + self::HEADER_PADDING;

            self::assertGreaterThan(0, $opens, $key);
            self::assertLessThanOrEqual(max($fixed, $header), $opens, $id . ': ' . $key . ' opens at ' . $opens . 'px, its fixed width was ' . $fixed . 'px, and its header needs ' . $header . 'px.');
        }
        self::assertGreaterThan(0, $checked, $id . ' has a column that became Auto.');
    }

    /** @return iterable<string, array{string, string, string}> A column, the width it opens at, and the widest Auto makes it. */
    public static function shortValues(): iterable
    {
        yield 'a count' => ['calc_title.entry_count', '70px', '380px'];
        yield 'a year' => ['title.release_year', '70px', '380px'];
        yield 'a yes or no' => ['plex_file.file_exists', '70px', '380px'];
        yield 'a percentage' => ['calc_volume.completion_percent', '80px', '380px'];
        yield 'a date' => ['entry.release_date', '100px', '380px'];
        yield 'a rating in stars' => ['title.rating_rt_critic', '100px', '380px'];
        yield 'the bitrates of the tracks' => ['audio.bit_rate', '100px', '380px'];
        yield 'the channels of the tracks' => ['audio.channels', '90px', '380px'];
        yield 'a size' => ['calc_title.total_file_size', '110px', '380px'];
    }

    /** The width a column opens at leaves the widest Auto makes it as its width level sets it. */
    #[DataProvider('shortValues')]
    public function testAShortValueOpensNarrowAndKeepsItsAutoMaximum(string $key, string $opens, string $maximum): void
    {
        $column = MediaColumnReferenceCatalog::columns()[$key] ?? [];

        self::assertSame([$opens, $maximum], [$column['default_width'] ?? null, $column['auto_max_width'] ?? null]);
    }

    /**
     * Modified opens at 160 pixels, which hold a date with its time, and at 140 in a preset that writes it
     * as the time since it, such as Folder Review. Added opens at its own 120 in both.
     */
    public function testADateWrittenAsTheTimeSinceItOpensNarrower(): void
    {
        $opens = MediaColumnReferenceCatalog::openingWidthInFormat(...);

        self::assertSame(['160px', '160px', '140px'], [$opens('file.file_mtime', 'auto'), $opens('file.file_mtime', 'datetime'), $opens('file.file_mtime', 'relative')]);
        self::assertSame(['120px', '120px'], [$opens('file.created_at', 'auto'), $opens('file.created_at', 'relative')]);
        self::assertSame(['70px', '70px'], [$opens('title.release_year', 'auto'), $opens('title.release_year', 'relative')]);
    }

    /** The Status and the Languages of other sources hold longer values, so only the Media Manager's open narrower. */
    public function testOnlyTheSourceWithShortValuesOpensNarrow(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        self::assertSame(['110px', '160px'], [$columns['mediamanager_title.status']['default_width'] ?? null, $columns['title.status']['default_width'] ?? null]);
        self::assertSame(['150px', '220px'], [$columns['mediamanager_file.languages']['default_width'] ?? null, $columns['nfo_title.languages']['default_width'] ?? null]);
    }

    /** @return array<string, array<string, mixed>> A template's columns by their keys. */
    private static function columns(mixed $template): array
    {
        $columns = [];
        foreach (Cast::toList(Cast::toStringKeyedArray($template)['config'] ?? []) as $column) {
            $column = Cast::toStringKeyedArray($column);
            $columns[Cast::toString($column['key'] ?? '')] = $column;
        }

        return $columns;
    }
}
