<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/**
 * The kind of change a media server is told about. The values are the words Jellyfin and
 * Emby's `/Library/Media/Updated` endpoint accepts.
 */
enum MediaServerUpdateType: string
{
    case Created = 'Created';
    case Modified = 'Modified';
    case Deleted = 'Deleted';
}
