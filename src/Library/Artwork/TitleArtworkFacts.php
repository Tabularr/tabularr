<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\Model\MetadataSource;
use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use App\MediaServer\MediaServerService;

/**
 * What every source of a title holds for its artwork, read by {@see TitleArtworkFactsReader}, and
 * the one rule of which source a page's image of the title comes from. See
 * docs/METADATA_PROVIDERS.md "Provider artwork and credits".
 *
 * The artwork route's walk asks the same rows, so the address a page shows and the image the route
 * serves are chosen from the same facts, and the origin that names a cached image is the same one.
 */
final readonly class TitleArtworkFacts
{
    /** The provider row column that holds each kind's path. */
    public const array PROVIDER_PATH_COLUMNS = ['poster' => 'poster_path', 'fanart' => 'backdrop_path', 'banner' => 'banner_path'];

    /**
     * @param array{servarr_title_id: int, servarr_artist_id: int|null, connection_id: int, artwork_flags: int|null}|null $mediaManager The winning media manager row in use.
     * @param array<string, array{remote_id: string, artist_remote_id: string|null, connection_id: int, artwork_flags: int|null, remote_updated_at: string|null}> $mediaServers The winning row in use on each media server, by its type.
     * @param list<array{connection_id: int, config_key: string, type: string, poster_path: string, backdrop_path: string, banner_path: string}> $providers The provider rows of usable connections, in the title's order.
     * @param list<string> $walk The sources the artwork route asks, in the title's order.
     * @param array{path: string, embedded: bool, stamp: string}|null $folderCover An album's own cover art, see {@see ArtworkSourceRepository::folderCoversOf()}. It is null until {@see TitleArtworkFactsReader} is asked to look it up.
     */
    public function __construct(
        public ?array $mediaManager,
        public array $mediaServers,
        public array $providers,
        public array $walk,
        public ?array $folderCover = null,
    ) {}

    /**
     * The same facts with the album's own cover art, null for a title that has none.
     *
     * @param array{path: string, embedded: bool, stamp: string}|null $folderCover
     */
    public function withFolderCover(?array $folderCover): self
    {
        return new self($this->mediaManager, $this->mediaServers, $this->providers, $this->walk, $folderCover);
    }

    /**
     * Where a page's image of one kind comes from. A media manager or media server that may hold the
     * kind gives it, because Plex's, Sonarr's or Radarr's image is never replaced by a provider's.
     * A kind every one of them proves absent comes from a usable metadata provider that holds it, then
     * an album's poster from its own folder's cover art, and otherwise nothing gives it.
     */
    public function from(ArtworkKind $kind): ArtworkFrom
    {
        return match (true) {
            $this->sourcesMayHold($kind)        => ArtworkFrom::Sources,
            $this->providerHolds($kind)         => ArtworkFrom::Provider,
            $this->folderHolds($kind)           => ArtworkFrom::Folder,
            default                             => ArtworkFrom::Nothing,
        };
    }

    /**
     * Whether the album's own folder holds cover art for the kind, which only an album's poster can
     * be. A movie and a series never read their folder's images.
     */
    public function folderHolds(ArtworkKind $kind): bool
    {
        return $kind === ArtworkKind::Poster && $this->folderCover !== null;
    }

    /**
     * What the album's cover from its own folder would come from now: the file and its stamp, so a
     * changed or another cover is read again. '' for a title with none.
     */
    public function folderOrigin(): string
    {
        return $this->folderCover === null ? '' : self::digest([$this->folderCover['path'], $this->folderCover['stamp']]);
    }

    /**
     * Whether a media manager or media server the walk asks may hold the kind, which is false
     * when none holds the title, and when each that holds it proves the kind absent.
     */
    public function sourcesMayHold(ArtworkKind $kind): bool
    {
        return $this->firstSourceConnection($kind) !== null;
    }

    /**
     * The connection the artwork route asks first for an image of one kind from this source, or null
     * for an album's own folder and for no source.
     */
    public function connectionAskedFirst(ArtworkKind $kind, ArtworkFrom $from): ?int
    {
        if ($from === ArtworkFrom::Provider) {
            foreach ($this->providerRows($kind) as $row) {
                if ($row['path'] !== '') {
                    return $row['connection_id'];
                }
            }
        }

        return $from === ArtworkFrom::Sources ? $this->firstSourceConnection($kind) : null;
    }

    /** The connection of the first media manager or media server in the walk that may hold the kind. */
    private function firstSourceConnection(ArtworkKind $kind): ?int
    {
        foreach ($this->walk as $source) {
            if ($source === MetadataSource::SERVARR) {
                if ($this->mediaManager !== null && ArtworkFlags::mediaManagerMayHold($kind, $this->mediaManager['artwork_flags'], $this->mediaManager['servarr_artist_id'] !== null)) {
                    return $this->mediaManager['connection_id'];
                }
                continue;
            }
            $row = $this->mediaServers[MediaServerService::tryFrom($source)->value ?? ''] ?? null;
            if ($row !== null && ArtworkFlags::mediaServerMayHold($kind, $row['artwork_flags'])) {
                return $row['connection_id'];
            }
        }

        return null;
    }

    /** Whether a usable metadata provider holds the kind. */
    public function providerHolds(ArtworkKind $kind): bool
    {
        foreach ($this->providerRows($kind) as $row) {
            if ($row['path'] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Each usable provider's path of the kind in the title's order, '' where it holds none.
     *
     * @return list<array{connection_id: int, path: string}>
     */
    public function providerRows(ArtworkKind $kind): array
    {
        $column = self::PROVIDER_PATH_COLUMNS[$kind->value] ?? null;

        return array_map(
            static fn(array $row): array => ['connection_id' => $row['connection_id'], 'path' => $column === null ? '' : $row[$column]],
            $this->providers,
        );
    }

    /**
     * What the title's image would come from now: its sources in the walk's order, each named by its
     * connection and its remote id, with the date a media server last changed the item where it
     * gives one. A cached image of another origin is asked about again, so a new match, another
     * source order, or a poster changed in Plex or Emby shows at once.
     */
    public function origin(): string
    {
        $parts = [];
        $dates = [];
        foreach ($this->walk as $source) {
            if ($source === MetadataSource::SERVARR) {
                $row = $this->mediaManager;
                $parts[] = $row === null ? '' : $row['connection_id'] . ':' . $row['servarr_title_id'] . ':' . $row['servarr_artist_id'];
                continue;
            }
            $row = $this->mediaServers[MediaServerService::tryFrom($source)->value ?? ''] ?? null;
            $parts[] = $row === null ? '' : $row['connection_id'] . ':' . $row['remote_id'] . ':' . $row['artist_remote_id'];
            $dates[] = $row === null ? '' : (string) $row['remote_updated_at'];
        }
        $identity = self::digest($parts);

        return $identity === '' ? '' : $identity . '.' . self::digest($dates);
    }

    /** What the title's image of one kind from its metadata providers would come from now. */
    public function providerOrigin(ArtworkKind $kind): string
    {
        return self::rowsDigest($this->providerRows($kind));
    }

    /**
     * The short name of provider rows, for the origin of a provider's title, season or episode image.
     *
     * @param list<array{connection_id: int, path: string}> $rows
     */
    public static function rowsDigest(array $rows): string
    {
        return self::digest(array_map(static fn(array $row): string => $row['connection_id'] . ':' . $row['path'], $rows));
    }

    /**
     * One short name for the parts, '' when every part is empty, as for a title no source holds.
     *
     * @param list<string> $parts
     */
    private static function digest(array $parts): string
    {
        return implode('', $parts) === '' ? '' : substr(sha1(implode("\n", $parts)), 0, 16);
    }
}
