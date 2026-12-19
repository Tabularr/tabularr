<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;

/**
 * The status line the Performance section's Recalculate Now button swaps into its
 * `.dir-status` slot.
 *
 * @var string $message What the launch did, from LibraryStatsController.
 * @var bool $failed Whether no recalculation runs.
 */
$failed = (bool) ($failed ?? false);
?>
<?php if ($failed): ?>
    <span class="dir-status--error"><i class="<?= Icon::StatusNegative->classes() ?>"></i> <?= OptionName::marked($message) ?></span>
<?php else: ?>
    <span class="dir-status--ok"><i class="<?= Icon::ActionSucceeded->classes() ?>"></i> <?= OptionName::marked($message) ?></span>
<?php endif; ?>
