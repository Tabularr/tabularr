<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\HeaderLabelWidth;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A metadata provider column shows its whole header at its default width, such as Fetched With
 * Your API Key, which a column of 160 pixels cut. The widths a browser measured in the header's
 * font are in `tests/Fixtures/MediaGrid/header-label-widths.json`.
 */
#[CoversClass(MediaColumnReferenceCatalog::class)]
#[CoversClass(HeaderLabelWidth::class)]
final class ProviderColumnHeaderWidthTest extends TestCase
{
    public function testEveryProviderColumnShowsItsWholeHeaderAtItsDefaultWidth(): void
    {
        $fixture = $this->fixture();
        $cut = [];
        $checked = 0;
        foreach ($this->providerColumns() as $key => $column) {
            $label = Cast::toString($column['label']);
            $measured = $fixture['labels'][$label] ?? null;
            self::assertNotNull($measured, $label . ' has no measured width, so measure it in the browser and add it to the fixture.');
            $needs = $measured + $fixture['chrome'];
            $width = (int) Cast::toString($column['default_width']);
            $checked++;
            if ($width < $needs) {
                $cut[] = sprintf('%s "%s": %d px, its header needs %d px', $key, $label, $width, (int) ceil($needs));
            }
        }

        self::assertGreaterThan(150, $checked);
        self::assertSame([], $cut, "These provider columns cut their header at their default width:\n" . implode("\n", $cut));
    }

    /** The width the catalog reckons for a label is the browser's within a few pixels, and never short of it by more than its slack. */
    public function testTheReckonedLabelWidthIsTheBrowsersWithinItsSlack(): void
    {
        foreach ($this->fixture()['labels'] as $label => $measured) {
            $reckoned = HeaderLabelWidth::label((string) $label);
            self::assertEqualsWithDelta($measured, $reckoned, 3.0, (string) $label);
            self::assertGreaterThanOrEqual($measured, $reckoned + HeaderLabelWidth::SLACK, (string) $label);
        }
    }

    /** A provider column whose own width is wider than its header keeps it, and a header never makes a column narrower. */
    public function testAHeaderOnlyWidensAProviderColumn(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        self::assertSame('160px', $columns['themoviedb_title.networks']['default_width'] ?? null);
        self::assertSame('380px', $columns['themoviedb_title.title']['default_width'] ?? null);
        self::assertSame('220px', $columns['themoviedb_title.genres']['default_width'] ?? null);
    }

    /**
     * A provider column takes the next width level that holds its header with the tag it shows, and
     * keeps the catalog's width while its header is bare, so no column widens for a tag that is not
     * on screen.
     */
    public function testATagWidensAProviderColumnOnlyWhileItShows(): void
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();
        $columns = $this->providerColumns();
        $widened = 0;
        foreach ($columns as $key => $column) {
            $label = Cast::toString($column['label']);
            $bare = MediaColumnReferenceCatalog::providerAutoWidths((string) $key, $label);
            self::assertSame([Cast::toString($column['default_width']), Cast::toString($column['auto_max_width'])], [$bare['default_width'] ?? null, $bare['auto_max_width'] ?? null], (string) $key);

            $tagged = $tags[Cast::toString($column['group'])][0] . ':' . $label;
            $widths = MediaColumnReferenceCatalog::providerAutoWidths((string) $key, $tagged);
            self::assertNotNull($widths);
            self::assertSame(HeaderLabelWidth::header($tagged), $widths['header_width']);
            self::assertGreaterThanOrEqual($widths['header_width'], (int) $widths['default_width'], $tagged . ' shows whole.');
            $widened += $widths['default_width'] !== $column['default_width'] ? 1 : 0;
        }

        // A third of the columns is a floor that holds whatever a provider's tag is called, because
        // a shorter name such as TVDB leaves more headers that already fit beside their tag.
        self::assertGreaterThan(intdiv(count($columns), 3), $widened);
        self::assertNull(MediaColumnReferenceCatalog::providerAutoWidths('file.filename', 'Filename'));
        self::assertNull(MediaColumnReferenceCatalog::providerAutoWidths('no.such_column', 'Anything'));
    }

    /** @return array<string, array<string, mixed>> */
    private function providerColumns(): array
    {
        return array_filter(
            MediaColumnReferenceCatalog::columns(),
            static fn(array $column): bool => MetadataProviderColumnGroups::parse(Cast::toString($column['group'] ?? '')) !== null,
        );
    }

    /** @return array{chrome: int, labels: array<string, float>} */
    private function fixture(): array
    {
        $json = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/MediaGrid/header-label-widths.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        /** @var array{chrome: int, labels: array<string, float>} $json */
        return $json;
    }
}
