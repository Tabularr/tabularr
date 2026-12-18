<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Config\SettingsRegistry;

/**
 * One configured path inside a {@see Library}.
 *
 * It is an immutable, already-validated carrier. {@see \App\Config\Loading\ConfigNormalizer}
 * normalizes and type-checks every value before the object is built, so a consumer reads
 * typed properties directly rather than re-casting loose array data.
 */
final readonly class LibraryPath
{
    /** The name of each Title Folders option in the path dialog, which the health warning names too. */
    public const array TITLE_DEPTH_LABELS = [
        1 => 'Directly Under Path',
        2 => 'One Folder Down',
        3 => 'Two Folders Down',
        4 => 'Three Folders Down',
    ];

    /** The keys of the metadata choices, beside `episode_order`. */
    public const array METADATA_KEYS = ['metadata_source', 'provider_language', 'certification_country', 'use_original_title'];

    /** The keys of {@see toConfigArray()} that only config.json holds, because the library tables have no column for them. */
    public const array CONFIG_ONLY_KEYS = ['inotify_enabled', 'read_only', 'episode_notations', 'title_folder_exceptions', 'episode_order', 'read_nfo', ...self::METADATA_KEYS];

    /**
     * @param string $path the normalized library path, forward-slashed and with no trailing
     *        slash
     * @param string $mediaType the stored `media_type`, a {@see MediaKind} value or `unknown`,
     *        which {@see kind()} reads
     * @param int $titleDepth the directory depth of a title below the library root, at
     *        least 1. It is the path's own setting, and a title depth reader asks
     *        {@see titleFolderLayout()} instead, which applies the exceptions.
     * @param string|null $connectionId the sanitized Servarr connection key, or null when
     *        it is unlinked
     * @param bool $inotifyEnabled whether this path is watched for filesystem events
     * @param list<string> $mediaServers the sanitized media-server connection keys that
     *        serve this path. Each one supplies metadata for titles under the path and
     *        receives its scan requests. An empty list is None, and no media server touches
     *        the path.
     *
     *        It lives in config.json beside `connection_id`, because it is the same kind of
     *        fact, naming which external services own this path. The
     *        `library_path_media_servers` table is a projection of this list, as
     *        `library_paths` is a projection of the paths themselves.
     * @param string $episodeNotations which episode notations a scan of this path reads,
     *        `strict` or `extended`. Strict is `SxxExx` and the configured range pattern and
     *        nothing else, which is what every library did before this existed, so it is the
     *        default and an upgraded install reads exactly what it read yesterday. Extended
     *        adds `1x01`, `E01`, `Ep01` and ` - 01 - `, none of which names a season, so each
     *        takes one from the season folder above the file and a file without one parses to
     *        nothing.
     *
     *        It is per path rather than global because the right answer differs inside one
     *        install: a movie library never wants any of it, an anime library wants ` - 01 - `,
     *        and a library holding both `56 Days - 08 - Name.mkv` and `56 Days - 104.mkv`
     *        wants the first read and the second left alone. A wrong guess here writes an
     *        episode number nobody stated, which is worse than an empty column.
     *
     *        It is last and defaulted for the reason the media-server parameter is:
     *        `LibraryPath` is built in one place and doubled in dozens of tests, and a
     *        positional insert in the middle of that list is a silent reshuffle.
     * @param bool $readOnly whether the app may create, change, move or delete files under
     *        this path. It is config.json state beside `inotify_enabled`, because it names how
     *        the app may treat this path, and config.json is that fact's single store. An absent key is false, so an
     *        existing config keeps meaning read and write.
     *
     *        The general "Library Access" setting wins over it, so this matters only while
     *        that setting is "Read and Write".
     *        {@see \App\Library\Access\LibraryWriteAccess} is the one reader.
     *
     *        It is last and defaulted for the same reason `episodeNotations` is.
     * @param list<TitleFolderException> $titleFolderExceptions the folders directly under
     *        this path whose titles sit somewhere other than `titleDepth` says. It is
     *        config.json state beside `read_only`, and {@see TitleFolderLayout} is its one
     *        reader. It is last and defaulted for the same reason `episodeNotations` is.
     * @param string $episodeOrder the episode order a series under this path is numbered in when
     *        no person, media manager or media server names one: `aired`, `dvd` or `absolute`,
     *        or empty when the path chooses none and Aired applies.
     *        A metadata provider fetches its episodes in it. It is config.json state beside
     *        `episode_notations`, read through
     *        {@see \App\Config\Registry\LibraryRegistry::getEpisodeOrderForPath()}, and last
     *        and defaulted for the same reason `episodeNotations` is.
     * @param bool $readNfo whether a scan reads the NFO files under this path. It is config.json
     *        state beside `read_only`, off when the key is absent. {@see readsNfo()} is its one
     *        reader. It is last and defaulted for the same reason `episodeNotations` is.
     * @param string $metadataSource the {@see MetadataSource} value that goes first for titles
     *        under this path, or empty to follow Metadata Priority. It is config.json state beside
     *        `episode_order`, and {@see \App\Library\MetadataChoices\LibraryPathChoices} is the
     *        one reader of it and the two below. It is last and defaulted for the same reason
     *        `episodeNotations` is.
     * @param string $providerLanguage the language tag the metadata providers are asked in for
     *        titles under this path, or empty for the install's.
     * @param string $certificationCountry the ISO 3166-1 code of the country whose certification
     *        they give, or empty for the install's.
     * @param bool|null $useOriginalTitle whether titles under this path are the ones they were
     *        released under, or null for the install's setting.
     */
    public function __construct(
        public string  $path,
        public string  $mediaType,
        public int     $titleDepth,
        public ?string $connectionId,
        public bool    $inotifyEnabled,
        public array   $mediaServers = [],
        public string  $episodeNotations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_DEFAULT,
        public bool    $readOnly = false,
        public array   $titleFolderExceptions = [],
        public string  $episodeOrder = SettingsRegistry::LIBRARY_EPISODE_ORDER_DEFAULT,
        public bool    $readNfo = false,
        public string  $metadataSource = '',
        public string  $providerLanguage = '',
        public string  $certificationCountry = '',
        public ?bool   $useOriginalTitle = null,
    ) {}

    /** The kind of media this path holds, or null when its media type is left at `unknown`. */
    public function kind(): ?MediaKind
    {
        return MediaKind::fromPathType($this->mediaType);
    }

    /** Whether a scan reads this path's NFO files, which a path with no media type has none of. */
    public function readsNfo(): bool
    {
        return $this->readNfo && $this->kind() !== null;
    }

    /** Where this path's title folders sit, which every title depth reader asks. */
    public function titleFolderLayout(): TitleFolderLayout
    {
        return TitleFolderLayout::of($this);
    }

    /**
     * The flat snake_case representation matching a library's `paths` entry, as the copy of the
     * libraries and the connections spells it. It is the boundary where a normalized model is
     * written back to the store.
     *
     * @return array{
     *     path: string, media_type: string, title_depth: int,
     *     episode_notations: string, connection_id: string|null, inotify_enabled: bool,
     *     media_servers: list<string>, read_only: bool,
     *     title_folder_exceptions: list<array{folder: string, title_depth: int}>,
     *     episode_order: string, read_nfo: bool,
     *     metadata_source: string, provider_language: string, certification_country: string,
     *     use_original_title: bool|null
     * }
     */
    public function toConfigArray(): array
    {
        return [
            'path'              => $this->path,
            'media_type'        => $this->mediaType,
            'title_depth'       => $this->titleDepth,
            'episode_notations' => $this->episodeNotations,
            'connection_id'     => $this->connectionId,
            'inotify_enabled'   => $this->inotifyEnabled,
            'media_servers'     => $this->mediaServers,
            'read_only'         => $this->readOnly,
            'title_folder_exceptions' => array_map(
                static fn(TitleFolderException $exception): array => $exception->toConfigArray(),
                $this->titleFolderExceptions,
            ),
            'episode_order'     => $this->episodeOrder,
            'read_nfo'          => $this->readNfo,
            'metadata_source'       => $this->metadataSource,
            'provider_language'     => $this->providerLanguage,
            'certification_country' => $this->certificationCountry,
            'use_original_title'    => $this->useOriginalTitle,
        ];
    }
}
