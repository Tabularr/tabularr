<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

/**
 * The tables that hold the Detailed rows of a TMDB or TheTVDB title: its releases, trailers,
 * awards, the works it is based on, and its links. See docs/METADATA_PROVIDERS.md "Detailed rows".
 *
 * Each row hangs off the `metadataprovider_titles` row whose answer gave it, by
 * `provider_title_id` with `ON DELETE CASCADE`, so every path that deletes a provider row, a
 * refused match, a purge, an expiry, or a removed connection, takes its Detailed rows with it.
 * A list is keyed by the provider row and the item's place in the answer and stored without
 * a rowid, so a title's items sit together on disk and the key is the only index.
 *
 * A title's other names stay in `media_title_names`, which every connection writes, and a
 * Detailed connection fills the two columns {@see TITLE_NAME_COLUMNS} adds. Its Creator,
 * Showrunner, Executive Producer, and Host credits stay in `media_title_people`.
 */
final class ProviderDetailSchema
{
    /**
     * The columns a Detailed connection fills on its other names: the countries TMDB uses a name
     * in, and the name's type in the provider's words.
     *
     * @var array<string, string>
     */
    public const array TITLE_NAME_COLUMNS = [
        'country'   => 'TEXT',
        'name_kind' => 'TEXT',
    ];

    /**
     * The Detailed tables, the order a reader lists them in.
     *
     * @var list<string>
     */
    public const array TABLES = [
        'metadataprovider_releases',
        'metadataprovider_trailers',
        'metadataprovider_awards',
        'metadataprovider_inspirations',
        'metadataprovider_links',
    ];

    /** The key every Detailed table starts with, which ties a row to its provider row. */
    private const string PROVIDER_TITLE = 'provider_title_id INTEGER NOT NULL REFERENCES metadataprovider_titles(id) ON DELETE CASCADE';

    /** @return list<string> */
    public static function ddl(): array
    {
        $title = self::PROVIDER_TITLE;

        return [
            // `release_kind` is TMDB's own number, which App\MetadataProvider\Details\ReleaseType names.
            "CREATE TABLE IF NOT EXISTS metadataprovider_releases (
                {$title},
                position INTEGER NOT NULL,
                country TEXT NOT NULL,
                release_date TEXT NOT NULL,
                release_kind INTEGER,
                note TEXT,
                certification TEXT,
                PRIMARY KEY (provider_title_id, position)
            ) WITHOUT ROWID",
            "CREATE TABLE IF NOT EXISTS metadataprovider_trailers (
                {$title},
                position INTEGER NOT NULL,
                name TEXT,
                url TEXT NOT NULL,
                language TEXT,
                PRIMARY KEY (provider_title_id, position)
            ) WITHOUT ROWID",
            "CREATE TABLE IF NOT EXISTS metadataprovider_awards (
                {$title},
                position INTEGER NOT NULL,
                name TEXT NOT NULL,
                category TEXT,
                year INTEGER,
                won INTEGER NOT NULL CHECK (won IN (0, 1)),
                PRIMARY KEY (provider_title_id, position)
            ) WITHOUT ROWID",
            "CREATE TABLE IF NOT EXISTS metadataprovider_inspirations (
                {$title},
                position INTEGER NOT NULL,
                kind TEXT NOT NULL,
                url TEXT,
                PRIMARY KEY (provider_title_id, position)
            ) WITHOUT ROWID",
            // One row a title, one column a site, named as App\MetadataProvider\Details\LinkSite names them.
            "CREATE TABLE IF NOT EXISTS metadataprovider_links (
                {$title} PRIMARY KEY,
                official_site TEXT,
                facebook TEXT,
                instagram TEXT,
                twitter TEXT,
                youtube TEXT,
                reddit TEXT,
                tiktok TEXT
            ) WITHOUT ROWID",
        ];
    }
}
