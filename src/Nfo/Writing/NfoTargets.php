<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\Library\Identity\MediaItemKind;
use App\Library\Scanner\AbsoluteEpisodeName;
use App\Library\TitleNames\AlbumTagName;
use App\Nfo\Scan\NfoRole;

/**
 * Finds the NFO files a video and a series folder may have, and what they are of.
 *
 * A video's number is the library's, which is the file's own, because Plex reads no NFO file whose
 * numbers are others than the file's name says. A video named in absolute numbers holds Sonarr's
 * episodes of those numbers, and its file says season 1 and the absolute number, as its name does.
 */
class NfoTargets
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly NfoDisk $disk,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** The series file of a title folder. */
    public static function seriesFile(string $titlePath): string
    {
        return rtrim($titlePath, '/') . '/tvshow.nfo';
    }

    /**
     * The series file of a folder, or null where the folder is no series'.
     *
     * @return Result<NfoTarget|null>
     */
    public function series(string $titlePath): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT id, kind FROM media_titles WHERE title_path = :path',
            [':path' => [$titlePath, SQLITE3_TEXT]],
            'nfoSeriesAt',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $isSeries = MediaKind::fromTitleKind(RowCast::nullableString($row->getValue()['kind'] ?? null)) === MediaKind::Series;

        return self::found($isSeries ? new NfoTarget(self::seriesFile($titlePath), NfoRole::Series, RowCast::int($row->getValue()['id'] ?? null), $titlePath) : null);
    }

    /** The album file of a title folder. */
    public static function albumFile(string $titlePath): string
    {
        return rtrim($titlePath, '/') . '/album.nfo';
    }

    /**
     * The album file of a folder, or null where the folder is no album's or its tracks are of several
     * albums, which `$refusal` tells. Tracks of one release group are one album whatever their names
     * say, as discs of a set are, and tracks without one are one album where their names agree once a
     * disc's number is left off.
     *
     * @return Result<NfoTarget|null>
     */
    public function album(string $titlePath, ?NfoVideoRefusal &$refusal = null): Result
    {
        $refusal = NfoVideoRefusal::NotCovered;
        $row = $this->runner->fetchOne(
            'SELECT id, kind FROM media_titles WHERE title_path = :path',
            [':path' => [$titlePath, SQLITE3_TEXT]],
            'nfoAlbumAt',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        if (MediaKind::fromTitleKind(RowCast::nullableString($row->getValue()['kind'] ?? null)) !== MediaKind::Music) {
            return self::found(null);
        }
        $titleId = RowCast::int($row->getValue()['id'] ?? null);
        $tags = $this->runner->fetchAll(
            'SELECT mm.album, mm.musicbrainz_release_group_id
               FROM media_items mi
               CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               CROSS JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
              WHERE mi.media_title_id = :title',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'nfoAlbumTags',
            LogCategory::forClass(self::class),
        );
        if ($tags->isFailure()) {
            return $tags;
        }
        if (self::severalAlbums($tags->getValue())) {
            $refusal = NfoVideoRefusal::SeveralAlbums;

            return self::found(null);
        }

        return self::found(new NfoTarget(self::albumFile($titlePath), NfoRole::Album, $titleId, $titlePath));
    }

    /**
     * Whether the tags of a folder's tracks name more than one album.
     *
     * @param list<array<string, mixed>> $tags
     */
    public static function severalAlbums(array $tags): bool
    {
        $groups = [];
        $names = [];
        $ungrouped = false;
        foreach ($tags as $tag) {
            $group = strtolower(trim(RowCast::string($tag['musicbrainz_release_group_id'] ?? null)));
            $groups[$group] = $group !== '';
            $ungrouped = $ungrouped || $group === '';
            $name = self::albumName(RowCast::string($tag['album'] ?? null));
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        $named = array_filter($groups);

        return count($named) > 1 || (($named === [] || $ungrouped) && count($names) > 1);
    }

    /** An album's name as a search folds it, without a disc's number at its end. */
    private static function albumName(string $album): string
    {
        return TitleNormalizer::normalize(self::withoutDisc($album));
    }

    /** An album's name without the disc's number a track's tag puts at its end, as `Tides (Disc 1)` has. */
    public static function withoutDisc(string $album): string
    {
        return AlbumTagName::withoutDisc($album);
    }

    /**
     * The NFO files of a video. None means the video has no title, is an extra, or holds no episode
     * number, which `$refusal` tells.
     *
     * @param bool $movieNfo Whether a movie with a folder of its own gets `movie.nfo`.
     * @return Result<list<NfoTarget>>
     */
    public function ofVideo(string $path, bool $movieNfo, ?NfoVideoRefusal &$refusal = null): Result
    {
        $refusal = NfoVideoRefusal::NotCovered;
        $row = $this->runner->fetchOne(
            'SELECT mi.id AS item_id, mi.kind AS item_kind, mt.id AS title_id, mt.kind AS title_kind, mt.title_path
               FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.file_path = :path AND mf.deleted_at IS NULL',
            [':path' => [$path, SQLITE3_TEXT]],
            'nfoVideoAt',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $video = $row->getValue();
        $kind = MediaKind::fromTitleKind(RowCast::nullableString($video['title_kind'] ?? null));
        $titleId = RowCast::int($video['title_id'] ?? null);
        $titlePath = RowCast::string($video['title_path'] ?? null);
        $itemKind = RowCast::string($video['item_kind'] ?? null);
        if ($kind === MediaKind::Movie && $itemKind === MediaItemKind::MEDIA && NfoRole::besideVideo(NfoRole::pathNamedAfter($path), $titlePath, $path, $kind) !== null) {
            return $this->movie($path, $titleId, $titlePath, $movieNfo);
        }
        if ($kind !== MediaKind::Series) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $refusal = NfoVideoRefusal::NoNumbers;
        $entries = $this->entries(RowCast::int($video['item_id'] ?? null), $path);
        if ($entries->isFailure()) {
            return $entries;
        }

        return Result::successWithArray(
            $entries->getValue() === [] ? [] : [new NfoTarget(NfoRole::pathNamedAfter($path), NfoRole::Episode, $titleId, $titlePath, $entries->getValue())],
            '',
            LogLevel::Debug,
        );
    }

    /**
     * A movie's file under the name the run writes, and under the other one where Tabularr wrote it
     * before, because a player that finds both reads one of them.
     *
     * @return Result<list<NfoTarget>>
     */
    private function movie(string $path, int $titleId, string $titlePath, bool $movieNfo): Result
    {
        $named = NfoRole::pathNamedAfter($path);
        $inFolder = $path === $titlePath ? '' : rtrim($titlePath, '/') . '/movie.nfo';
        $chosen = $movieNfo && $inFolder !== '' ? $inFolder : $named;
        $other = $chosen === $named ? $inFolder : $named;
        $targets = [new NfoTarget($chosen, NfoRole::Movie, $titleId, $titlePath)];
        if ($other !== '' && $other !== $chosen) {
            $found = $this->disk->read($other);
            if ($found->isSuccess() && $found->getValue()->byTabularr()) {
                $targets[] = new NfoTarget($other, NfoRole::Movie, $titleId, $titlePath);
            }
        }

        return Result::successWithArray($targets, '', LogLevel::Debug);
    }

    /**
     * The video's episodes with the numbers its name gives them, which a name in absolute numbers gives as
     * season 1 and the absolute number, see {@see AbsoluteEpisodeName::shownAs()}.
     *
     * @return Result<list<array{id: int, season: int, episode: int}>>
     */
    private function entries(int $itemId, string $path): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT me.id, mv.number AS season, me.number AS episode, me.absolute_number
               FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mei.media_item_id = :item ORDER BY mei.position',
            [':item' => [$itemId, SQLITE3_INTEGER]],
            'nfoVideoEpisodes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $entries = [];
        foreach ($rows->getValue() as $row) {
            $season = RowCast::nullableInt($row['season'] ?? null);
            if ($season === null) {
                return Result::successWithArray([], '', LogLevel::Debug);
            }
            $entries[] = ['id' => RowCast::int($row['id'] ?? null), 'season' => $season, 'episode' => RowCast::int($row['episode'] ?? null), 'absolute' => RowCast::nullableInt($row['absolute_number'] ?? null)];
        }

        return Result::successWithArray(array_map(
            static fn(array $entry): array => ['id' => $entry['id'], 'season' => $entry['season'], 'episode' => $entry['episode']],
            AbsoluteEpisodeName::shownAs($path, $entries),
        ), '', LogLevel::Debug);
    }

    /** @return Result<NfoTarget|null> */
    private static function found(?NfoTarget $target): Result
    {
        return Result::successWithNullableObject($target, NfoTarget::class, '', LogLevel::Debug);
    }
}
