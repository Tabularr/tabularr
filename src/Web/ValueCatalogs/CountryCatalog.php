<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Utils\CountryNames;

/** The countries a country picker lists. */
final class CountryCatalog
{
    /**
     * Every country, sorted by name.
     *
     * @return list<CatalogEntry>
     */
    public function entries(): array
    {
        $entries = [];
        foreach (CountryNames::all() as $code => $name) {
            $entries[] = new CatalogEntry($code, $name);
        }
        usort($entries, static fn(CatalogEntry $a, CatalogEntry $b): int => strcmp(self::sortKey($a->label), self::sortKey($b->label)));

        return $entries;
    }

    /** The English name of an alpha-2 code in either case, or null for a code the table does not hold. */
    public function name(string $code): ?string
    {
        return CountryNames::name($code);
    }

    /** A name with its accents folded, so Åland Islands sorts among the A names. */
    private static function sortKey(string $name): string
    {
        return strtolower(strtr($name, ['Å' => 'A', 'ç' => 'c', 'é' => 'e', 'ô' => 'o', 'ã' => 'a', 'í' => 'i', 'ü' => 'u', 'Ü' => 'U', 'Ô' => 'O', 'Ç' => 'C', 'É' => 'E']));
    }
}
