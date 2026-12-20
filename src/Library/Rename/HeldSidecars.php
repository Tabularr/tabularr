<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * The files beside videos that wait in a folder no other app reads, from {@see NameTrades::hold()} until
 * {@see NameTrades::release()} gives those of one video its name. It changes with each release, because
 * a batch renames one video after another.
 */
final class HeldSidecars
{
    /** @internal {@see NameTrades} alone makes one and changes it. */
    public function __construct(public OwedNameTrade $trade) {}

    /** Whether files beside the video that had this path still wait. */
    public function holds(string $videoPath): bool
    {
        $place = $this->placeOf($videoPath);

        return $place !== null && array_any($this->trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place);
    }

    /** @internal */
    public function placeOf(string $videoPath): ?int
    {
        return array_find_key($this->trade->members, static fn(NameTradeMember $member): bool => $member->oldPath === $videoPath);
    }
}
