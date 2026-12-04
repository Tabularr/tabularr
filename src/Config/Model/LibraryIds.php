<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Config\Loading\ConfigNormalizer;

/**
 * The id a new library takes in config.json, which both library dialogs make from the name the
 * person typed, so nobody has to choose one. The id of a deleted library is free again, and a
 * library that takes it brings back the deleted library's database row with its history.
 */
final class LibraryIds
{
    private function __construct() {}

    /**
     * The id `$name` gives, with "-2", "-3", and so on added while a library or work folder has
     * it. A name with no letter or digit gives "library".
     *
     * @param list<string> $taken the ids of the libraries and work folders there are
     */
    public static function fromName(string $name, array $taken): string
    {
        $base = ConfigNormalizer::sanitizeKey($name);
        $base = $base === '' ? 'library' : $base;
        $id = $base;
        for ($number = 2; in_array($id, $taken, true); $number++) {
            $id = $base . '-' . $number;
        }

        return $id;
    }
}
