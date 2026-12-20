<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * Explains why a worktree's preview leaves the main checkout's database copy alone.
 *
 * @var string $message
 */
$message = Cast::toString($message ?? 'This preview leaves the shared database copy alone.');
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title">This preview leaves the shared database copy alone</h1>
    <p class="gate-lead"><?= ViewEscape::escape(AppVersion::NAME); ?> has paused before opening the database or starting background work, so the database copy and its backups stay as they are.</p>
    <p class="gate-error-label">What to Do</p>
    <pre class="gate-error"><?= OptionName::marked($message) ?></pre>
</div>
