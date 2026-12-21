<?php
declare(strict_types=1);

/**
 * The "install these for me" card under Tool Status on Settings → Media Tools.
 *
 * One row per package rather than per binary. A user installs FFmpeg and gets ffprobe
 * with it, so a per-binary list would offer a download per program and report two of them
 * missing after a successful install. On Windows there is a row for every package, and on
 * Linux and macOS, where the package manager provides the media tools, a row for dovi_tool
 * and one for the speech language model below the callout that says so.
 *
 * The whole card is the HTMX refresh target (`#managed-tools-list`, `innerHTML`), so an
 * install that finishes re-renders this and nothing else. In particular it does not
 * re-swap the six path inputs above, which would drop their typing.
 *
 * Variables injected by SettingsToolsController:
 *
 * @param bool $supported Whether this platform has pinned downloads of the media tools (Windows).
 * @param list<array<string, mixed>> $rows One per package Tabularr installs here; see managedToolRows().
 * @param bool $anythingMissing Whether the "install everything missing" button has work.
 * @param InstallInstruction|null $instruction What installs the packages that do not run, where this app does not install tools, or null when all run.
 * @param list<string> $emptyPrograms The labels of the programs that are there and empty, as an antivirus leaves one it removed.
 * @param InstallInstruction|null $reinstallInstruction What installs again the packages whose programs are only emptied, or null.
 * @param list<array<string, mixed>> $ocrRows Tesseract's row and the other subtitle languages' row, which every system shows; see ocrRows().
 */

use App\Core\Process\ToolAvailability;
use App\Core\Utils\Cast;
use App\Tools\Provisioning\InstallInstruction;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\InstallInstructionPresenter;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

$supported = !empty($supported ?? false);
/** @var list<array<string, mixed>> $rows */
$rows = is_array($rows ?? null) ? $rows : [];
$anythingMissing = !empty($anythingMissing ?? false);
$offersOwnCopy = false;
$instruction = ($instruction ?? null) instanceof InstallInstruction ? $instruction : null;
/** @var list<string> $emptyPrograms */
$emptyPrograms = is_array($emptyPrograms ?? null) ? $emptyPrograms : [];
$reinstallInstruction = ($reinstallInstruction ?? null) instanceof InstallInstruction ? $reinstallInstruction : null;
/** @var list<array<string, mixed>> $ocrRows */
$ocrRows = is_array($ocrRows ?? null) ? $ocrRows : [];
?>
<?php if (!$supported): ?>
    <?php
    // A callout rather than prose. This is the answer to "why is there no Install button
    // here", and it names the command to run instead. That is a notice about how the
    // section behaves on this platform, which is what the callout treatment is for. As a
    // paragraph it reads like more of the description above it. Alone it explains how the
    // platform works, so it is a tip the person can hide, but with the command to run it says
    // what to do now and stays.
    $toolsTip = $instruction === null && $reinstallInstruction === null ? HelpTip::ToolsPlatformCopies : null;
    ?>
    <?php if ($toolsTip === null || HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::ToolsPlatformCopies)): ?>
    <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, tip: $toolsTip) ?>
        <span>
            On this platform, FFmpeg, MediaInfo, and MKVToolNix come from the system or the
            container image, which updates them, so Tabularr does not keep private copies of them.
            <?php if ($instruction !== null): ?>
                <?= InstallInstructionPresenter::html($instruction) ?>
            <?php endif; ?>
            <?php if ($emptyPrograms !== [] && $reinstallInstruction !== null): ?>
                <?= OptionName::marked(ToolAvailability::emptyProgramsSentence($emptyPrograms)) ?>
                <?= InstallInstructionPresenter::html($reinstallInstruction) ?>
            <?php endif; ?>
        </span>
    <?= Callout::close() ?>
    <?php endif; ?>
<?php endif; ?>
<?php if ($rows !== []): ?>
    <div class="settings-list">
        <?php foreach ($rows as $row): ?>
            <?php
            $label = Cast::toString($row['label'] ?? '');
            $package = Cast::toString($row['package'] ?? '');
            $state = Cast::toString($row['state'] ?? '');
            $version = Cast::toString($row['version'] ?? '');
            $availableVersion = Cast::toString($row['availableVersion'] ?? '');
            $resolvedPath = Cast::toString($row['resolvedPath'] ?? '');
            $missing = Cast::toString($row['missing'] ?? '');
            $empty = Cast::toStringList($row['empty'] ?? [], dropEmpty: true);
            $runnable = !empty($row['runnable'] ?? false);
            $actionable = !empty($row['actionable'] ?? false);
            $providedBySystem = !empty($row['providedBySystem'] ?? false);
            // What an install that stopped left, because a person who pays for the traffic or waits hours wants to know that it is not lost.
            $downloaded = Cast::toString($row['downloaded'] ?? '');
            // dovi_tool or the speech language model, which only one task needs, so a machine without it lacks nothing.
            $optionalPackage = !empty($row['optional'] ?? false);

            // One status rather than two badges arguing with each other, and it names the
            // copy that runs. A custom path or a copy on PATH runs beside the app's own.
            //
            // The path is the status chip's tooltip rather than a line of its own, because the
            // External tools fields immediately above this card already print the resolved path
            // of every binary.
            $runsFrom = $resolvedPath !== '' ? ['data-tooltip' => 'Runs from ' . $resolvedPath] : [];
            $badges = [];
            if (!$runnable && $optionalPackage && $empty === []) {
                $badges[] = [BadgeTone::Info, Icon::StatusInfo, 'Not installed', []];
            } elseif (!$runnable) {
                $badges[] = [BadgeTone::Warning, Icon::StatusWarning, 'Not available', $runsFrom];
            } elseif (empty($row['runsManagedCopy'] ?? false)) {
                $badges[] = [BadgeTone::Success, Icon::ActionSucceeded, 'Ready, your own copy', $runsFrom];
            } else {
                // The number is the tool's version, so it stands in the right-hand column, where it cannot read as Tabularr's own.
                $badges[] = [BadgeTone::Success, Icon::ActionSucceeded, 'Ready, installed by Tabularr', $runsFrom];
            }
            if ($state === 'update-available') {
                $badges[] = [BadgeTone::Info, Icon::StatusInfo, 'Update to ' . $availableVersion, []];
            }

            // The button's wording turns on runnability, which ToolInstallState does not
            // know about. With a working system copy, "Install" reads as an instruction,
            // where what is meant is an offer nobody has to take.
            $optional = $runnable && $providedBySystem;
            $offersOwnCopy = $offersOwnCopy || ($actionable && $optional);
            $actionLabel = $optional
                    ? 'Install Own Copy'
                    : Cast::toString($row['actionLabel'] ?? 'Install');
            ?>
            <div class="settings-row" data-tool-package="<?= ViewEscape::escape($package) ?>" data-tool-state="<?= ViewEscape::escape($state) ?>">
                <div class="settings-row-key">
                    <span class="settings-row-heading">
                        <strong><?= ViewEscape::escape($label) ?></strong>
                        <?php foreach ($badges as [$badgeTone, $badgeIcon, $badgeText, $badgeAttributes]): ?>
                            <?= Badge::html($badgeText, $badgeTone, icon: $badgeIcon, attributes: $badgeAttributes) ?>
                        <?php endforeach; ?>
                    </span>
                    <?php if (!$runnable && $empty !== []): ?>
                        <?php /* A program an antivirus emptied is there, so it is not among the programs Tabularr cannot find. */ ?>
                        <span class="settings-row-desc"><?= OptionName::marked(ToolAvailability::emptyProgramsSentence($empty)) ?></span>
                    <?php endif; ?>
                    <?php if ($optionalPackage && !$runnable && $empty === []): ?>
                        <span class="settings-row-desc"><?= OptionName::marked(Cast::toString($row['optionalPurpose'] ?? '')) ?></span>
                    <?php elseif (!$runnable && $missing !== ''): ?>
                        <?php /* What is missing is a sentence under the name rather than words in the chip, because a chip holds a short label. */ ?>
                        <span class="settings-row-desc">Tabularr cannot find these programs: <?= ViewEscape::escape($missing) ?>.</span>
                    <?php endif; ?>
                    <?php if ($actionable && $optional): ?>
                        <?php /* The offer reads as a line in the row rather than as a hover on the
                                 button. A reader whose own copy already works has no reason to
                                 point at a button they were not going to press. */ ?>
                        <span class="settings-row-desc">Optional. Downloads the build Tabularr pins and uses that instead of the copy already on this machine. A custom executable path still comes first.</span>
                    <?php endif; ?>
                    <?php if ($actionable && $downloaded !== ''): ?>
                        <span class="settings-row-desc" data-tool-downloaded><?= $downloaded === Cast::toString($row['size'] ?? '') ? 'All ' : ViewEscape::escape($downloaded) . ' of ' ?><?= ViewEscape::escape(Cast::toString($row['size'] ?? '')) ?> is downloaded already, and <?= OptionName::html($actionLabel) ?> goes on from there.</span>
                    <?php endif; ?>
                </div>
                <div class="settings-row-value settings-row-value--stack managed-tool-actions">
                    <?php if ($actionable && $version !== ''): ?>
                        <span class="settings-row-desc">Version <?= ViewEscape::escape($version) ?></span>
                    <?php endif; ?>
                    <?php if ($actionable): ?>
                        <button type="button"
                                class="btn tool-install-btn"
                                data-tool-install="<?= ViewEscape::escape($package) ?>"
                                hx-post="/partials/settings/install-tool"
                                hx-vals="<?= ViewEscape::jsonAttribute(['package' => $package]) ?>"
                                hx-target="#managed-tools-status"
                                hx-swap="outerHTML">
                            <?= ViewEscape::escape($actionLabel) ?>
                        </button>
                    <?php elseif ($version !== ''): ?>
                        <span class="settings-row-desc">Version <?= ViewEscape::escape($version) ?>, up to date.</span>
                    <?php else: ?>
                        <span class="settings-row-desc">Up to date.</span>
                    <?php endif; ?>
                    <span class="managed-tool-links">
                        <?php if ($actionable): ?>
                            <span class="settings-row-desc"><?= ViewEscape::escape(Cast::toString($row['size'] ?? '')) ?></span>
                        <?php endif; ?>
                        <a class="tool-download-link"
                           href="<?= ViewEscape::escape(Cast::toString($row['homepageUrl'] ?? '')) ?>"
                           target="_blank" rel="noopener noreferrer">Project page</a>
                    </span>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($supported): ?>
    <div class="settings-tools">
        <?php
        // "Install all" is the button for a box with none of the three. It posts an empty
        // package, which the task reads as all of them, and it is offered even when some
        // are present because the installer no-ops the ones that are.
        //
        // Hidden once nothing is missing, which is not the same as "no row offers
        // Install". A package the user installed themselves still offers one, because
        // replacing it with a managed copy is a thing they are allowed to ask for. The
        // all-run skips those, so leaving the button up would promise to install
        // everything missing and then do nothing.
        ?>
        <?php if ($anythingMissing): ?>
            <button type="button"
                    class="btn tool-install-btn"
                    data-tool-install=""
                    hx-post="/partials/settings/install-tool"
                    hx-vals='{"package":""}'
                    hx-target="#managed-tools-status"
                    hx-swap="outerHTML">
                Install Everything Missing
            </button>
        <?php else: ?>
            <p class="settings-section-desc">
                FFmpeg, MediaInfo, and MKVToolNix are available.<?= $offersOwnCopy ? ' The install buttons above replace your own copy with the build Tabularr pins.' : '' ?>

            </p>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($ocrRows !== []): ?>
    <?php /* Tesseract and its language models, apart from the media tools, because Install Everything
             Missing and the sentence about replacing your own copy speak of the media tools alone. */ ?>
    <div class="settings-list">
        <?php foreach ($ocrRows as $ocrRow): ?>
            <?php
            // Tesseract's program comes from the system everywhere, so its row says how to install it,
            // and its button and the other languages' button download language models.
            $package = Cast::toString($ocrRow['package'] ?? '');
            $badge = is_array($ocrRow['badge'] ?? null) ? $ocrRow['badge'] : [];
            [$badgeTone, $badgeIcon, $badgeText, $badgeAttributes] = $badge + [BadgeTone::Info, null, '', []];
            $ocrInstruction = ($ocrRow['instruction'] ?? null) instanceof InstallInstruction ? $ocrRow['instruction'] : null;
            $ocrDesc = Cast::toString($ocrRow['desc'] ?? '');
            $ocrActionable = !empty($ocrRow['actionable'] ?? false);
            $ocrVersion = Cast::toString($ocrRow['version'] ?? '');
            $ocrDownloaded = Cast::toString($ocrRow['downloaded'] ?? '');
            ?>
            <div class="settings-row" data-tool-package="<?= ViewEscape::escape($package) ?>">
                <div class="settings-row-key">
                    <span class="settings-row-heading">
                        <strong><?= ViewEscape::escape(Cast::toString($ocrRow['label'] ?? '')) ?></strong>
                        <?php if ($badgeTone instanceof BadgeTone): ?>
                            <?= Badge::html(Cast::toString($badgeText), $badgeTone, icon: $badgeIcon instanceof Icon ? $badgeIcon : null, attributes: is_array($badgeAttributes) ? array_map(Cast::toString(...), Cast::toStringKeyedArray($badgeAttributes)) : []) ?>
                        <?php endif; ?>
                    </span>
                    <?php if ($ocrDesc !== '' || $ocrInstruction !== null): ?>
                        <span class="settings-row-desc">
                            <?= OptionName::marked($ocrDesc) ?>
                            <?php if ($ocrInstruction !== null): ?>
                                <?= InstallInstructionPresenter::html($ocrInstruction) ?>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($ocrActionable && $ocrDownloaded !== ''): ?>
                        <span class="settings-row-desc" data-tool-downloaded><?= $ocrDownloaded === Cast::toString($ocrRow['size'] ?? '') ? 'All ' : ViewEscape::escape($ocrDownloaded) . ' of ' ?><?= ViewEscape::escape(Cast::toString($ocrRow['size'] ?? '')) ?> is downloaded already, and <?= OptionName::html('Install') ?> goes on from there.</span>
                    <?php endif; ?>
                </div>
                <div class="settings-row-value settings-row-value--stack managed-tool-actions">
                    <?php if ($ocrActionable && $ocrVersion !== ''): ?>
                        <span class="settings-row-desc">Version <?= ViewEscape::escape($ocrVersion) ?></span>
                    <?php endif; ?>
                    <?php if ($ocrActionable): ?>
                        <button type="button"
                                class="btn tool-install-btn"
                                data-tool-install="<?= ViewEscape::escape($package) ?>"
                                hx-post="/partials/settings/install-tool"
                                hx-vals="<?= ViewEscape::jsonAttribute(['package' => $package]) ?>"
                                hx-target="#managed-tools-status"
                                hx-swap="outerHTML">
                            Install
                        </button>
                    <?php elseif ($ocrVersion !== ''): ?>
                        <span class="settings-row-desc">Version <?= ViewEscape::escape($ocrVersion) ?>, up to date.</span>
                    <?php else: ?>
                        <span class="settings-row-desc">Up to date.</span>
                    <?php endif; ?>
                    <span class="managed-tool-links">
                        <?php if ($ocrActionable): ?>
                            <span class="settings-row-desc"><?= ViewEscape::escape(Cast::toString($ocrRow['size'] ?? '')) ?></span>
                        <?php endif; ?>
                        <a class="tool-download-link"
                           href="<?= ViewEscape::escape(Cast::toString($ocrRow['homepageUrl'] ?? '')) ?>"
                           target="_blank" rel="noopener noreferrer">Project page</a>
                    </span>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
