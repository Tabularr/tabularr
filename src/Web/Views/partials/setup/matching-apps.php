<?php
declare(strict_types=1);

use App\Core\Utils\ListWords;
use App\Web\Presenters\Brand;
use App\Web\Presenters\Logo;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\MatchingSettings;

/**
 * The comparison's cards: one card per question, with a line for each app that says where the
 * app answers it.
 *
 * The apps the person connected and Tabularr show at once, and a button shows the lines of the
 * other apps in every card. The step's apps answer draws the cards again out of band, so an app
 * connected in this step moves to the lines that show at once.
 *
 * @var list<string> $connectedTypes The type of each connected app.
 * @var bool $outOfBand Whether the cards replace the ones on the page, beside another answer.
 */
$apps = MatchingSettings::apps();
$shown = MatchingSettings::shown($connectedTypes);
$showOthers = 'Show ' . ListWords::joined(array_map(static fn(string $key): string => $apps[$key], $shown['others'])) . ' Too';
?>
<div id="setup-match" class="setup-match"<?= $outOfBand ? ' hx-swap-oob="true"' : '' ?>>
    <?php if ($shown['others'] !== []): ?>
        <button type="button" class="btn btn--ghost btn--sm setup-match__more" data-action="setup.match-other-apps" aria-expanded="false"
                data-label-more="<?= ViewEscape::escape($showOthers) ?>" data-label-fewer="Show Only Your Apps"><?= ViewEscape::escape($showOthers) ?></button>
    <?php endif; ?>
    <?php foreach (MatchingSettings::rows() as $row): ?>
        <section class="card card--sm">
            <h4 class="setup-match__question"><?= ViewEscape::escape($row['question']) ?></h4>
            <dl class="setup-match__apps">
                <?php foreach ($apps as $key => $name): ?>
                    <div class="setup-match__app"<?= in_array($key, $shown['others'], true) ? ' data-setup-match-other hidden' : '' ?>>
                        <dt class="setup-match__name">
                            <?php // Tabularr is no connection type, so its mark is the app icon, which setup.css names.?>
                            <?php if ($key === MatchingSettings::TABULARR): ?>
                                <?= Brand::logoHtml('setup-match__logo setup-match__logo--tabularr', named: false) ?>
                            <?php else: ?>
                                <?= Logo::html($key, class: 'setup-match__logo') ?>
                            <?php endif; ?>
                            <?= ViewEscape::escape($name) ?>
                        </dt>
                        <dd class="setup-match__where"><?= ViewEscape::escape($row[$key]) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>
    <?php endforeach; ?>
</div>
