<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HeldLibrariesLink;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MediaLocationReviewPresenter;
use App\Web\Presenters\NoBreakText;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The answer to the Change Location dialog's Next, which `MediaLocationController` renders.
 * A move that cannot run is only its reasons, shown under the Locations fields. A move that
 * can run is the Review step, and it carries `data-media-location-ready` with its two
 * locations and its library scope, which `app/settings-media-location` opens Review on.
 *
 * @var MediaLocationMovePreview|null $preview The preview, or null when `$error` says why there is none.
 * @var string $error Why the two locations describe no move, or empty.
 */

$preview = ($preview ?? null) instanceof MediaLocationMovePreview ? $preview : null;
$error = is_string($error ?? null) ? $error : '';

if ($preview === null) {
    ?>
    <?= Callout::open(CalloutTone::Danger, Icon::ErrorAlert, small: true, break: true, attributes: ['role' => 'alert']) ?><span><?= ViewEscape::escape($error !== '' ? $error : 'The preview could not be read.') ?></span>
    <?= Callout::close() ?>
    <?php
    return;
}

if (!$preview->canRun()) {
    ?>
    <?= Callout::open(CalloutTone::Danger, Icon::ErrorAlert, small: true, break: true, attributes: ['role' => 'alert']) ?>
        <div class="callout-body">
            <p class="media-location-heading">The paths cannot be updated</p>
            <ul class="media-location-list">
                <?php foreach ($preview->refusals as $refusal): ?>
                    <li><?= HeldLibrariesLink::html($refusal) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?= Callout::close() ?>
    <?php
    return;
}

$move = $preview->move;
$review = MediaLocationReviewPresenter::present($preview);
$sampleShort = $preview->sampled > 0 && $preview->sampleMatches * 100 < $preview->sampled * MediaLocationMover::SAMPLE_MATCH_PERCENT;
$hasChecks = $preview->sampled > 0 || $preview->hazards !== [] || $preview->disabledConnections !== [];
?>
<div class="media-location-preview">
    <dl class="media-location-route">
        <div class="media-location-route__end"><dt>Current Location</dt><dd><?= ViewEscape::escape($move->oldPrefix) ?></dd></div>
        <?= Icon::ChangedTo->html() ?>
        <div class="media-location-route__end"><dt>New Location</dt><dd><?= ViewEscape::escape($move->newPrefix) ?></dd></div>
    </dl>

    <section class="media-location-section" aria-labelledby="media-location-moves-title">
        <h3 class="media-location-heading" id="media-location-moves-title">Records to Update</h3>
        <?php if ($review['tiles'] === []): ?>
            <p>Nothing in the index lies under this location.</p>
        <?php else: ?>
            <dl class="media-location-tiles">
                <?php foreach ($review['tiles'] as $tile): ?>
                    <div class="stat-tile"><dt class="stat-tile__label"><?= ViewEscape::escape($tile['label']) ?></dt><dd class="stat-tile__value"><?= ViewEscape::escape($tile['value']) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($review['others'] !== ''): ?>
                <p class="field-help"><?= ViewEscape::escape($review['others']) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if ($hasChecks): ?>
        <section class="media-location-section" aria-labelledby="media-location-checks-title">
            <h3 class="media-location-heading" id="media-location-checks-title">Checks</h3>
            <ul class="media-location-checks">
                <?php if ($preview->sampled > 0): ?>
                    <li class="media-location-check <?= $sampleShort ? 'media-location-check--warning' : 'media-location-check--success' ?>">
                        <?= $sampleShort ? Icon::StatusWarning->html() : Icon::StatusSuccess->html() ?>
                        <div>
                            <?= NoBreakText::html(ViewEscape::escape(sprintf(
                                '%s of %s sampled files are at the new location with the size and modified time the index holds.',
                                CountFormatter::format($preview->sampleMatches),
                                CountFormatter::format($preview->sampled),
                            ))) ?>
                            <?php if ($preview->sampleMisses !== []): ?>
                                <p class="field-help">Missing or changed at the new location:</p>
                                <ul class="media-location-misses">
                                    <?php foreach ($preview->sampleMisses as $miss): ?>
                                        <li><code><?= ViewEscape::escape($miss) ?></code></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endif; ?>
                <?php foreach ($preview->hazards as $hazard): ?>
                    <li class="media-location-check media-location-check--warning"><?= Icon::StatusWarning->html() ?><div><?= NoBreakText::html(ViewEscape::escape($hazard)) ?></div></li>
                <?php endforeach; ?>
                <?php foreach ($preview->disabledConnections as $name): ?>
                    <li class="media-location-check media-location-check--info"><?= Icon::StatusInfo->html() ?><div><?= NoBreakText::html(ViewEscape::escape(sprintf('%s is disabled, so its new mapping cannot be tested until it is turned on.', $name))) ?></div></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($review['changes'] !== []): ?>
        <section class="media-location-section" aria-labelledby="media-location-settings-title">
            <h3 class="media-location-heading" id="media-location-settings-title">Setting Changes</h3>
            <ul class="media-location-changes">
                <?php foreach ($review['changes'] as $change): ?>
                    <li>
                        <?= NoBreakText::html(ViewEscape::escape($change['text'])) ?>
                        <?php if ($change['subjects'] !== []): ?>
                            <span class="settings-item-row">
                                <?php foreach ($change['subjects'] as $subject): ?><?= Badge::html($subject) ?><?php endforeach; ?>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($review['libraryPaths'] !== []): ?>
        <details class="reference-disclosure media-location-paths">
            <summary><span class="parts parts--inline"><?= LineParts::htmlOf(['Library Paths', Badge::html(CountFormatter::format(count($review['libraryPaths'])), small: true)]) ?></span></summary>
            <p class="field-help"><?= ViewEscape::escape(sprintf('Each library path keeps its folder under %s.', $move->newPrefix)) ?></p>
            <ul class="media-location-path-names">
                <?php foreach ($review['libraryPaths'] as $libraryPath): ?>
                    <li<?= ValueTitle::attribute($libraryPath['title']) ?>><?= ViewEscape::name($libraryPath['name']) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>

    <div hidden data-media-location-ready
         data-old-prefix="<?= ViewEscape::escape($move->oldPrefix) ?>"
         data-new-prefix="<?= ViewEscape::escape($move->newPrefix) ?>"
         data-library-id="<?= (int) $move->libraryId ?>"></div>
</div>
