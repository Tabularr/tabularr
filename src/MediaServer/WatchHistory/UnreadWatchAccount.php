<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** An account whose watch history is not read, and why, as a sentence about it. */
final readonly class UnreadWatchAccount
{
    /**
     * @param string $id The account's id where a save names it, '' where nothing does.
     * @param bool $failed Whether it was to be read and was not, and not one that no run can read.
     * @param bool $everyone Whether it stands for every account of a list that was not read.
     */
    public function __construct(public string $name, public string $reason, public string $id = '', public bool $failed = false, public bool $everyone = false) {}
}
