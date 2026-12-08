<?php
declare(strict_types=1);

use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;

/**
 * The First Scan step's buttons in its foot: Next alone once every library has had its first
 * scan, or Later and Start Scan before that. While a first scan runs or waits, Start Scan is
 * off with a spinner and says Scan Running, so a person who comes back to the step cannot
 * start a second one. The buttons draw themselves again from `/setup/first-scan/actions` when a
 * scan starts or ends and when the page's live connection opens, as
 * {@see SetupStep::SCAN_TRIGGER} lists, so Start Scan is on again once a scan ended without
 * finishing, and Next stands alone once it finished.
 *
 * @var bool $firstRun
 * @var string $returnTo The page that opened Setup, or ''.
 * @var bool $scanFinished Whether every library has had its first scan.
 * @var bool $scanRunning Whether a first scan runs or waits.
 */
$next = SetupStep::Summary;
$query = (string) parse_url($next->url($firstRun, $returnTo), PHP_URL_QUERY);
$refreshUrl = '/setup/first-scan/actions' . ($query === '' ? '' : '?' . $query);
?>
<span id="setup-first-scan-actions" class="setup-page__actions" data-live-morph hx-get="<?= ViewEscape::escape($refreshUrl) ?>" hx-target="this" hx-disinherit="hx-target" hx-trigger="<?= ViewEscape::escape(SetupStep::SCAN_TRIGGER) ?>" hx-swap="outerHTML">
    <?php if ($scanFinished): ?>
        <?php // Every library has had its first scan, so there is nothing left to start.?>
        <a class="btn btn--primary" href="<?= ViewEscape::escape($next->url($firstRun, $returnTo)) ?>" data-setup-leave>Next</a>
    <?php else: ?>
        <a class="btn btn--ghost" href="<?= ViewEscape::escape($next->url($firstRun, $returnTo)) ?>" data-setup-leave><?= $firstRun ? 'Later' : 'Next' ?></a>
        <?php if ($scanRunning): ?>
            <button type="button" class="btn btn--primary" disabled aria-busy="true"><?= Spinner::html() ?> Scan Running</button>
        <?php else: ?>
            <button type="button" class="btn btn--primary" data-action="setup.start-scan" data-start-url="/setup/first-scan/start" data-next-url="<?= ViewEscape::escape($next->url($firstRun, $returnTo)) ?>">Start Scan</button>
        <?php endif; ?>
    <?php endif; ?>
</span>
