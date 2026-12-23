<?php
declare(strict_types=1);

use App\Config\Cli\FinishedOutput;
use App\Tools\Provisioning\InstallInstruction;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InstallInstructionPresenter;
use App\Web\Presenters\Logo;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;

/**
 * Step 4, Safety: Library Access, Tasks Outside Libraries, and Finished Output post to the General page's save,
 * Trash Directory to the Trash page's, and the checked Media Tools to the Media Tools installer,
 * one download each. Where the installer downloads nothing, the step lists what is installed
 * and the command that adds the rest. Turning Read and Write on also saves Scan Requests at
 * This App's Changes on each media server where it is Off, through the step's own save.
 *
 * `data-setup-when` shows a line, or posts a form, only while a field holds that value, and
 * `data-setup-muted-when` dims a row the same way. On a first run, picking Read and Write
 * checks a missing tool that follows Library Access, and picking Read Only unchecks it.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var array<string, string> $choiceCardsHtml Each choice's cards by the setting they post, built below from escaped values.
 * @var array{
 *     readOnly: bool,
 *     access: list<array{value: string, label: string, desc: string, iconHtml: string, checked: bool}>,
 *     outside: list<array{value: string, label: string, desc: string, iconHtml: string, checked: bool}>,
 *     finishedOutput: list<array{value: string, label: string, desc: string, iconHtml: string, checked: bool}>,
 *     trashDir: string,
 *     installable: bool,
 *     tools: list<array{package: string, label: string, desc: string, readOnlyUse: string, installed: bool, size: string, checked: bool, followsAccess: bool}>,
 *     instruction: InstallInstruction|null,
 *     toolsFrom: string,
 *     scanRequestServers: list<array{id: string, name: string}>
 * } $safety
 */
$choiceGroups = [
    'library_read_only' => $safety['access'],
    'tasks_outside_libraries' => $safety['outside'],
    FinishedOutput::SETTING => $safety['finishedOutput'],
];
$choiceCardsHtml = [];
foreach ($choiceGroups as $choiceName => $cards) {
    $choiceCardsHtml[$choiceName] = '';
    foreach ($cards as $card) {
        $choiceCardsHtml[$choiceName] .= '<label class="choice-card choice-card--with-desc choice-card--roomy">'
            . '<input type="radio" name="' . ViewEscape::escape($choiceName) . '" value="' . ViewEscape::escape($card['value']) . '"' . ($card['checked'] ? ' checked' : '') . '>'
            . '<span class="choice-card__body">'
            . '<span class="icon-tile icon-tile--sm" aria-hidden="true">' . $card['iconHtml'] . '</span>'
            . '<span class="setup-option__text"><span class="choice-card__title">' . ViewEscape::escape($card['label']) . '</span>'
            . '<span class="choice-card__desc">' . ViewEscape::escape($card['desc']) . '</span></span>'
            . '</span></label>';
    }
}
?>
<div class="setup-stack">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p><?= $step->stepLeadHtml() ?></p>
        </div>
    </div>

    <form class="setup-stack" data-setup-form data-save-url="/settings/general/save">
        <section class="setup-section">
            <h3 class="setup-section__title" id="setup-library-access">Library Access</h3>
            <p class="setup-section__desc">Scanning, metadata, and playback work either way.</p>
            <div class="setup-options setup-options--two" role="radiogroup" aria-labelledby="setup-library-access">
                <?= $choiceCardsHtml['library_read_only'] ?>
            </div>
            <?php if ($safety['scanRequestServers'] !== []): ?>
                <p class="setup-section__desc setup-why" data-setup-when="library_read_only=0" hidden><?= Icon::StatusInfo->html() ?><span><?= OptionName::html('Read and Write') ?> also sets <?= OptionName::html('Scan Requests') ?> on <?= ViewEscape::nameList(array_column($safety['scanRequestServers'], 'name')) ?> to Tabularr's Changes, so each one is asked to rescan a folder after Tabularr changes, moves, or deletes a file in it.</span></p>
            <?php endif; ?>
        </section>
        <section class="setup-section">
            <h3 class="setup-section__title" id="setup-tasks-outside">Tasks Outside Libraries</h3>
            <p class="setup-section__desc">A task can run on a folder outside every library, such as a downloads folder, only when this allows it.</p>
            <div class="setup-options setup-options--two" role="radiogroup" aria-labelledby="setup-tasks-outside">
                <?= $choiceCardsHtml['tasks_outside_libraries'] ?>
            </div>
        </section>
        <section class="setup-section">
            <h3 class="setup-section__title" id="setup-finished-output">Finished Output</h3>
            <p class="setup-section__desc">What happens to the new version that a task makes of a video, a music file, or a subtitle file.<span data-setup-when="library_read_only=1"<?= $safety['readOnly'] ? '' : ' hidden' ?>> Tabularr uses it once <?= OptionName::html('Library Access') ?> is <?= OptionName::html('Read and Write') ?>.</span></p>
            <div class="setup-options" role="radiogroup" aria-labelledby="setup-finished-output" data-setup-muted-when="library_read_only=1">
                <?= $choiceCardsHtml[FinishedOutput::SETTING] ?>
            </div>
        </section>
    </form>

    <?php foreach ($safety['scanRequestServers'] as $server): ?>
        <form data-setup-form data-setup-pending data-setup-when="library_read_only=0" data-save-url="/setup/safety/scan-requests" hidden>
            <input type="hidden" name="id" value="<?= ViewEscape::escape($server['id']) ?>">
        </form>
    <?php endforeach; ?>

    <?php if ($safety['installable']): ?>
        <form class="setup-section" data-setup-form data-setup-pending data-setup-each="package" data-save-url="/partials/settings/install-tool">
            <h3 class="setup-section__title">Media Tools</h3>
            <p class="setup-section__desc">Saving this step downloads the checked tools, in the versions that this release of Tabularr is set to use. The downloads run in the background.</p>
            <div class="setup-options">
                <?php foreach ($safety['tools'] as $tool): ?>
                    <label class="choice-card choice-card--with-desc choice-card--roomy">
                        <input type="checkbox" name="package" value="<?= ViewEscape::escape($tool['package']) ?>"<?= $tool['checked'] ? ' checked' : '' ?><?= $tool['installed'] ? ' disabled' : '' ?><?= $firstRun && $tool['followsAccess'] && !$tool['installed'] ? ' data-setup-checks-when="library_read_only=0"' : '' ?><?= $firstRun && !$tool['installed'] ? ' data-setup-proposal' : '' ?>>
                        <span class="choice-card__body">
                            <?= Logo::html($tool['package'], class: 'setup-option__logo') ?>
                            <span class="setup-option__text">
                                <span class="choice-card__title"><?= ViewEscape::escape($tool['label']) ?></span>
                                <span class="choice-card__desc"><?= ViewEscape::escape($tool['desc']) ?><?php if ($tool['readOnlyUse'] !== ''): ?><span data-setup-when="library_read_only=1"<?= $safety['readOnly'] ? '' : ' hidden' ?>> <?= ViewEscape::escape($tool['readOnlyUse']) ?></span><?php endif; ?></span>
                            </span>
                            <span class="setup-option__meta"><?= $tool['installed']
                                ? Badge::html('Installed', BadgeTone::Success)
                                : Badge::html('Not installed, ' . $tool['size'], BadgeTone::Muted) ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </form>
    <?php else: ?>
        <section class="setup-section">
            <h3 class="setup-section__title">Media Tools</h3>
            <p class="setup-section__desc"><?= ViewEscape::escape($safety['toolsFrom']) ?></p>
            <div class="setup-tools">
                <?php foreach ($safety['tools'] as $tool): ?>
                    <div class="setup-tool">
                        <?= Logo::html($tool['package'], class: 'setup-option__logo') ?>
                        <span class="setup-option__text">
                            <span class="setup-tool__name"><?= ViewEscape::escape($tool['label']) ?></span>
                            <span class="setup-tool__desc"><?= ViewEscape::escape($tool['desc']) ?><?php if ($tool['readOnlyUse'] !== ''): ?><span data-setup-when="library_read_only=1"<?= $safety['readOnly'] ? '' : ' hidden' ?>> <?= ViewEscape::escape($tool['readOnlyUse']) ?></span><?php endif; ?></span>
                        </span>
                        <span class="setup-option__meta"><?= $tool['installed']
                            ? Badge::html('Installed', BadgeTone::Success)
                            : Badge::html('Not installed', BadgeTone::Muted) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($safety['instruction'] !== null): ?>
                <?= Callout::open(CalloutTone::Info, Icon::StatusInfo) ?>
                    <span><?= InstallInstructionPresenter::html($safety['instruction']) ?> Then open this step again to see them installed.</span>
                <?= Callout::close() ?>
                <?php if ($safety['instruction']->commands !== []): ?>
                    <details class="reference-disclosure reference-disclosure--prose">
                        <summary>New to the command line?</summary>
                        <p>Open a terminal on the computer Tabularr runs on, or connect to it with SSH. Type the command and press Enter.</p>
                        <p><code>sudo</code> runs the command as the administrator, so it asks for your own password first. Nothing shows while you type it, which is normal.</p>
                        <p>The package manager lists what it will add and asks whether to go on. Type <code>y</code> and press Enter.</p>
                    </details>
                <?php endif; ?>
            <?php else: ?>
                <p class="setup-section__desc">Every tool is installed.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <form class="setup-section" data-setup-form data-save-url="/settings/trash/save">
        <h3 class="setup-section__title"><label for="setup-trash-dir">Trash Folder</label> <?= Badge::html('Recommended', BadgeTone::Accent, small: true) ?></h3>
        <p class="setup-section__desc">The one folder that files moved to trash go to. Without one, each library gets a hidden .trash folder of its own at the top of its folder, and a file outside every library gets one beside it.<span data-setup-when="library_read_only=1"<?= $safety['readOnly'] ? '' : ' hidden' ?>> Tabularr uses it once <?= OptionName::html('Library Access') ?> is <?= OptionName::html('Read and Write') ?>.</span></p>
        <div class="setup-narrow" data-setup-muted-when="library_read_only=1">
            <div class="dir-status-wrap">
                <div class="control-join settings-directory-control" data-directory-control>
                    <input type="text" dir="auto" id="setup-trash-dir" class="control control--mono" name="trash_dir"
                           value="<?= ViewEscape::escape($safety['trashDir']) ?>" placeholder="Inside each library"
                           hx-post="/settings/validate-directory" hx-trigger="input changed delay:500ms"
                           hx-params="trash_dir" hx-target="#setup-trash-dir-status">
                    <button type="button" class="btn btn--icon control-join__end settings-directory-picker"
                            data-directory-picker hidden
                            aria-label="Choose Trash Folder" data-tooltip="Choose a folder">
                        <i class="<?= Icon::BrowseFolder->classes() ?>" aria-hidden="true"></i>
                    </button>
                </div>
                <div id="setup-trash-dir-status" class="dir-status"></div>
            </div>
        </div>
    </form>

    <?php include __DIR__ . '/later.php'; ?>
</div>
