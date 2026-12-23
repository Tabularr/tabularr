<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * How many times one drain claimed each send, up to three, in two bits for each send.
 *
 * A drain can make millions of sends, one for each title and each link of a large library, so a
 * plain array of counts would need hundreds of megabytes.
 */
final class DrainClaims
{
    /** The sends whose counts one page holds, four in a byte. */
    private const int SENDS_PER_PAGE = 16384;

    /** @var array<int, string> */
    private array $pages = [];

    public function of(int $sendId): int
    {
        $page = $this->pages[intdiv($sendId, self::SENDS_PER_PAGE)] ?? null;
        $place = $sendId % self::SENDS_PER_PAGE;

        return $page === null ? 0 : (ord($page[$place >> 2]) >> (($place & 3) * 2)) & 3;
    }

    public function add(int $sendId): void
    {
        $count = min(3, $this->of($sendId) + 1);
        $number = intdiv($sendId, self::SENDS_PER_PAGE);
        $place = $sendId % self::SENDS_PER_PAGE;
        $shift = ($place & 3) * 2;
        $this->pages[$number] ??= str_repeat("\0", self::SENDS_PER_PAGE >> 2);
        $this->pages[$number][$place >> 2] = chr(((ord($this->pages[$number][$place >> 2]) & ~(3 << $shift)) | ($count << $shift)) & 0xFF);
    }
}
