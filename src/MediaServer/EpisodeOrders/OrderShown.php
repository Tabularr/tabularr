<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * What a media server showed of a series in one read after its order was set: the files the server's
 * own list of the order gives another episode or none, which were named before the change, and the
 * files it did not show as that list gives them yet.
 */
final readonly class OrderShown
{
    /** The most files a sentence names, before it counts the rest. */
    private const int NAMED = 5;

    /**
     * @param string $label The name of the server's type, such as Plex.
     * @param list<string> $listedWrong Each file the server's list gives another episode or none, such as "S01E11 Secrets and Lies".
     * @param list<OrderWaitingFile> $waiting The files the server does not show as its list gives them yet.
     */
    public function __construct(
        public string $label,
        public array $listedWrong = [],
        public array $waiting = [],
    ) {}

    /**
     * What one read of the server shows of a plan's episodes. A file the list gives another
     * episode or none is named, and is never a file that waits, because the person was told of it
     * before the change. A file the server no longer lists is left out.
     *
     * @param list<PlannedEpisode> $planned
     * @param list<ServerEpisode> $shown what the server answered
     */
    public static function of(string $label, array $planned, array $shown): self
    {
        $byId = [];
        foreach ($shown as $episode) {
            $byId[$episode->remoteId] = $episode;
        }
        $listedWrong = [];
        $waiting = [];
        foreach ($planned as $episode) {
            if ($episode->result->notRight()) {
                $listedWrong[] = OrderWaitingFile::labelOf($episode);
                continue;
            }
            $file = OrderWaitingFile::of($episode);
            $now = $byId[$episode->now->remoteId] ?? null;
            if ($file !== null && $now !== null && !$file->shownIn($now)) {
                $waiting[] = $file;
            }
        }

        return new self($label, $listedWrong, $waiting);
    }

    /** The sentence that names the files the server's list gives another episode, '' for none. */
    public function listedWrongText(): string
    {
        return $this->listedWrong === [] ? ''
            : $this->label . '\'s list of the order gives ' . CountFormatter::withNoun(count($this->listedWrong), 'file', 'files') . ' another episode or none: ' . self::named($this->listedWrong);
    }

    /** The sentence that says how many files wait for the server, '' for none. */
    public function waitingText(): string
    {
        $count = count($this->waiting);

        return $count === 0 ? ''
            : CountFormatter::withNoun($count, 'file waits', 'files wait') . ' for ' . $this->label . ' to show ' . ($count === 1 ? 'it' : 'them')
                . ' in the new order, and Tabularr reads the series again after 1, 5, and 15 minutes';
    }

    /** The sentence that names the files the server still shows otherwise after its last read, '' for none. */
    public function stillText(): string
    {
        $count = count($this->waiting);

        return $count === 0 ? ''
            : $this->label . ' still shows ' . CountFormatter::withNoun($count, 'file', 'files') . ' otherwise than its list of the order gives ' . ($count === 1 ? 'it' : 'them')
                . ': ' . self::named(array_map(static fn(OrderWaitingFile $file): string => $file->label, $this->waiting));
    }

    /** @param list<string> $labels */
    private static function named(array $labels): string
    {
        $named = array_slice($labels, 0, self::NAMED);
        $more = count($labels) - count($named);

        return ListWords::joined($more > 0 ? [...$named, CountFormatter::format($more) . ' more'] : $named);
    }
}
