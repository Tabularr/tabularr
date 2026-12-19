<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** What a restore puts back. */
final readonly class WatchRestoreRequest
{
    /**
     * @param list<string> $accountIds The accounts, empty for every account of the save.
     * @param list<int> $titleIds The titles, empty for every title of the save.
     * @param bool $exact Whether it also clears and lowers, so the server holds what the save does, within the save's libraries.
     * @param bool $dryRun Whether it only says what it would do.
     * @param list<string> $seriesIds The server's ids of the series it is limited to, empty for no limit. A mark belongs
     *                                to one by the item it was saved from.
     * @param array<string, string>|null $movedFiles Where each file the save names is now, by its path in the
     *        save, which puts every mark back by its file. Null finds each by its episode.
     * @param list<string>|null $clearOnly The files a clear is kept to, where they are now. Null keeps it to none.
     * @param bool $byEpisode Whether each mark goes to its own episode, by the key the server kept its state under,
     *                        wherever the server shows that episode now, rather than to its file. It is for libraries
     *                        that show one series in two episode orders, where a file is another episode in each.
     */
    public function __construct(
        public array $accountIds = [],
        public array $titleIds = [],
        public bool $exact = false,
        public bool $dryRun = false,
        public array $seriesIds = [],
        public ?array $movedFiles = null,
        public ?array $clearOnly = null,
        public bool $byEpisode = false,
    ) {}
}
