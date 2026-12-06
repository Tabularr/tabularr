<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The page a browser gets when the app failed before it could serve anything.
 *
 * It names no exception, because the reader may be anyone who can reach the server. The
 * log it points to holds the details. It renders through layout-gate.php and reads nothing
 * but its own variables, because whatever failed may be anything the app has.
 *
 * @var string $logPath
 */
$logPath = Cast::toString($logPath ?? '');
// $showHostPath, because the log lives on the machine running the app.
require __DIR__ . '/../partials/_path-display.php';
/** @var callable(string): string $showHostPath */
$name = ViewEscape::escape(AppVersion::NAME);
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title"><?= $name ?> could not start</h1>
    <p class="gate-lead">
        Something failed while <?= $name ?> was starting, before it could show the page you opened.
        The error was written to the log, and loading the page again tries to start <?= $name ?> again.
    </p>

    <div class="gate-next">
        <h2 class="gate-next-title">What to Do</h2>
        <ol class="gate-steps">
            <li>Load the page again. A failure while Tabularr was still starting may already be gone.</li>
            <li>If this page comes back, restart <?= $name ?>.</li>
            <li>If it comes back after the restart too, read the last lines of the log on the computer <?= $name ?> runs on, which name the cause.</li>
        </ol>
        <div class="gate-actions">
            <a class="btn btn--primary" href="/">Try Again</a>
        </div>
    </div>

    <?php if ($logPath !== ''): ?>
        <p class="gate-foot">The details are in <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code>.</p>
    <?php endif; ?>
</div>
