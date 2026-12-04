<?php

declare(strict_types=1);

namespace App\Domain;

final class Queries
{
    public function sql(string $alias): string
    {
        // Flagged: a kind compared with =, a kind list, a library type and a media type.
        $titles = "SELECT id FROM media_titles WHERE kind = 'album'";
        $list = "SELECT id FROM media_titles mt WHERE mt.kind IN ('series', 'album', 'title')";
        $server = "SELECT id FROM mediaserver_titles WHERE {$alias}.library_type = 'movie'";
        $paths = 'SELECT id FROM library_paths WHERE media_type = \'music\'';

        // Not flagged: a bound value, another column ending in kind, a value later in the
        // statement, and a value that is not a spelling.
        $bound = 'SELECT id FROM media_titles WHERE kind = :kind';
        $source = "SELECT id FROM title_tags WHERE source_kind = 'album'";
        $later = "SELECT id FROM media_items WHERE kind = 'title' AND label = 'movie'";
        $unknown = "SELECT id FROM library_paths WHERE media_type = 'unknown'";

        return $titles . $list . $server . $paths . $bound . $source . $later . $unknown;
    }
}
