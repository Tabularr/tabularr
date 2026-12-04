<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaInfo\Parsing\MultiValueSplitter;
use App\Nfo\Scan\NfoReadingPaths;

/**
 * Reads what the NFO files of an album's artists say, while the folder of each reads NFO files.
 *
 * The artists are the ones the album itself is credited to, never every performer of its tracks. An
 * album no tag credits has the one artist of each name its title shows. Various Artists is nobody.
 */
class AlbumArtistTextRepository
{
    private const string VARIOUS_ARTISTS = 'various artists';

    /** MusicBrainz's own ID of Various Artists, which every language writes otherwise. */
    private const string VARIOUS_ARTISTS_ID = '89ad4ac3-39f7-470e-963a-56509c546377';

    private const string SELECT = 'SELECT p.id AS person_id, p.name AS person_name, p.musicbrainz_artist_id AS person_artist_id, f.file_path,
            n.genres_json, n.styles_json, n.born_on, n.formed_on, n.died_on, n.disbanded_on,
            (SELECT value FROM shared_strings WHERE id = n.summary_id) AS biography';

    private const string FILES = 'JOIN nfo_people n ON n.person_id = p.id AND n.is_winner = 1
            JOIN nfo_files f ON f.id = n.nfo_file_id AND f.deleted_at IS NULL';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LibraryRegistry $libraries,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** @return Result<AlbumArtistTexts> Empty for a title that is no album. */
    public function ofTitle(int $mediaTitleId): Result
    {
        $paths = new NfoReadingPaths($this->libraries->getLibraries());
        $album = !$paths->any() ? Result::successWithArray([], '', LogLevel::Debug) : $this->runner->fetchOne(
            "SELECT mt.artist, mt.musicbrainz_artist_id,
                    (SELECT COUNT(*) FROM media_title_people c WHERE c.media_title_id = mt.id AND c.role_kind = 'performer') AS credits,
                    (SELECT mm.album_performer FROM media_items mi
                       CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                       CROSS JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
                      WHERE mi.media_title_id = mt.id ORDER BY mf.id LIMIT 1) AS album_performer
               FROM media_titles mt WHERE mt.id = :id AND mt.kind = :kind",
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'albumArtists',
            LogCategory::forClass(self::class),
        );
        if ($album->isFailure()) {
            return $album;
        }
        $row = $album->getValue();
        $credits = RowCast::int($row['credits'] ?? null);
        $shown = trim(RowCast::string($row['artist'] ?? null));
        $shown = $shown === '' ? trim(RowCast::string($row['album_performer'] ?? null)) : $shown;
        if ($row === null || $row === [] || ($shown === '' && $credits === 0)) {
            return Result::successWithObject(new AlbumArtistTexts(), 'No album\'s artists.', LogLevel::Debug);
        }
        // A name may hold the separator itself, so the whole text is a name too.
        $names = array_values(array_unique(array_map(mb_strtolower(...), [$shown, ...MultiValueSplitter::split($shown)])));
        $found = $credits > 0 ? $this->credited($mediaTitleId) : $this->named($names);
        if ($found->isFailure()) {
            return $found;
        }
        $artistId = strtolower(RowCast::string($row['musicbrainz_artist_id'] ?? null));

        return Result::successWithObject(
            self::texts(array_values(array_filter($found->getValue(), static fn(array $person): bool => $paths->reads(RowCast::string($person['file_path'] ?? null)))), $names, $artistId, $credits > 1 || count($names) > 1),
            'Album artists\' NFO files read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<array<string, mixed>> $people
     * @param list<string> $names the names the album's title shows, in lower case
     */
    private static function texts(array $people, array $names, string $artistId, bool $several): AlbumArtistTexts
    {
        $artist = null;
        $place = PHP_INT_MAX;
        $texts = [];
        foreach ($people as $index => $person) {
            $name = mb_strtolower(RowCast::string($person['person_name'] ?? null));
            $personId = strtolower(RowCast::string($person['person_artist_id'] ?? null));
            $text = ArtistText::fromRow($person);
            if ($name === self::VARIOUS_ARTISTS || $personId === self::VARIOUS_ARTISTS_ID || !$text->saysAnything()) {
                continue;
            }
            $texts[$index] = $text;
            $named = array_search($name, $names, true);
            $named = $named === false && $personId !== '' && $personId === $artistId ? 0 : $named;
            if ($named !== false && $named < $place) {
                $place = $named;
                $artist = $index;
            }
        }
        $others = array_values(array_filter($texts, static fn(int $index): bool => $index !== $artist, ARRAY_FILTER_USE_KEY));

        return new AlbumArtistTexts($artist === null ? null : $texts[$artist], $others, $several);
    }

    /** @return Result<list<array<string, mixed>>> */
    private function credited(int $mediaTitleId): Result
    {
        return $this->runner->fetchAll(
            /* sql-identifier: constants of this class */
            self::SELECT . " FROM media_title_people c JOIN people p ON p.id = c.person_id " . self::FILES . "
              WHERE c.media_title_id = :id AND c.role_kind = 'performer' ORDER BY c.sort_order, c.id",
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'creditedArtistTexts',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The people of the names whose file speaks, each alone of its name.
     *
     * @param list<string> $names
     * @return Result<list<array<string, mixed>>>
     */
    private function named(array $names): Result
    {
        $in = SqlFragment::inList('p.name COLLATE NOCASE', $names, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: constants of this class, and a fragment whose column is a literal */
            self::SELECT . ' FROM people p ' . self::FILES . ' WHERE ' . $in->sql . ' ORDER BY p.id',
            $in->bindings,
            'namedArtistTexts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $of = static fn(array $row): string => mb_strtolower(RowCast::string($row['person_name'] ?? null));
        $counts = array_count_values(array_map($of, $rows->getValue()));

        return Result::successWithArray(array_values(array_filter($rows->getValue(), static fn(array $row): bool => $counts[$of($row)] === 1)), '', LogLevel::Debug);
    }
}
