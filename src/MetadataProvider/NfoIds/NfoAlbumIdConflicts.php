<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\TitleNormalizer;
use App\MediaInfo\Parsing\MultiValueSplitter;
use App\MediaManager\MediaManagerWinningRow;

/**
 * The MusicBrainz IDs of albums' NFO files that Lidarr, the tags of the album's own tracks, or another album
 * contradict. The merge takes none of such a file's IDs.
 *
 * Two albums whose files name one release are copies, such as a FLAC and an MP3 one, while their titles and
 * their tracks' tags agree. Where they differ, neither file's IDs count. The answer reads what the files and
 * the tags say, never what the merge made of them, so it is the same in any order of reading.
 *
 * @phpstan-type Conflict array{field: string, source: string, file: string, other: string}
 * @phpstan-type Facts array{name: string, title: string, release: list<string>, group: list<string>}
 */
class NfoAlbumIdConflicts
{
    public const string TAGS = 'tags';

    /** Another album's file names the release, and the two albums' titles differ. */
    public const string ALBUM_TITLE = 'album_title';

    /** Another album's file names the release, and the two albums' tracks name other releases. */
    public const string ALBUM_TAGS = 'album_tags';

    private const array FIELDS = ['musicbrainz_artist_id', 'musicbrainz_release_group_id'];

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The contradicted IDs of each given album that has any, by title id. The list is a chunk.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, non-empty-list<Conflict>>>
     */
    public function of(array $titleIds): Result
    {
        $in = SqlFragment::inList('n.media_title_id', $titleIds, new SqlPlaceholderAllocator('album'));
        $rows = $this->runner->fetchAll(
            /* sql-identifier: MediaManagerWinningRow builds its subquery from the expression alone */
            'SELECT n.media_title_id, n.musicbrainz_artist_id, n.musicbrainz_release_group_id,
                    s.musicbrainz_artist_id AS manager_artist_id, s.musicbrainz_release_group_id AS manager_release_group_id, s.service,
                    (SELECT m.musicbrainz_release_group_id FROM mediainfo_music_tags m WHERE m.media_file_id = (
                        SELECT MIN(mf.id) FROM media_items mi
                          CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                          CROSS JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
                         WHERE mi.media_title_id = n.media_title_id)) AS tags_release_group_id
               FROM nfo_titles n
               LEFT JOIN mediamanager_titles s ON s.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('n.media_title_id') . '
              WHERE n.is_winner = 1 AND COALESCE(n.musicbrainz_artist_id, n.musicbrainz_release_group_id) IS NOT NULL AND ' . $in->sql,
            $in->bindings,
            'nfoAlbumIdConflicts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $conflicts = [];
        foreach ($rows->getValue() as $row) {
            foreach (self::FIELDS as $field) {
                $file = strtolower(RowCast::string($row[$field] ?? null));
                $manager = strtolower(RowCast::string($row[str_replace('musicbrainz', 'manager', $field)] ?? null));
                $tags = strtolower(RowCast::string($row[str_replace('musicbrainz', 'tags', $field)] ?? null));
                $others = $manager === '' ? MultiValueSplitter::split($tags) : [$manager];
                if ($file !== '' && $others !== [] && !in_array($file, $others, true)) {
                    $conflicts[RowCast::int($row['media_title_id'] ?? null)][] = [
                        'field'  => $field,
                        'source' => $manager === '' ? self::TAGS : RowCast::string($row['service'] ?? null),
                        'file'   => $file,
                        'other'  => $others[0],
                    ];
                }
            }
        }

        $copies = $this->releaseCopies($titleIds);
        if ($copies->isFailure()) {
            return $copies;
        }
        foreach ($copies->getValue() as $titleId => $conflict) {
            $conflicts[$titleId][] = $conflict;
        }

        return Result::successWithArray($conflicts, 'NFO album IDs compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The other albums whose files name a release one of these albums' files names. A merge of these
     * takes them along, because their answers hang on each other.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function releaseSharers(array $titleIds): Result
    {
        $pairs = $this->releasePairs($titleIds);
        if ($pairs->isFailure()) {
            return $pairs;
        }
        $others = array_diff(array_unique(array_column($pairs->getValue(), 'other')), $titleIds);

        return Result::successWithArray(array_values($others), '', LogLevel::Debug);
    }

    /**
     * Each given album whose file names a release that another album's file names, where the two
     * albums differ, with the first such album.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, Conflict>>
     */
    public function releaseCopies(array $titleIds): Result
    {
        $pairs = $this->releasePairs($titleIds);
        if ($pairs->isFailure()) {
            return $pairs;
        }
        if ($pairs->getValue() === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $involved = array_values(array_unique([...array_column($pairs->getValue(), 'title'), ...array_column($pairs->getValue(), 'other')]));
        $read = $this->albumFacts($involved);
        if ($read->isFailure()) {
            return $read;
        }
        $facts = $read->getValue();
        $refused = [];
        foreach ($pairs->getValue() as ['title' => $title, 'other' => $other, 'release' => $release]) {
            $differs = isset($refused[$title]) ? null : self::differs($facts[$title] ?? null, $facts[$other] ?? null);
            if ($differs !== null) {
                $refused[$title] = ['field' => 'musicbrainz_release_id', 'source' => $differs, 'file' => $release, 'other' => $facts[$other]['name'] ?? ''];
            }
        }

        return Result::successWithArray($refused, '', LogLevel::Debug);
    }

    /**
     * Each album and another album whose winning files name one release, ordered by both.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{title: int, other: int, release: string}>>
     */
    private function releasePairs(array $titleIds): Result
    {
        $pairs = [];
        foreach (array_chunk($titleIds, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('a.media_title_id', $chunk, new SqlPlaceholderAllocator('release'));
            $rows = $this->runner->fetchAll(
                'SELECT a.media_title_id AS title, b.media_title_id AS other, a.musicbrainz_release_id AS release_id
                   FROM nfo_titles a
                   JOIN nfo_titles b ON b.musicbrainz_release_id = a.musicbrainz_release_id AND b.is_winner = 1
                                    AND b.media_title_id IS NOT NULL AND b.media_title_id <> a.media_title_id
                  WHERE a.is_winner = 1 AND a.musicbrainz_release_id IS NOT NULL AND ' . $in->sql . '
                  ORDER BY a.media_title_id, b.media_title_id',
                $in->bindings,
                'nfoReleasePairs',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $pairs[] = ['title' => RowCast::int($row['title'] ?? null), 'other' => RowCast::int($row['other'] ?? null), 'release' => RowCast::string($row['release_id'] ?? null)];
            }
        }

        return Result::successWithArray($pairs, '', LogLevel::Debug);
    }

    /**
     * What tells albums apart: the title its tracks' tags give, else its file's, else its own, and the
     * release and release group the tags name. The tags are those of its lowest file, as the merge reads.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, Facts>>
     */
    private function albumFacts(array $titleIds): Result
    {
        $facts = [];
        foreach (array_chunk($titleIds, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('n.media_title_id', $chunk, new SqlPlaceholderAllocator('facts'));
            $rows = $this->runner->fetchAll(
                'SELECT n.media_title_id, n.title AS file_title, mt.title, m.album, m.musicbrainz_release_id, m.musicbrainz_release_group_id
                   FROM nfo_titles n
                   JOIN media_titles mt ON mt.id = n.media_title_id
                   LEFT JOIN mediainfo_music_tags m ON m.media_file_id = (
                        SELECT MIN(mf.id) FROM media_items mi
                          CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                          CROSS JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
                         WHERE mi.media_title_id = n.media_title_id)
                  WHERE n.is_winner = 1 AND ' . $in->sql,
                $in->bindings,
                'nfoAlbumFacts',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $own = RowCast::string($row['title'] ?? null);
                $named = RowCast::string($row['album'] ?? null);
                $named = $named !== '' ? $named : RowCast::string($row['file_title'] ?? null);
                $facts[RowCast::int($row['media_title_id'] ?? null)] = [
                    'name'    => $own !== '' ? $own : $named,
                    'title'   => TitleNormalizer::normalize($named !== '' ? $named : $own),
                    'release' => MultiValueSplitter::split(strtolower(RowCast::string($row['musicbrainz_release_id'] ?? null))),
                    'group'   => MultiValueSplitter::split(strtolower(RowCast::string($row['musicbrainz_release_group_id'] ?? null))),
                ];
            }
        }

        return Result::successWithArray($facts, '', LogLevel::Debug);
    }

    /**
     * How two albums differ, or null where nothing tells them apart. What one of them does not say tells nothing.
     *
     * @param Facts|null $one
     * @param Facts|null $other
     */
    private static function differs(?array $one, ?array $other): ?string
    {
        if ($one === null || $other === null) {
            return null;
        }
        if ($one['title'] !== '' && $other['title'] !== '' && $one['title'] !== $other['title']) {
            return self::ALBUM_TITLE;
        }
        foreach (['release', 'group'] as $kind) {
            if ($one[$kind] !== [] && $other[$kind] !== [] && array_intersect($one[$kind], $other[$kind]) === []) {
                return self::ALBUM_TAGS;
            }
        }

        return null;
    }
}
