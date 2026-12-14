<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;

/**
 * Where Tabularr and the apps beside it each decide names, numbers, and language, closed until
 * it is opened. It changes nothing and reads no app.
 *
 * @var list<string> $connectedTypes The type of each connected app, whose lines show at once.
 * @var string|null $appsNeeded What the work of an app needs while no media manager or media server is connected, or '', from the Connections step
 */
$outOfBand = false;
?>
<details class="reference-disclosure">
    <summary><?= ($appsNeeded ?? '') === '' ? 'Compare with the Settings of Your Other Apps' : 'Compare with the Settings of Other Apps' ?></summary>
    <p class="setup-section__desc">Each app looks titles up for itself, so a choice in one does not reach the others. Each question below names the setting in each app that answers it, and where to find that setting.</p>
    <?php include __DIR__ . '/matching-apps.php'; ?>
    <p class="setup-section__desc">Tabularr's settings apply to every title on <?= AppLink::html(SettingsDestination::Metadata) ?>, to one library path in the path's dialog on <?= AppLink::html(SettingsDestination::Libraries) ?>, and to one title with <?= OptionName::html('Title Metadata Choices') ?> under <?= OptionName::html('Edit') ?> in the title's menu in the <?= OptionName::html('Media Table') ?>. The setting closest to the title wins. The guide Names and episode numbers in each app in <?= AppLink::html(AppDestination::Help) ?> explains each of them.</p>
</details>
