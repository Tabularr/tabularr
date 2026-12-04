<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A column template pins the Filename column, which already names the title, so a Title column
 * beside it only repeats the name and is left out. Metadata Compare and Tabularr Metadata Provider
 * keep it, because the first sets Tabularr's title beside the other sources' titles and the second
 * shows what Tabularr sends to a media server.
 */
final class ColumnTemplatesLeaveTitleTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    /** The templates whose point is the title itself. */
    private const array KEEP_TITLE = ['metadata-compare.json', 'plex-metadata-provider.json'];

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        foreach (glob(self::DIR . '*.json') ?: [] as $path) {
            yield basename($path) => [basename($path)];
        }
    }

    /** @return list<string> */
    private static function keys(string $file): array
    {
        $template = json_decode((string) file_get_contents(self::DIR . $file), true);
        self::assertIsArray($template, $file);
        $columns = $template['config'] ?? null;
        self::assertIsArray($columns, $file);

        return array_values(array_map(static fn(mixed $column): string => is_array($column) && is_string($column['key'] ?? null) ? $column['key'] : '', $columns));
    }

    #[DataProvider('templates')]
    public function testATemplateThatPinsTheFilenameLeavesOutTheTitleUnlessTheTitleIsItsPoint(string $file): void
    {
        $keys = self::keys($file);
        self::assertSame('file.filename', $keys[0] ?? null, $file . ' starts with the Filename column');

        self::assertSame(in_array($file, self::KEEP_TITLE, true), in_array('title.title', $keys, true), $file);
    }

    public function testEveryTemplateThatKeepsTheTitleIsShipped(): void
    {
        foreach (self::KEEP_TITLE as $file) {
            self::assertFileExists(self::DIR . $file);
        }
    }
}
