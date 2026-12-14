<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data\DatabaseTimestamp;

use App\Core\Utils\DbClock;

/** The first five stamps spell the database format five ways, and the rest write other formats. */
final class WritesTimestamps
{
    /** @return list<string> */
    public function stamps(int $at): array
    {
        $format = 'Y-m-d H:i:s';

        return [
            gmdate('Y-m-d H:i:s'),
            gmdate('Y-m-d H:i:s', $at),
            gmdate(DbClock::FORMAT),
            gmdate($format, $at),
            \gmdate('Y-m-d H:i:s'),
            gmdate('Ymd_His'),
            gmdate(DATE_ATOM, $at),
            date('Y-m-d H:i:s'),
            DbClock::now(),
            DbClock::fromTimestamp($at),
        ];
    }
}
