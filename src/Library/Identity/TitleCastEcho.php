<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Connections\Registry\ConnectionInUseSql;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MediaServer\Support\MediaServerProviderEcho;

/**
 * Whether the cast a media server wrote for a title repeats what Tabularr gave the server, as SQL. It
 * does when every used item of a server that writes cast is an echo, which is an item the server read
 * back from an NFO file Tabularr wrote, see {@see \App\MediaServer\Support\MediaServerNfoEcho}, or an
 * item in a library whose agent holds Tabularr's metadata provider, see {@see MediaServerProviderEcho}.
 * Only the items of a server connection in use count, because a server that is off gives the title no
 * cast, so its items neither make the cast an echo nor keep it from being one.
 */
final class TitleCastEcho
{
    /** The SQL boolean for the title `$titleId` names, a column or a placeholder. */
    public static function predicate(string $titleId): string
    {
        return self::everyItem($titleId, '(' . MediaServerNfoEcho::markedSql('ce', 'mediaserver_titles') . ' OR ' . MediaServerProviderEcho::predicate('ce') . ')');
    }

    /** Whether the title has a used item of a server in use that writes cast, and `$echo` holds of each. */
    private static function everyItem(string $titleId, string $echo): string
    {
        $services = array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            array_filter(MediaServerService::cases(), static fn(MediaServerService $service): bool => $service->writesCast()),
        );
        $items = 'SELECT 1 FROM mediaserver_titles ce WHERE ce.media_title_id = ' . $titleId
            . ' AND ce.service IN (' . implode(', ', $services) . ') AND ce.matched_another_work = 0 AND ' . ConnectionInUseSql::predicate('ce.connection_id') . ' AND ';

        return '(EXISTS (' . $items . $echo . ') AND NOT EXISTS (' . $items . 'NOT ' . $echo . '))';
    }
}
