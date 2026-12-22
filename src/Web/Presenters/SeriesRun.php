<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Config\Icon;

/**
 * A run that changes the file names of a series, or its `.plexmatch` file, and has not ended, which
 * the series' Episode Matching card and its Order tab say in a line of its own.
 *
 * The line comes from the run's own record, so each redraw, a reload, and a second open page show
 * it. It names the run in `data-card-run`, and app/review-matches-refill draws the card again when
 * that run ends and when no other does.
 */
final readonly class SeriesRun
{
    /** The attribute of the line, which holds the run's ID. */
    public const string ATTRIBUTE = 'data-card-run';

    /**
     * @param string $task The task's name, such as Rename Files in Media Manager.
     * @param bool $waits Whether the run has not started yet.
     */
    public function __construct(
        public int $jobId,
        public string $task,
        public bool $waits,
    ) {}

    public function sentence(): string
    {
        return NameMark::fromStars('*' . $this->task . '*') . ($this->waits ? ' is queued for this series.' : ' is running for this series.');
    }

    public function html(): string
    {
        return '<div class="inline-status inline-status--sm" role="status" ' . self::ATTRIBUTE . '="' . $this->jobId . '">'
            . Icon::BusySpinner->html('fa-spin inline-status__icon')
            . '<span class="inline-status__text">' . OptionName::marked($this->sentence()) . '</span></div>';
    }

    /**
     * The lines of a series' runs, '' for none.
     *
     * @param list<self> $runs
     */
    public static function allHtml(array $runs): string
    {
        return implode('', array_map(static fn(self $run): string => $run->html(), $runs));
    }

    /**
     * The line of a run a dialog or a panel just started, put on the series' card where the card
     * draws its runs, so the page that started it follows it before any live update arrives.
     */
    public function onCardHtml(int $titleId): string
    {
        return '<div hx-swap-oob="innerHTML:#episode-card-' . $titleId . ' [data-card-runs]">' . $this->html() . '</div>';
    }
}
