<?php
declare(strict_types=1);

use App\Core\Utils\ImportLimit;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * A preset builder's Import: a preset's file or its link on the preset website, which Review… opens in
 * the review. `app/preset-check` fills the problem and shows the notes for the link pasted, a preset's or
 * a collection's.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
$importId = ViewEscape::escape($builderKind) . '-builder-import';
$host = ViewEscape::escape(OnlinePresetClient::HOST);
?>
<div class="shared-builder-import preset-review-paste">
    <div class="field">
        <label class="field-label" for="<?= $importId ?>-textarea">A Preset’s File or Link</label>
        <textarea id="<?= $importId ?>-textarea" class="shared-builder-io-textarea preset-review-paste-box" rows="4"
                  spellcheck="false" autocomplete="off" data-action-input="builder.import-input"></textarea>
        <p class="field-help"><?= OptionName::html('Load from File') ?>… takes a downloaded file. A link is the preset’s page on <?= $host ?>.
            <span class="shared-builder-io-file-name" id="<?= $importId ?>-file-name"></span></p>
    </div>
    <input type="file" id="<?= $importId ?>-file" accept="application/json,.json" data-most-bytes="<?= ImportLimit::MOST_BYTES ?>" hidden>
    <div id="<?= $importId ?>-problem" class="preset-review-problem" role="status" hidden></div>
    <div id="<?= $importId ?>-about" class="preset-review-about" hidden>
        <div class="card card--sm preset-review-note" data-link-kind="preset">
            <h5>A Preset’s Link</h5>
            <p>Review asks the website for this one preset and shows what it does before anything is saved. It works even when online presets are turned off.</p>
        </div>
        <div class="card card--sm preset-review-note" data-link-kind="preset">
            <h5>Sent to My Tabularr</h5>
            <p>The Send to My Tabularr button on the website opens this same review on this server. The website keeps this server’s address in your browser and never sees it.</p>
        </div>
        <div class="card card--sm preset-review-note" data-link-kind="collection" hidden>
            <h5>A Collection’s Link</h5>
            <p>Review asks the website for this one collection and shows each of its presets before anything is saved. It works even when online presets are turned off.</p>
        </div>
        <div class="card card--sm preset-review-note" data-link-kind="collection" hidden>
            <h5>Sent with Send All</h5>
            <p>The Send All to My Tabularr button on the website opens this same review on this server. The website keeps this server’s address in your browser and never sees it.</p>
        </div>
    </div>
    <?= InlineStatus::html('', attributes: ['id' => $importId . '-status', 'role' => 'status', 'aria-live' => 'polite'], extra: 'shared-builder-io-status') ?>
</div>
