<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * What a media server showed of a series in one read after its order was set: the files the server's
 * own list of the order gives another episode or none, which were named before the change, the files
 * whose place in the order Tabularr cannot tell, and the files it did not show as that list gives
 * them yet.
 */
final readonly class OrderShown
{
    /** The most files a sentence names, before it counts the rest. */
    private const int NAMED = 5;

    /**
     * @param string $label The connection's own name, such as Living Room Plex.
     * @param list<string> $listedWrong Each file the server's list gives another episode or none, such as "S01E11 Secrets and Lies".
     * @param list<OrderWaitingFile> $waiting The files the server does not show as its list gives them yet.
     * @param string $unlisted The sentence that counts the files whose place in the order Tabularr
     *                         cannot tell, {@see EpisodeOrderPlan::unlistedText()}, '' for none.
     */
    public function __construct(
        public string $label,
        public array $listedWrong = [],
        public array $waiting = [],
        public string $unlisted = '',
    ) {}

    /**
     * What one read of the server shows of a plan's episodes. A file the list gives another
     * episode or none is named, because the person was told of it before the change, and one it gives
     * another episode waits too while the server does not show it there, so the later reads count the
     * series as the server ends up showing it. A file the server no longer lists is left out.
     *
     * @param list<PlannedEpisode> $planned
     * @param list<ServerEpisode> $shown what the server answered
     * @param string $unlisted {@see EpisodeOrderPlan::unlistedText()} of the plan, '' for none.
     */
    public static function of(string $label, array $planned, array $shown, string $unlisted = ''): self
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
            }
            $file = OrderWaitingFile::of($episode);
            $now = $byId[$episode->now->remoteId] ?? null;
            if ($file !== null && $now !== null && !$file->shownIn($now)) {
                $waiting[] = $file;
            }
        }

        return new self($label, $listedWrong, $waiting, $unlisted);
    }

    /**
     * The sentence that names the files the server's list of the order puts at another episode or
     * leaves out, such as "Plex's list of this order puts 2 files at another episode or leaves them
     * out: S06E06 And the Rom-Commie and S06E07 And the Sophie Doll", '' for none.
     */
    public function listedWrongText(): string
    {
        $count = count($this->listedWrong);

        return $count === 0 ? ''
            : $this->label . '\'s list of this order puts ' . CountFormatter::withNoun($count, 'file', 'files') . ' at another episode or leaves ' . ($count === 1 ? 'it' : 'them') . ' out: ' . self::named($this->listedWrong);
    }

    /**
     * {@see listedWrongText()} with every file named, however many there are, which the run's log
     * keeps, because the closing line and the toast say that the log names them. '' for none.
     */
    public function listedWrongAll(): string
    {
        $count = count($this->listedWrong);

        return $count === 0 ? ''
            : $this->label . '\'s list of this order puts ' . CountFormatter::withNoun($count, 'file', 'files') . ' at another episode or leaves ' . ($count === 1 ? 'it' : 'them') . ' out: ' . ListWords::joined($this->listedWrong);
    }

    /**
     * The sentence that counts the files the server's list of the order puts at another episode or
     * leaves out and leaves their names to the log of the run, which a toast says, '' for none.
     */
    public function listedWrongCounted(): string
    {
        $count = count($this->listedWrong);

        return $count === 0 ? ''
            : $this->label . '\'s list of this order puts ' . CountFormatter::withNoun($count, 'file', 'files') . ' at another episode or leaves ' . ($count === 1 ? 'it' : 'them') . ' out, and the log of the run names ' . ($count === 1 ? 'it' : 'them');
    }

    /** {@see waitingText()} without when Tabularr reads the series again, which a toast says, '' for none. */
    public function waitingShort(): string
    {
        return $this->waiting === [] ? '' : $this->label . ' is still applying the new order, so Tabularr reads the series again';
    }

    /**
     * The sentence that says the server does not show the new order yet, '' when it does. It counts
     * no file, because the server is still moving the files and a count of them says nothing until
     * a later read, as the card's cell and the dialog of the files it shows wrong say no count then.
     * It names only the reads still to come, whose times after the change are the sums of
     * {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}, so the outcome a read keeps
     * never promises that read again.
     *
     * @param int $readsMade How many of the owed reads were made, the one this sentence is kept by included.
     */
    public function waitingText(int $readsMade = 0): string
    {
        if ($this->waiting === []) {
            return '';
        }
        $minutes = [];
        $after = 0;
        foreach (SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS as $read => $seconds) {
            $after += $seconds;
            if ($read > 0 && $read >= $readsMade) {
                $minutes[] = (string) intdiv($after, 60);
            }
        }

        return $this->label . ' is still applying the new order, so Tabularr reads the series again '
            . ($readsMade === 0 ? 'within a minute, and ' : '') . ListWords::joined($minutes) . ' minutes after the change';
    }

    /** The sentence that names the files the server still shows elsewhere after its last read, '' for none. */
    public function stillText(): string
    {
        $count = count($this->waiting);

        return $count === 0 ? ''
            : $this->label . ' still shows ' . CountFormatter::withNoun($count, 'file', 'files') . ' elsewhere than its list of this order puts ' . ($count === 1 ? 'it' : 'them')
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
