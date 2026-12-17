<?php

declare(strict_types=1);

namespace App\Library\Extensions;

/**
 * The built-in extension group definitions.
 *
 * A group classifies file extensions by media type. The `extensions.groups` database key
 * stores the groups the user changed, and {@see merge()} returns the full resolved map.
 *
 * Membership of video, audio, image and subtitle is the user-facing classifier, read by
 * library exclusions, task include and exclude extensions, the convert-to-MKV and MP4
 * defaults, the Media Table chips and the `file_extension` filters. Identity does not read
 * it, because {@see \App\Library\Extensions\FileTypeService::isPrimaryMediaExtension} stays in
 * code. The video list here equals FileTypeService's video set, which
 * ExtensionGroupDefaultsTest enforces. The `text` group is skip-list vocabulary and may differ.
 */
class ExtensionGroupDefaults
{
    /**
     * The built-in extension groups, keyed by group name, each holding a sorted list of
     * lowercase extensions.
     *
     * @var array<string, list<string>>
     */
    public const array BUILT_IN_GROUPS = [
        'video'    => [
            '3g2', '3gp', 'asf', 'avi', 'divx', 'dv', 'f4v', 'flv',
            'm2ts', 'm2v', 'm4v', 'mkv', 'mov', 'mp4', 'mpeg', 'mpg',
            'mts', 'ogv', 'rm', 'rmvb', 'ts', 'vob', 'webm', 'wmv',
            'wmx', 'xvid',
        ],
        'audio'    => [
            'aac', 'ac3', 'aif', 'aifc', 'aiff', 'alac', 'ape', 'dsf', 'dts', 'eac3',
            'flac', 'm4a', 'm4b', 'mka', 'mp2', 'mp3', 'mpc', 'ofr', 'oga', 'ogg',
            'opus', 'ra', 'spx', 'tak', 'truehd', 'wav', 'wma', 'wv',
        ],
        'subtitle' => [
            'ass', 'dfxp', 'idx', 'lrc', 'pgs', 'sbv', 'smi', 'srt', 'ssa',
            'sub', 'sup', 'ttml', 'vtt',
        ],
        'image'    => [
            'avif', 'bmp', 'gif', 'heic', 'heif', 'jpeg', 'jpg', 'jxl',
            'png', 'tif', 'tiff', 'webp',
        ],
        // Disc images, a whole DVD or Blu-ray in one file, which Radarr, Sonarr, Jellyfin and
        // Emby hold as a movie or episode file. They are not `video`, because a conversion
        // task cannot read one. `bdmv` stays out, because a disc folder's video sits in its
        // `.m2ts` files, which `video` names.
        'disc'     => ['img', 'iso'],
        // The group the exclusion settings exist for, the sidecars and scraper leftovers
        // that sit beside media without being media. Listing them here changes nothing on its
        // own, because a group is vocabulary and nothing is excluded until `@text` is written
        // into one of the Files to skip fields on the Scanning settings page.
        'text'     => [
            'cfg', 'conf', 'csv', 'ini', 'json', 'log', 'md', 'md5', 'nfo',
            'sfv', 'sha1', 'sha256', 'txt', 'url', 'xml', 'yaml', 'yml',
        ],
    ];

    /**
     * Merges user overrides on top of built-in defaults.
     *
     * @param array<string, list<string>> $overrides Value from DB (may be empty).
     * @return array<string, list<string>>
     */
    public static function merge(array $overrides): array
    {
        $merged = self::BUILT_IN_GROUPS;

        foreach ($overrides as $group => $exts) {
            if (!is_array($exts)) {
                continue;
            }
            $merged[$group] = array_values(array_unique(array_filter(
                array_map(static fn(mixed $e): string => strtolower(trim((string) $e)), $exts),
                static fn(string $extension): bool => $extension !== '',
            )));
        }

        return $merged;
    }

    /** Whether the given group name is a built-in group. */
    public static function isBuiltIn(string $group): bool
    {
        return array_key_exists($group, self::BUILT_IN_GROUPS);
    }

    /**
     * Returns the built-in extensions for one group, or an empty list when it is not
     * found.
     *
     * @return list<string>
     */
    public static function getBuiltInGroup(string $group): array
    {
        return self::BUILT_IN_GROUPS[$group] ?? [];
    }
}
