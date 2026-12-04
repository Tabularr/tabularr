<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Utils\ListWords;

/**
 * The `HX-Trigger` event that says which full read a save queued, which the page shows.
 *
 * A connection save, a library path save, and Setup's provider save queue one without being
 * asked to, so each says so.
 */
final class QueuedReadEvent
{
    public const string NAME = 'connection-saved';

    /** What reading a connection's libraries covers. */
    public const string READ_LIBRARIES = 'read every title in the libraries it serves';

    /** What a path's read covers, whichever connections the path joined. */
    public const string READ_PATH_LIBRARIES = 'read every title in the libraries its connections serve';

    /** What a metadata provider's first read covers. */
    public const string FETCH_PROVIDER = 'fetch every movie and series';

    /**
     * The event, or an empty list when the save queued nothing.
     *
     * @param string $saved what happened first, such as `Plex is added`
     * @param list<string> $queued the queued tasks' names, with '' for one that was refused
     * @param list<string> $also what else the save did, one sentence each
     * @param bool $warns whether one of those says something was refused
     * @return array<string, array{message: string, warns?: true}>
     */
    public static function of(string $saved, array $queued, string $purpose, array $also = [], bool $warns = false): array
    {
        $queued = array_values(array_unique(array_filter($queued, static fn(string $name): bool => $name !== '')));

        $sentences = [
            $saved . ($queued === [] ? '.' : ', and ' . ListWords::joined($queued) . (count($queued) === 1 ? ' is' : ' are') . ' queued to ' . $purpose . '.'),
            ...$also,
        ];

        return $queued === [] && $also === [] ? [] : [self::NAME => ['message' => implode(' ', $sentences), ...($warns ? ['warns' => true] : [])]];
    }
}
