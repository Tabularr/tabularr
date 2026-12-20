<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Explains to a visitor who has no session yet that the disk holding Tabularr's data is full, so
 * no session can be started for them, and what to do.
 *
 * @var string $message
 */
$message = Cast::toString($message ?? '');
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title">The disk that holds <?= ViewEscape::escape(AppVersion::NAME); ?>'s data is full</h1>
    <p class="gate-lead"><?= ViewEscape::escape(AppVersion::NAME); ?> cannot start a session for you, because it cannot write a file on that disk.</p>
    <p class="gate-error-label">What to Do</p>
    <pre class="gate-error"><?= OptionName::marked($message) ?></pre>
</div>
