<?php

declare(strict_types=1);

namespace App\Library\Extensions;

/**
 * Maps a file extension to a category and a friendly name.
 *
 * The class is a static utility with no dependencies. The categories are video, audio,
 * image, subtitle, text, torrent, disc, playlist and other. Video, audio, image and
 * subtitle are the panel categories, shown as chips in the library-stats-panel header.
 *
 * The families stay in step with the color groupings in
 * SettingsRegistry::FILE_ICON_DEFAULT_MAP.
 */
class FileTypeService
{
    // Category slugs
    public const string CATEGORY_VIDEO = 'video';
    public const string CATEGORY_AUDIO = 'audio';
    public const string CATEGORY_IMAGE = 'image';
    public const string CATEGORY_SUBTITLE = 'subtitle';
    public const string CATEGORY_TEXT = 'text';
    public const string CATEGORY_TORRENT = 'torrent';
    public const string CATEGORY_DISC = 'disc';
    public const string CATEGORY_PLAYLIST = 'playlist';
    public const string CATEGORY_OTHER = 'other';

    /** Categories rendered as chips in the library-stats-panel, in display order. */
    public const array PANEL_CATEGORIES = [
        self::CATEGORY_VIDEO,
        self::CATEGORY_AUDIO,
        self::CATEGORY_IMAGE,
        self::CATEGORY_SUBTITLE,
    ];

    /**
     * Maps an extension to its category and friendly label. Extensions are lowercase, and a
     * label is as specific as practical.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array MAP = [
        // Video
        'mkv'     => [self::CATEGORY_VIDEO, 'Matroska Video'],
        'mp4'     => [self::CATEGORY_VIDEO, 'MPEG-4 Video'],
        'm4v'     => [self::CATEGORY_VIDEO, 'iTunes Video'],
        'mov'     => [self::CATEGORY_VIDEO, 'QuickTime Video'],
        'avi'     => [self::CATEGORY_VIDEO, 'AVI Video'],
        'webm'    => [self::CATEGORY_VIDEO, 'WebM Video'],
        'wmv'     => [self::CATEGORY_VIDEO, 'Windows Media Video'],
        'wmx'     => [self::CATEGORY_VIDEO, 'WMV Playlist'],
        'asf'     => [self::CATEGORY_VIDEO, 'Advanced Streaming Format'],
        'flv'     => [self::CATEGORY_VIDEO, 'Flash Video'],
        'f4v'     => [self::CATEGORY_VIDEO, 'Flash MP4 Video'],
        'ts'      => [self::CATEGORY_VIDEO, 'MPEG Transport Stream'],
        'mts'     => [self::CATEGORY_VIDEO, 'AVCHD Video'],
        'm2ts'    => [self::CATEGORY_VIDEO, 'Blu-ray Transport Stream'],
        'vob'     => [self::CATEGORY_VIDEO, 'DVD Video Object'],
        'mpg'     => [self::CATEGORY_VIDEO, 'MPEG Video'],
        'mpeg'    => [self::CATEGORY_VIDEO, 'MPEG Video'],
        'm2v'     => [self::CATEGORY_VIDEO, 'MPEG-2 Video Stream'],
        'divx'    => [self::CATEGORY_VIDEO, 'DivX Video'],
        'xvid'    => [self::CATEGORY_VIDEO, 'Xvid Video'],
        'rm'      => [self::CATEGORY_VIDEO, 'RealMedia Video'],
        'rmvb'    => [self::CATEGORY_VIDEO, 'RealMedia VBR'],
        '3gp'     => [self::CATEGORY_VIDEO, 'Mobile Video (3GP)'],
        '3g2'     => [self::CATEGORY_VIDEO, 'Mobile Video (3G2)'],
        'ogv'     => [self::CATEGORY_VIDEO, 'Ogg Video'],
        'dv'      => [self::CATEGORY_VIDEO, 'Digital Video'],

        // Audio
        'mp3'     => [self::CATEGORY_AUDIO, 'MP3 Audio'],
        'flac'    => [self::CATEGORY_AUDIO, 'FLAC Audio'],
        'aac'     => [self::CATEGORY_AUDIO, 'AAC Audio'],
        'ogg'     => [self::CATEGORY_AUDIO, 'Ogg Vorbis'],
        'opus'    => [self::CATEGORY_AUDIO, 'Opus Audio'],
        'wav'     => [self::CATEGORY_AUDIO, 'WAV Audio'],
        'aiff'    => [self::CATEGORY_AUDIO, 'AIFF Audio'],
        'aif'     => [self::CATEGORY_AUDIO, 'AIFF Audio'],
        'alac'    => [self::CATEGORY_AUDIO, 'Apple Lossless Audio'],
        'm4a'     => [self::CATEGORY_AUDIO, 'AAC Audio (M4A)'],
        'wma'     => [self::CATEGORY_AUDIO, 'Windows Media Audio'],
        'mka'     => [self::CATEGORY_AUDIO, 'Matroska Audio'],
        'oga'     => [self::CATEGORY_AUDIO, 'Ogg Audio'],
        'ra'      => [self::CATEGORY_AUDIO, 'RealAudio'],
        'dts'     => [self::CATEGORY_AUDIO, 'DTS Audio'],
        'ac3'     => [self::CATEGORY_AUDIO, 'Dolby Digital'],
        'eac3'    => [self::CATEGORY_AUDIO, 'Dolby Digital Plus'],
        'truehd'  => [self::CATEGORY_AUDIO, 'Dolby TrueHD'],
        'wv'      => [self::CATEGORY_AUDIO, 'WavPack Audio'],
        'ape'     => [self::CATEGORY_AUDIO, "Monkey's Audio"],
        'mp2'     => [self::CATEGORY_AUDIO, 'MPEG Layer II Audio'],
        'mpc'     => [self::CATEGORY_AUDIO, 'Musepack Audio'],
        'spx'     => [self::CATEGORY_AUDIO, 'Speex Audio'],
        'tak'     => [self::CATEGORY_AUDIO, 'TAK Audio'],
        'ofr'     => [self::CATEGORY_AUDIO, 'OptimFROG Audio'],
        'm4b'     => [self::CATEGORY_AUDIO, 'Audiobook (M4B)'],
        'aifc'    => [self::CATEGORY_AUDIO, 'AIFF-C Audio'],
        'dsf'     => [self::CATEGORY_AUDIO, 'DSD Audio (DSF)'],

        // Image
        'jpg'     => [self::CATEGORY_IMAGE, 'JPEG Image'],
        'jpeg'    => [self::CATEGORY_IMAGE, 'JPEG Image'],
        'png'     => [self::CATEGORY_IMAGE, 'PNG Image'],
        'webp'    => [self::CATEGORY_IMAGE, 'WebP Image'],
        'gif'     => [self::CATEGORY_IMAGE, 'GIF Image'],
        'tiff'    => [self::CATEGORY_IMAGE, 'TIFF Image'],
        'tif'     => [self::CATEGORY_IMAGE, 'TIFF Image'],
        'bmp'     => [self::CATEGORY_IMAGE, 'Bitmap Image'],
        'avif'    => [self::CATEGORY_IMAGE, 'AVIF Image'],
        'heic'    => [self::CATEGORY_IMAGE, 'HEIC Image'],
        'heif'    => [self::CATEGORY_IMAGE, 'HEIF Image'],
        'jxl'     => [self::CATEGORY_IMAGE, 'JPEG XL Image'],

        // Subtitle
        'srt'     => [self::CATEGORY_SUBTITLE, 'SubRip Text'],
        'ass'     => [self::CATEGORY_SUBTITLE, 'Advanced SubStation Alpha'],
        'ssa'     => [self::CATEGORY_SUBTITLE, 'SubStation Alpha'],
        'vtt'     => [self::CATEGORY_SUBTITLE, 'WebVTT'],
        'sub'     => [self::CATEGORY_SUBTITLE, 'MicroDVD Subtitle'],
        'idx'     => [self::CATEGORY_SUBTITLE, 'VobSub Index'],
        'sup'     => [self::CATEGORY_SUBTITLE, 'PGS Subtitle'],
        'pgs'     => [self::CATEGORY_SUBTITLE, 'PGS Subtitle'],
        'smi'     => [self::CATEGORY_SUBTITLE, 'SAMI Subtitle'],
        'sbv'     => [self::CATEGORY_SUBTITLE, 'YouTube SBV'],
        'dfxp'    => [self::CATEGORY_SUBTITLE, 'DFXP/TTML Subtitle'],
        'ttml'    => [self::CATEGORY_SUBTITLE, 'TTML Subtitle'],
        'lrc'     => [self::CATEGORY_SUBTITLE, 'LRC Lyrics'],

        // Text / info
        'nfo'     => [self::CATEGORY_TEXT, 'NFO Info File'],
        'txt'     => [self::CATEGORY_TEXT, 'Plain Text'],
        'log'     => [self::CATEGORY_TEXT, 'Log File'],
        'sfv'     => [self::CATEGORY_TEXT, 'SFV Checksum'],
        'md5'     => [self::CATEGORY_TEXT, 'MD5 Checksum'],
        'sha1'    => [self::CATEGORY_TEXT, 'SHA1 Checksum'],
        'sha256'  => [self::CATEGORY_TEXT, 'SHA256 Checksum'],

        // Torrents / download metadata
        'torrent' => [self::CATEGORY_TORRENT, 'BitTorrent File'],
        'nzb'     => [self::CATEGORY_TORRENT, 'NZB Download File'],

        // Disc / archive images
        'iso'     => [self::CATEGORY_DISC, 'ISO Disc Image'],
        'img'     => [self::CATEGORY_DISC, 'Raw Disc Image'],
        'bdmv'    => [self::CATEGORY_DISC, 'Blu-ray Disc Metadata'],

        // Playlists
        'm3u'     => [self::CATEGORY_PLAYLIST, 'M3U Playlist'],
        'm3u8'    => [self::CATEGORY_PLAYLIST, 'M3U8 Playlist'],
        'pls'     => [self::CATEGORY_PLAYLIST, 'PLS Playlist'],
        'xspf'    => [self::CATEGORY_PLAYLIST, 'XSPF Playlist'],
        'cue'     => [self::CATEGORY_PLAYLIST, 'Cue Sheet'],
    ];

    /** Catch-all labels used when an extension has no specific label defined. */
    private const array CATEGORY_FALLBACK_LABELS = [
        self::CATEGORY_VIDEO    => 'Video',
        self::CATEGORY_AUDIO    => 'Audio',
        self::CATEGORY_IMAGE    => 'Image',
        self::CATEGORY_SUBTITLE => 'Subtitle',
        self::CATEGORY_TEXT     => 'Text File',
        self::CATEGORY_TORRENT  => 'Torrent File',
        self::CATEGORY_DISC     => 'Disc Image',
        self::CATEGORY_PLAYLIST => 'Playlist',
        self::CATEGORY_OTHER    => 'File',
    ];

    // Public API

    /**
     * Returns the category slug for an extension (e.g. 'video', 'audio', 'other').
     */
    public static function getCategory(string $ext): string
    {
        return self::MAP[strtolower(trim($ext))][0] ?? self::CATEGORY_OTHER;
    }

    /**
     * Whether the extension names a real track container rather than an image, cue sheet,
     * subtitle or artwork sidecar.
     *
     * The music scanner path and {@see \App\Library\Identity\MusicTagIdentityRefiner} both
     * read this one definition, so they agree on which files earn their own music identity.
     */
    public static function isPrimaryAudioExtension(string $ext): bool
    {
        return self::getCategory($ext) === self::CATEGORY_AUDIO;
    }

    /**
     * Whether the extension carries the media rather than accompanying it.
     *
     * Video and audio containers carry it. Artwork, subtitles, cue sheets, nfo and txt files
     * and everything else accompany it. Identity reads this to decide whether a file earns a
     * media_item of its own, in
     * {@see \App\Library\Identity\MediaItemIdentityResolver::resolveItemIdForEntries()}.
     */
    public static function isPrimaryMediaExtension(string $ext): bool
    {
        $category = self::getCategory($ext);

        return $category === self::CATEGORY_VIDEO || $category === self::CATEGORY_AUDIO;
    }

    /**
     * The extensions {@see isPrimaryMediaExtension()} answers true for.
     *
     * The passes that ask the question of a stored `file_extension` rather than of a path bind
     * this list into SQL, so what identity treats as a companion and what they treat as one
     * stay the same list. An empty extension is not in it and is primary anyway, so a caller
     * excludes the empty string as well.
     *
     * @return list<string>
     */
    public static function primaryMediaExtensions(): array
    {
        $extensions = [];
        foreach (self::MAP as $extension => $info) {
            if ($info[0] === self::CATEGORY_VIDEO || $info[0] === self::CATEGORY_AUDIO) {
                $extensions[] = $extension;
            }
        }

        return $extensions;
    }

    /**
     * Every extension Tabularr knows, lowercase and without the dot, in the order of its map,
     * which lists video, then audio, then the other categories.
     *
     * @return list<string>
     */
    public static function knownExtensions(): array
    {
        return array_keys(self::MAP);
    }

    /**
     * The extensions of one category, lowercase and without the dot, for a pass that asks the
     * question of a stored `file_extension` rather than of a path.
     *
     * @return list<string>
     */
    public static function extensionsIn(string $fileCategory): array
    {
        $extensions = [];
        foreach (self::MAP as $extension => $info) {
            if ($info[0] === $fileCategory) {
                $extensions[] = $extension;
            }
        }

        return $extensions;
    }

    /**
     * Returns the friendly label for an extension, or the category name when the extension
     * has no label of its own.
     */
    public static function getLabel(string $ext): string
    {
        $ext = strtolower(trim($ext));
        if (isset(self::MAP[$ext])) {
            return self::MAP[$ext][1];
        }
        $cat = self::getCategory($ext);
        return self::CATEGORY_FALLBACK_LABELS[$cat] ?? 'File';
    }

    /**
     * Returns the label and icon for each of the four panel chip categories, in display
     * order. An icon is a Font Awesome class without the `fa-solid` prefix.
     *
     * @return array<string, array{label: string, icon: string}>
     */
    public static function getPanelCategories(): array
    {
        return [
            self::CATEGORY_VIDEO    => ['label' => 'Videos', 'icon' => 'fa-film'],
            self::CATEGORY_AUDIO    => ['label' => 'Audio', 'icon' => 'fa-music'],
            self::CATEGORY_IMAGE    => ['label' => 'Images', 'icon' => 'fa-image'],
            self::CATEGORY_SUBTITLE => ['label' => 'Subtitles', 'icon' => 'fa-closed-captioning'],
        ];
    }
}
