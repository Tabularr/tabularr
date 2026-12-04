<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Setup\SetupStep;

/**
 * The line at a step's foot that names the settings pages holding its values.
 *
 * @var SetupStep $step
 */
$places = $step->laterPlaces();
$last = count($places) - 1;
?>
<?php if ($places !== []): ?>
    <p class="setup-later"><?= Icon::Settings->html() ?><span>Change this later here in <?= OptionName::html('Setup') ?>, or in <?php foreach ($places as $at => $place): ?><?= $at === 0 ? '' : ($last > 1 ? ', ' : ' ') . ($at === $last ? 'and ' : '') ?><?= AppLink::html($place) ?><?php endforeach; ?>.</span></p>
<?php endif; ?>
