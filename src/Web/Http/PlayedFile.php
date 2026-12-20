<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Platform\HostPlatform;

/**
 * Answers a player that plays a file itself, with no conversion, so a task can still move the file
 * on Windows.
 *
 * A `<video>` element asks for the file from a byte to its end and reads that one answer for as long
 * as it plays, or while it is paused. The web server streams the file, and Windows refuses to move,
 * rename, or delete a file that another program has open, so a save of that video failed until the
 * player closed. On Windows the player gets the file in parts of at most {@see PART_BYTES} instead.
 * Each part is read whole and the file is closed before the part is sent, and the player asks for
 * the next part by itself, as it does for any answer shorter than its range. PHP opens a file so
 * that Windows lets it be moved meanwhile, so not even the read of a part is in the way.
 *
 * Only a player's address has {@see QUERY}, because a browser that resumes a download takes such a
 * part for the rest of the file. Every other system moves a file that is being read, so its players
 * get the whole range.
 */
final readonly class PlayedFile
{
    /** The query part the player's script adds to the address it plays. */
    public const string QUERY = 'play';

    /** The most one answer holds: a second or more of a video of 30 Mbit/s, and read from a disk in an instant. */
    private const int PART_BYTES = 4194304;

    public function __construct(private ?HostPlatform $host = null) {}

    /** The file, or the range of it the request names. `$path` is one whose links the caller resolved. */
    public function serve(Request $request, string $path, string $contentType, int $previewLimit = 0): Response
    {
        $inParts = $previewLimit === 0 && $request->getStringQuery(self::QUERY) === '1' && ($this->host ?? HostPlatform::current())->isWindows();

        return Response::serveFile($path, $contentType, $previewLimit, $request->getHeader('range'), resolved: true, partBytes: $inParts ? self::PART_BYTES : 0);
    }
}
