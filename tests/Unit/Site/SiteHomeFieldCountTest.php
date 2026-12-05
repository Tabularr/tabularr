<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\TestCase;

/**
 * Holds the number of fields the home page names under "Columns from every source" to the column
 * catalog, so the page never claims more fields than the column picker offers, and never falls 100
 * or more behind it.
 *
 * A field counts once however many media servers offer it. The catalog lists each Jellyfin and
 * Emby field beside the Plex field of the same name, so those two count as repeats of Plex.
 */
final class SiteHomeFieldCountTest extends TestCase
{
    private const string HOME = __DIR__ . '/../../../site/templates/home.php';

    /** The media servers whose fields repeat Plex's, by the prefix of their column keys. */
    private const array REPEATS_OF_PLEX = ['jellyfin_', 'emby_'];

    /** How far the page's number may fall behind the catalog before it has to be raised. */
    private const int MOST_BEHIND = 100;

    public function testTheHomePageNamesAsManyFieldsAsTheCatalogHas(): void
    {
        $text = (string) file_get_contents(self::HOME);
        $found = preg_match('/Pick from more than ([\d,]+) distinct fields/', $text, $match);
        if ($found !== 1 || !isset($match[1])) {
            self::fail('The home page names no number of fields.');
        }
        $named  = (int) str_replace(',', '', $match[1]);
        $fields = self::differentFields();

        self::assertLessThanOrEqual($fields, $named, "The home page names more than {$named} fields, and the catalog has {$fields}.");
        self::assertLessThan(self::MOST_BEHIND, $fields - $named, "The catalog has {$fields} fields, so the home page's {$named} is too low.");
    }

    /** The catalog's columns, with each Jellyfin and Emby field counted once as the Plex field it repeats. */
    private static function differentFields(): int
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $keys = [];
        foreach (array_keys(MediaTableMetadata::columns()) as $key) {
            foreach (self::REPEATS_OF_PLEX as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    $key = 'plex_' . substr($key, strlen($prefix));
                }
            }
            $keys[$key] = true;
        }

        return count($keys);
    }
}
