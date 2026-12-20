<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Explains why this build cannot open config.json.
 *
 * @var string $message
 */
$message = Cast::toString($message ?? 'This build cannot read config.json.');
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title">This version of Tabularr cannot read the configuration</h1>
    <p class="gate-lead"><?= ViewEscape::escape(AppVersion::NAME); ?> has paused before opening the database or starting background work.</p>
    <p class="gate-error-label">What to Do</p>
    <pre class="gate-error"><?= OptionName::marked($message) ?></pre>
</div>
