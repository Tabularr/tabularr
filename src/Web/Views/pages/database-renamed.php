<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Explains that the database directory holds the database under its old file name alone.
 *
 * @var string $message
 */
$message = Cast::toString($message ?? 'The database file needs its new name.');
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title">The database file needs its new name</h1>
    <p class="gate-lead"><?= ViewEscape::escape(AppVersion::NAME); ?> has paused before opening the database or starting background work.</p>
    <p class="gate-error-label">What to Do</p>
    <pre class="gate-error"><?= OptionName::marked($message) ?></pre>
</div>
