<?php
declare(strict_types=1);

use App\Config\Model\LibraryDefaultView;
use App\Config\Model\MediaKind;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FolderNamingHint;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryDefaultViewControl;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\LibraryRowWords;
use App\Web\Setup\SetupStep;

/**
 * Step 2, Libraries: the libraries built from what the connections report, each checked one
 * created on the step's commit or Save, and Add Library for any other folder.
 *
 * Add Library opens the step's own dialog, which holds one library's name, media type, Default
 * View, and its folders, the first one in the Folder box and each further one from Add Another
 * Folder with its own box, picker, file count, and Remove. It adds the library to Added by You as
 * a checked card like a suggestion, which lists every folder, so a person never leaves Setup to
 * add a library and can edit, uncheck, or remove it until the step's commit or Save creates it.
 * Edit opens the same dialog filled in. Choosing a media type chooses its Default View, which the
 * person can change before adding, and the card and the save keep what the control shows. The
 * dialog sits outside the step's form, so its fields never count as the step's unsaved changes,
 * and a library it adds links to no app, which the path dialog on the Libraries page of Settings
 * links later. `app/setup-libraries` builds each card from the template below, counts each
 * folder's files, and never holds the person up while it counts.
 *
 * Asking every connection waits on the slowest, so the list loads once the page is drawn, and
 * its lead replaces the one here. Nothing is checked in what the settings hold, so a checked
 * suggestion is an unsaved change until the save creates it. Suggestions start checked on a
 * first run only, so a setup opened again loads with nothing to save.
 *
 * With no media manager or media server, no app has folders to suggest, so Add Library leads
 * the step and the list below it shows only the libraries already there.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var string $appsNeeded What the work of an app needs while no media manager or media server is connected, or ''
 */
$appsNeeded ??= '';
$suggestionsUrl = '/setup/libraries/suggestions' . ($firstRun ? '?' . SetupStep::FIRST_RUN_QUERY . '=' . SetupStep::FIRST_RUN_VALUE : '');
?>
<form class="setup-stack" data-setup-form data-save-url="/setup/libraries/create" data-setup-baseline="" data-suggestions-url="<?= ViewEscape::escape($suggestionsUrl) ?>">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p id="setup-libraries-lead"><?= $step->stepLeadHtml($appsNeeded === '') ?></p>
        </div>
    </div>
    <?php if ($appsNeeded !== ''): ?>
        <div class="setup-add-more">
            <button type="button" class="btn btn--secondary" data-action="setup.add-library" aria-haspopup="dialog" aria-controls="setup-library-modal"><?= Icon::AddItem->html() ?> Add Library</button>
            <span>Choose a folder that holds movies, series, or music. A library can be renamed or split later.</span>
        </div>
    <?php endif; ?>
    <div class="setup-libs" id="setup-libraries-list" hx-get="<?= ViewEscape::escape($suggestionsUrl) ?>" hx-trigger="load" hx-swap="outerHTML">
        <?= EmptyState::loading($appsNeeded === '' ? 'Asking your apps for their folders…' : 'Reading your libraries…') ?>
    </div>
    <section class="setup-section" data-setup-added hidden>
        <h3 class="setup-section__title">Added by You</h3>
        <div class="setup-libs__list" data-setup-added-list></div>
    </section>
    <?php if ($appsNeeded === ''): ?>
        <div class="setup-add-more">
            <button type="button" class="btn btn--ghost" data-action="setup.add-library" aria-haspopup="dialog" aria-controls="setup-library-modal"><?= Icon::AddItem->html() ?> Add Library</button>
            <span>A folder that no app reported. A library can be renamed or split later.</span>
        </div>
    <?php endif; ?>
    <?php include __DIR__ . '/later.php'; ?>
</form>
<?php
// One option per kind, then Other, as the path dialog in Settings -> Libraries offers them.
$kindOptions = [];
$kindLooks = [];
foreach ([...MediaKind::cases(), null] as $kind) {
    $value = $kind->value ?? MediaKind::UNKNOWN_PATH_TYPE;
    $label = $kind?->label() ?? MediaKind::UNKNOWN_PATH_LABEL;
    $kindOptions[] = ['value' => $value, 'label' => $label];
    $kindLooks[$value] = ['label' => $label, 'icon' => LibraryRowWords::icon($kind === null ? [] : [$kind])->html()];
}
$kindCombo = [
    'name'      => 'media_type',
    'options'   => $kindOptions,
    'value'     => MediaKind::Movie->value,
    'ariaLabel' => 'Media Type',
];
?>
<?php // The card of a library the dialog adds, which the script fills with its name, its kind, and its folder's check.?>
<template id="setup-added-library-template" data-kinds="<?= ViewEscape::jsonAttribute($kindLooks) ?>">
    <div class="choice-card choice-card--with-desc choice-card--roomy setup-lib" data-setup-library data-setup-added-library>
        <input type="checkbox" name="library[]" checked data-action-change="setup.library-check" data-setup-proposal>
        <div class="choice-card__body"><div class="setup-lib__grid">
            <label class="setup-lib__head">
                <span class="icon-tile icon-tile--sm" aria-hidden="true" data-setup-added-icon></span>
                <span class="setup-lib__title"><span class="choice-card__title" data-setup-added-name></span><?= Badge::html('', BadgeTone::Muted, attributes: ['data-setup-added-kind' => true]) ?></span>
            </label>
            <span class="setup-lib__apps">
                <button type="button" class="btn btn--ghost btn--sm" data-action="setup.edit-added-library" aria-haspopup="dialog" aria-controls="setup-library-modal"><?= Icon::EditItem->html() ?> Edit</button>
                <button type="button" class="btn btn--ghost btn--sm" data-action="setup.remove-added-library"><?= Icon::RemoveItem->html() ?> Remove</button>
            </span>
            <?php // The script writes one line for each folder of the library, from this one.?>
            <ul class="setup-lib__paths" data-setup-added-folders>
                <li class="setup-path"><span class="setup-path__value" data-setup-added-folder></span><span class="setup-path__check" data-setup-added-check></span></li>
            </ul>
            <?php // The script names the ids and the choice after the dialog's.?>
            <div class="setup-lib__view" data-action-change="setup.library-view">
                <span class="setup-lib__view-label" id="setup-added-view-label">Default View</span>
                <?= LibraryDefaultViewControl::html('setup-added-view', 'setup-added-view', LibraryDefaultView::LastUsed, 'setup-added-view-label', ['data-setup-view' => true]) ?>
            </div>
        </div></div>
    </div>
</template>
<?php // A further folder of the library in the Add Library dialog, which the script names and numbers.?>
<template id="setup-library-folder-template">
    <div class="setup-folder" data-setup-folder>
        <span class="control-join" data-directory-control>
            <input type="text" dir="auto" name="path" class="control control--mono" autocomplete="off" spellcheck="false"
                   data-action-input="setup.library-folder-typed" data-action-change="setup.library-folder-chosen">
            <button type="button" class="btn btn--icon control-join__end" data-directory-picker hidden data-directory-scope="library-path"
                    aria-label="Choose Folder" data-tooltip="Choose a folder"><?= Icon::BrowseFolder->html() ?></button>
        </span>
        <button type="button" class="btn btn--ghost btn--icon" data-action="setup.remove-library-folder"
                aria-label="Remove This Folder" data-tooltip="Remove this folder"><?= Icon::RemoveItem->html() ?></button>
        <span class="setup-path__check" data-setup-folder-check aria-live="polite"></span>
    </div>
</template>
<div id="setup-library-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="setup-library-modal-title">
        <div class="modal-header"><?= ModalChrome::title('Add Library', id: 'setup-library-modal-title') ?><?= ModalChrome::help(HelpDialog::SetupLibrary, $helpTopics ?? null) ?><?= ModalChrome::close(attributes: ['data-action' => 'setup.close-library']) ?></div>
        <div class="modal-body">
            <form id="setup-library-form" class="modal-form-grid modal-form-grid--described" data-setup-library-form novalidate>
                <div class="field modal-form-row">
                    <div class="modal-form-key"><label class="modal-form-label" for="setup-library-name">Library Name</label></div>
                    <div class="modal-form-control"><input type="text" dir="auto" id="setup-library-name" name="name" class="control" required autocomplete="off"></div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="setup-library-kind-input">Media Type</label>
                        <p class="modal-form-desc">What the folder holds, which decides how Tabularr reads its folders into titles.</p>
                    </div>
                    <div class="modal-form-control"><div id="setup-library-kind" data-combo="<?= ViewEscape::jsonAttribute($kindCombo) ?>" data-action-change="setup.library-kind"></div></div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="setup-library-view-label">Default View</span>
                        <p class="modal-form-desc">The <?= OptionName::html('Media Table') ?> switches to this view when you pick this library, and the view changes nothing else. <?= OptionName::html('Flat') ?> suits movies and <?= OptionName::html('Folder') ?> suits TV shows. Choosing a <?= OptionName::html('Media Type') ?>, which says what the folder holds, chooses its view, and you can change it.</p>
                    </div>
                    <div class="modal-form-control" data-setup-library-views data-views-by-kind="<?= ViewEscape::jsonAttribute(LibraryDefaultViewControl::viewsByKind()) ?>">
                        <?= LibraryDefaultViewControl::html('setup-library-view', 'default_view', LibraryDefaultView::forMediaKind(MediaKind::Movie), 'setup-library-view-label') ?>
                    </div>
                </div>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="setup-library-folder">Folder</label>
                        <p class="modal-form-desc">The full path of the folder on this computer, such as /srv/media/movies or D:\Movies.</p>
                    </div>
                    <div class="modal-form-control">
                        <?php // Each folder of the library, the first one here and each further one from the template below.?>
                        <div class="setup-folders" data-setup-folders>
                            <div class="setup-folder" data-setup-folder>
                                <span class="control-join" data-directory-control>
                                    <input type="text" dir="auto" id="setup-library-folder" name="path" class="control control--mono" required autocomplete="off" spellcheck="false"
                                           data-action-input="setup.library-folder-typed" data-action-change="setup.library-folder-chosen">
                                    <button type="button" class="btn btn--icon control-join__end" data-directory-picker hidden data-directory-scope="library-path"
                                            aria-label="Choose Folder" data-tooltip="Choose a folder"><?= Icon::BrowseFolder->html() ?></button>
                                </span>
                                <button type="button" class="btn btn--ghost btn--icon" data-action="setup.remove-library-folder" hidden
                                        aria-label="Remove This Folder" data-tooltip="Remove this folder"><?= Icon::RemoveItem->html() ?></button>
                                <span class="setup-path__check" id="setup-library-check" data-setup-folder-check aria-live="polite"></span>
                            </div>
                        </div>
                        <button type="button" class="btn btn--link setup-folders__add" data-action="setup.add-library-folder"><?= Icon::AddItem->html() ?> Add Another Folder</button>
                    </div>
                </div>
            </form>
            <p class="modal-note">
                <?= Icon::StatusInfo->html() ?>
                <?php // With no media manager or media server there is no app to link, so the note keeps only the folder naming hint.?>
                <span class="modal-note-text"><?php if ($appsNeeded === ''): ?>The library links to no app. To link it to Sonarr, Radarr, Lidarr, or a media server, edit its folder on the <?= ViewEscape::escape(AppLink::text(SettingsDestination::Libraries)) ?> page after <?= OptionName::html('Setup') ?>. <?php endif; ?><?= FolderNamingHint::html() ?></span>
            </p>
        </div>
        <div class="modal-footer"><?= InlineStatus::html('', attributes: ['id' => 'setup-library-message', 'role' => 'status', 'aria-live' => 'polite']) ?><button class="btn btn--ghost" type="button" data-action="setup.close-library">Cancel</button><button class="btn btn--primary" type="button" data-action="setup.save-library" data-setup-library-save><?= Icon::AddItem->html() ?> Add Library</button></div>
    </div>
</div>
