<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * Maps a (lower-cased, dot-stripped) file extension to a MIME type for preview streaming.
 *
 * It is a stateless static utility with no constructor dependencies.
 */
final class MimeTypes
{
    /**
     * Returns the MIME type for the given file extension.
     *
     * @param string $ext Lower-cased, dot-stripped extension, such as "jpg" or "mp4".
     */
    public static function forExtension(string $ext): string
    {
        $subtitleMimeType = SubtitleFormat::tryFrom($ext)?->previewMimeType();
        if ($subtitleMimeType !== null) {
            return $subtitleMimeType;
        }

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'tiff', 'tif' => 'image/tiff',
            // Every extension in the built-in video group has its own type. The player asks
            // the browser about this type before it plays the raw file, and no browser opens
            // application/octet-stream, so an F4V would go to HLS that plays directly.
            'mp4', 'm4v', 'f4v' => 'video/mp4',
            'mkv' => 'video/x-matroska',
            'webm' => 'video/webm',
            'avi', 'divx', 'xvid' => 'video/x-msvideo',
            'mov' => 'video/quicktime',
            '3gp' => 'video/3gpp',
            '3g2' => 'video/3gpp2',
            'ogv' => 'video/ogg',
            'ts', 'mts', 'm2ts' => 'video/mp2t',
            'mpg', 'mpeg', 'm2v', 'vob' => 'video/mpeg',
            'wmv' => 'video/x-ms-wmv',
            'asf' => 'video/x-ms-asf',
            'wmx' => 'video/x-ms-wmx',
            'flv' => 'video/x-flv',
            'dv' => 'video/x-dv',
            'rm', 'rmvb' => 'application/vnd.rn-realmedia',
            'nfo',
            'txt', 'log' => 'text/plain; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'xml' => 'text/xml; charset=UTF-8',
            // Audio
            'mp3', 'mp2' => 'audio/mpeg',
            'flac' => 'audio/flac',
            'aac' => 'audio/aac',
            'ogg', 'oga' => 'audio/ogg',
            'opus' => 'audio/opus',
            'wav' => 'audio/wav',
            'aiff', 'aif' => 'audio/x-aiff',
            'm4a', 'alac' => 'audio/mp4',
            'wma' => 'audio/x-ms-wma',
            'mka' => 'audio/x-matroska',
            'ra' => 'audio/x-pn-realaudio',
            'dts' => 'audio/vnd.dts',
            'ac3' => 'audio/ac3',
            'eac3' => 'audio/eac3',
            'truehd' => 'audio/truehd',
            default => 'application/octet-stream',
        };
    }
}
