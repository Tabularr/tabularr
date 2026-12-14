<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\MediaInfo\DetailedMediaInfoMode;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;
use App\Web\Templating\AssetVersionStamp;

/**
 * The First Scan step: what the first scan covers and what shows first, with the hard-drive
 * robot on their left at 220 pixels, as the step was laid out in 634ba440f9. The figures load after the step paints, because each
 * media server is asked for its counts, and until then each tile shows the logo's loading
 * grid and says what it counts.
 *
 * On a first run it also says what Later means: nothing scans the new libraries until a person
 * presses Start First Scan.
 *
 * Below them, Detailed MediaInfo chooses when each file's detailed read happens, as three cards
 * that post to the Scanning page's save, and Start Scan saves the choice before it queues the scan.
 *
 * @var SetupStep $step
 * @var bool $firstRun Whether this is the first run, whose foot offers Later.
 * @var DetailedMediaInfoMode $detailedMediaInfo The choice the settings hold.
 * @var bool|null $showIllustrations Settings → General → Illustrations, a template global.
 * @var string $appsNeeded What the work of an app needs while no media manager or media server is
 *      connected, or '', in which case the metadata providers are named where the apps would be
 * @var string $metadataProviders The metadata providers by name, such as "TVDB and TMDB"
 */
$appsNeeded ??= '';
// Who sends titles and posters: the person's apps, or with none the metadata providers by name.
$senders = $appsNeeded === '' ? 'your apps' : ($metadataProviders ?? '');
$robotUrl = ($showIllustrations ?? true) ? SettingsRegistry::randomIllustrationUrl('setup_summary') : '';
?>
<div class="setup-stack">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p><?= $step->stepLeadHtml() ?></p>
        </div>
    </div>
    <div class="setup-scan<?= $robotUrl === '' ? ' setup-scan--plain' : '' ?>">
        <?php if ($robotUrl !== ''): ?>
            <img class="setup-scan__robot" src="<?= ViewEscape::escape(AssetVersionStamp::fromServer()->url($robotUrl)) ?>" alt="" aria-hidden="true" width="220" height="132">
        <?php endif; ?>
        <div class="setup-stack">
            <?php // A count that is not answered says so in place of the tiles, which setup.js writes.?>
            <div class="setup-tiles" hx-get="/setup/first-scan/estimate" hx-trigger="load" hx-swap="outerHTML" aria-busy="true" data-setup-estimate>
                <?php foreach (['Libraries' => 'Counting the new libraries and their folders', 'Files' => $appsNeeded === '' ? 'Asking your media servers for their file counts' : 'Counting the files in the new folders'] as $label => $counting): ?>
                    <div class="stat-tile stat-tile--loading" role="status"><span class="stat-tile__value"><?= Spinner::html(large: true) ?></span><span class="stat-tile__label"><?= ViewEscape::escape($label) ?></span><span class="stat-tile__caption"><?= ViewEscape::escape($counting) ?></span></div>
                <?php endforeach; ?>
            </div>
            <ol class="setup-order">
                <li><span class="setup-order__when">First</span><span>Files appear in the <?= OptionName::html('Media Table') ?>, folder by folder, with their sizes and the names of their folders.</span></li>
                <li><span class="setup-order__when">Next</span><span>Tracks and languages fill in as MediaInfo reads each file, and <?= ViewEscape::escape($senders) ?> send titles and posters meanwhile.</span></li>
                <li><span class="setup-order__when">By the end</span><span>Titles, years, and the rest of what <?= ViewEscape::escape($senders) ?> know are in, and the libraries show their totals.</span></li>
            </ol>
            <?php // One paragraph, because the stack's gap would set the second sentence apart as a section of its own.?>
            <p class="field-help">You can use Tabularr while it scans. Closing this page does not stop the scan.<?php if ($firstRun): ?>
                If you choose <?= OptionName::html('Later') ?>, Tabularr scans nothing in these libraries, on a schedule or after a change, until you press the <?= OptionName::html('Start First Scan') ?> button on the <?= OptionName::html('Media Table') ?> or on the <?= OptionName::html('Libraries') ?> page in <?= OptionName::html('Settings') ?>.<?php endif; ?></p>
        </div>
    </div>
    <form class="setup-stack" data-setup-form data-save-url="/settings/scanning/save">
        <section class="setup-section">
            <h3 class="setup-section__title" id="setup-detailed-mediainfo">Detailed MediaInfo</h3>
            <p class="setup-section__desc">A fast scan is several times faster. But for some video files it leaves a few audio and video details empty or wrong until Tabularr reads the <?= OptionName::html('Detailed MediaInfo') ?> of the file.</p>
            <div class="setup-options" role="radiogroup" aria-labelledby="setup-detailed-mediainfo">
                <?php foreach (DetailedMediaInfoMode::cases() as $mode): ?>
                    <label class="choice-card choice-card--with-desc choice-card--roomy">
                        <input type="radio" name="<?= ViewEscape::escape(DetailedMediaInfoMode::SETTING) ?>" value="<?= ViewEscape::escape($mode->value) ?>"<?= $mode === $detailedMediaInfo ? ' checked' : '' ?>>
                        <span class="choice-card__body">
                            <span class="icon-tile icon-tile--sm" aria-hidden="true"><?php if ($mode === DetailedMediaInfoMode::Automatic): ?><?= Icon::AutomaticRule->html() ?><?php elseif ($mode === DetailedMediaInfoMode::Never): ?><?= Icon::ScanningPage->html() ?><?php else: ?><?= Icon::Search->html() ?><?php endif; ?></span>
                            <span class="setup-option__text">
                                <span class="choice-card__title"><span class="parts parts--inline"><?= LineParts::htmlOf([ViewEscape::escape($mode->label()), $mode === DetailedMediaInfoMode::Automatic ? Badge::html('Recommended', BadgeTone::Accent) : '']) ?></span></span>
                                <?php [$before, $after] = array_pad(explode(DetailedMediaInfoMode::SLOWDOWN, $mode->description(), 2), 2, null); ?>
                                <span class="choice-card__desc"><?= ViewEscape::escape($before) ?><?php if ($after !== null): ?><strong><?= ViewEscape::escape(DetailedMediaInfoMode::SLOWDOWN) ?></strong><?= ViewEscape::escape($after) ?><?php endif; ?></span>
                            </span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <details class="reference-disclosure" data-fast-read-differences>
                <summary>What a Fast Read Can Get Wrong</summary>
                <?php include __DIR__ . '/../mediainfo-fast-differences.php'; ?>
            </details>
        </section>
    </form>
</div>
