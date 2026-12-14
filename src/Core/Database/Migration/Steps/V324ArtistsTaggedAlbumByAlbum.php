<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v323 to v324: `tag_mapping_split_artists` remembers, for each Lidarr link, the artists whose
 * albums carry the tag one by one, in a media server or from a person or a rule here, so Lidarr's
 * pull no longer gives that artist's tag to every album of the artist, and `mediamanager_titles`
 * gains an index on the connection and the artist, which finds the albums of one artist. See
 * docs/TITLE_TAG_SYNC.md "Lidarr and the albums of an artist".
 *
 * The table starts empty, and the next pull of each Lidarr link fills it, so no row a person
 * made changes. Album tags reached no release before this step, so no install holds a tag that
 * Lidarr spread to the albums of an artist. A second run finds the table and the index and adds
 * nothing.
 */
final class V324ArtistsTaggedAlbumByAlbum implements MigrationStep
{
    public function targetVersion(): int
    {
        return 324;
    }

    public function describe(): string
    {
        return 'Remembering the artists whose albums carry a tag one by one';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([
            'tag_mapping_split_artists' => CurrentSchema::SPLIT_ARTISTS_DDL,
            'idx_mediamanager_titles_artist' => CurrentSchema::MEDIAMANAGER_TITLES_ARTIST_INDEX,
        ] as $name => $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create ' . LogText::name($name) . ': ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The artists whose albums carry a tag one by one can be remembered.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
