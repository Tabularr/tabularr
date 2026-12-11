<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\SentenceEnd;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchRestoreReport;

/** What became of a series' watch marks in an order change, as Set in Plex shows it. */
final readonly class OrderOutcome
{
    public const string GOOD = 'good';

    public const string WARNING = 'warning';

    /**
     * @param string $kind `good`, `warning`, or ''.
     * @param bool $settled Whether no mark is left to put back for want of an answer.
     * @param list<OrderWaitingFile> $waiting The files the server did not show yet as its list of the order gives them,
     *                                      which Finish Media Server Reads reads again.
     * @param string $marks What became of the watch marks alone, which a later read keeps beside what it finds.
     * @param string $marksKind The kind of what became of the watch marks.
     * @param string $shown What the server showed right after the change, without the watch marks, '' for nothing to say.
     * @param string $listed The sentence that names the files the server's list of the order puts at another episode or leaves out, '' for none.
     * @param string $briefText The text without the names of the files, which the closing line of a run says, '' where it is the text.
     * @param string $briefShown What the server showed without the names of the files, '' where it is what the server showed.
     */
    public function __construct(
        public string $text,
        public string $kind,
        public bool $settled = true,
        public array $waiting = [],
        public string $marks = '',
        public string $marksKind = '',
        public string $shown = '',
        public string $listed = '',
        public string $briefText = '',
        public string $briefShown = '',
    ) {}

    /**
     * What a later read of the server keeps beside what it finds: what became of the watch marks
     * and the files the server's list of the order puts at another episode, but not the files that
     * waited, which the read itself says again.
     */
    public function kept(): string
    {
        return SentenceEnd::joined([$this->marks, $this->listed]);
    }

    /**
     * The tone Set in Media Servers draws the series' row in: a warning when the outcome is one, and
     * also when it names files the server's own list of the order puts at another episode, because a
     * person has to look at those files although the run did nothing wrong.
     */
    public function rowKind(): string
    {
        return $this->listed !== '' ? self::WARNING : $this->kind;
    }

    /** The tone of what a later read keeps beside what it finds, by the same rule as {@see rowKind()}. */
    public function keptKind(): string
    {
        return $this->listed !== '' ? self::WARNING : $this->marksKind;
    }

    /**
     * What became of the watch marks.
     *
     * @param WatchRestoreReport|null $report What the comparison found, null when none was made.
     * @param bool $putBack Whether it also put the marks back.
     */
    public static function of(?WatchRestoreReport $report, bool $putBack): self
    {
        $warnings = [];
        if ($report === null) {
            return new self('', '');
        }
        $changed = $report->total('changed');
        $left = $report->total('failed') + $report->total('played_since') + $report->total('outside') + $report->total('not_found');
        if ($changed > 0 && !$putBack) {
            $warnings[] = CountFormatter::withNoun($changed, 'mark', 'marks') . ' moved';
        }
        if ($left > 0) {
            $warnings[] = CountFormatter::withNoun($left, 'mark', 'marks') . ' not put back';
        }
        if ($report->unread() !== []) {
            $warnings[] = ListWords::joined(array_map(static fn(UnreadWatchAccount $account): string => $account->name, $report->unread())) . ' could not be read';
        }
        // A mark the server refused, like an account it did not answer for, is still where the
        // change left it, so the save stays owed and the next try puts it back.
        $settled = $report->unread() === [] && $report->total('failed') === 0;
        if ($changed > 0 && $putBack) {
            array_unshift($warnings, CountFormatter::withNoun($changed, 'mark', 'marks') . ' put back');

            return new self(implode(', ', $warnings), count($warnings) === 1 ? self::GOOD : self::WARNING, $settled);
        }

        return $warnings === [] ? new self('All as saved', self::GOOD) : new self(implode(', ', $warnings), self::WARNING, !$putBack || $settled);
    }

    /**
     * The same outcome with what the server showed right after the change: the files its list of the
     * order puts at another episode or leaves out, which a person was told before the change, and how many
     * files it did not show in the new order yet, which Finish Media Server Reads reads again. Neither
     * is a warning, because neither is a fault of the run.
     */
    public function withShown(OrderShown $shown): self
    {
        $seen = SentenceEnd::joined([$shown->listedWrongText(), $shown->waitingText()]);
        $brief = SentenceEnd::joined([$shown->listedWrongCounted(), $shown->waitingShort()]);

        return new self(SentenceEnd::joined([$this->text, $seen]), $this->kind, $this->settled, $shown->waiting, $this->text, $this->kind, $seen, $shown->listedWrongText(), SentenceEnd::joined([$this->text, $brief]), $brief);
    }

    /** The same outcome with one more sentence, which makes it a warning. */
    public function withWarning(string $sentence): self
    {
        return clone($this, [
            'text' => SentenceEnd::joined([$this->text, $sentence]),
            'briefText' => $this->briefText === '' ? '' : SentenceEnd::joined([$this->briefText, $sentence]),
            'kind' => self::WARNING,
        ]);
    }
}
