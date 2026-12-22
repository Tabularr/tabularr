<?php

declare(strict_types=1);

use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\SeriesRun;

/**
 * The line of each run that changes the file names of a series, or its `.plexmatch` file, and has not
 * ended, on the series' Episode Matching card, on its Order tab, and in the answer of a dialog that
 * just started one. The line names its run in `data-card-run`, and app/review-matches-refill draws
 * the card again when that run ends. The box around it draws nothing while it is empty, so no blank
 * stands around the lines.
 *
 * @var list<SeriesRun> $seriesRuns
 */
?>
<?php foreach ($seriesRuns as $seriesRun): ?><?= InlineStatus::html($seriesRun->sentence(), small: true, attributes: ['role' => 'status', 'data-card-run' => (string) $seriesRun->jobId], busy: true) ?><?php endforeach; ?>