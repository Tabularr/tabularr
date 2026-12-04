/**
 * The delegated actions for the three preset builder modals, which own the column, filter
 * and style presets.
 *
 * The three partials are the same modal three times over, so one action set answers for all
 * of them and the kind comes from the `data-builder` attribute on the modal root rather than
 * from the action name. That is what turns the controls of three modals into the 37 names
 * below.
 *
 * It lives in its own module because `builder-modes`, the shared behavior the three import,
 * cannot import them back. For the same reason it gates each builder's Save and Save & Close,
 * which wait for an unsaved edit while the builder shows a saved preset.
 *
 * @see app/actions for the dispatcher and the attribute table.
 */

import {registerActions} from "app/actions";
import {chooseBuilderImportFile, copyBuilderExport, downloadBuilderExport} from "app/builder-io";
import {closeBuilderHamburger, markBuilderButtonBusy, setBuilderView, toggleBuilderHamburger} from "app/builder-modes";
import {confirmDialog} from "app/confirm";
import {gateCommit, refreshCommit} from "app/dialog-commit";
import {
    closeColumnBuilder,
    columnBuilderHasUnsavedEdit,
    deleteSelectedColumnPreset,
    discardShownColumnDraft,
    duplicateSelectedColumnPreset,
    importColumnPreset,
    openColumnBuilderFromSelect,
    openColumnExport,
    openColumnImport,
    revertColumnPreset,
    saveColumnPreset,
    saveColumnPresetAsNew,
    startNewColumnPreset,
    syncColumnRevertEntry,
} from "app/column-builder";
import {
    applyFilterBuilderAsTempFilter,
    closeFilterBuilder,
    deleteSelectedFilterPreset,
    duplicateSelectedFilterPreset,
    filterBuilderHasUnsavedEdit,
    importFilterPreset,
    openFilterBuilderFromSelect,
    openFilterExport,
    openFilterImport,
    saveFilterPreset,
    startNewFilterPreset,
} from "app/filter-builder";
import {
    closeStyleBuilder,
    deleteSelectedStylePreset,
    duplicateSelectedStylePreset,
    importStylePreset,
    openStyleBuilderFromSelect,
    openStyleExport,
    openStyleImport,
    saveStylePreset,
    startNewStylePreset,
    styleBuilderHasUnsavedEdit,
} from "app/style-builder";
import {setEditedPresetHidden, syncPresetHideEntry} from "app/preset-hide";
import {openPresetMerge, syncPresetMergeEntry} from "app/preset-merge";
import {retryList, turnOnOnline} from "app/online-presets";
import {retryImport, seeWhatChanged, syncImportView} from "app/preset-check";
import {backFromPresetReview, retryPresetReview, savePresetReview, updatePresetReview} from "app/preset-review";
import {openPresetShare} from "app/preset-share";
import {browseAuthor, drawOnYours, searchDetails, setBrowserCategory, setBrowserSort, setBrowserView, setBrowserWorks, setDetailsTab, stepPreset} from "app/preset-browser";
import {addSelectedTemplates, backFromTemplates, closeTemplate, customizeSelectedTemplate, enterTemplatesView, importSelectedTemplates, openTemplate, retryPresetTemplates, searchTemplates, setTemplateOrigin, toggleTemplateCheck, toggleTemplateMultiSelect} from "app/templates";

/**
 * The per-kind function behind each action that has one.
 *
 * A builder whose row is absent from a table does not offer that action, which is how the
 * filter builder alone carries "apply as a temporary filter".
 *
 * @type {Record<string, Record<string, () => unknown>>}
 */
const PER_KIND = {
    close: {column: closeColumnBuilder, filter: closeFilterBuilder, style: closeStyleBuilder},
    hasUnsavedEdit: {column: columnBuilderHasUnsavedEdit, filter: filterBuilderHasUnsavedEdit, style: styleBuilderHasUnsavedEdit},
    // What a builder also drops when the person agrees to discard its unsaved changes.
    discard: {column: discardShownColumnDraft},
    saveAsNew: {column: saveColumnPresetAsNew},
    revert: {column: revertColumnPreset},
    newPreset: {column: startNewColumnPreset, filter: startNewFilterPreset, style: startNewStylePreset},
    duplicate: {column: duplicateSelectedColumnPreset, filter: duplicateSelectedFilterPreset, style: duplicateSelectedStylePreset},
    openExport: {column: openColumnExport, filter: openFilterExport, style: openStyleExport},
    openImport: {column: openColumnImport, filter: openFilterImport, style: openStyleImport},
    importPreset: {column: importColumnPreset, filter: importFilterPreset, style: importStylePreset},
    deletePreset: {column: deleteSelectedColumnPreset, filter: deleteSelectedFilterPreset, style: deleteSelectedStylePreset},
    savePreset: {column: saveColumnPreset, filter: saveFilterPreset, style: saveStylePreset},
};

/**
 * Which builder the clicked control belongs to.
 *
 * The attribute sits on the modal root, so every control inside one modal answers the same
 * way and a control gains nothing of its own.
 *
 * @param {HTMLElement} element
 * @returns {string}
 */
function kindOf(element) {
    const modal = element.closest("[data-builder]");

    return modal instanceof HTMLElement ? String(modal.dataset.builder || "") : "";
}

/**
 * Wraps a per-kind table as an action.
 * @param {string} group A key of PER_KIND.
 * @returns {(element: HTMLElement) => void}
 */
function byKind(group) {
    return (element) => {
        const fn = PER_KIND[group][kindOf(element)];
        if (fn) {
            void fn();
        }
    };
}

/**
 * An entry in the hamburger menu, every one of which closes the menu behind it.
 * @param {string} group A key of PER_KIND.
 * @returns {(element: HTMLElement) => void}
 */
function menuEntry(group) {
    return (element) => {
        const kind = kindOf(element);
        const fn = PER_KIND[group][kind];
        if (fn) {
            void fn();
        }
        closeBuilderHamburger(kind);
    };
}

/**
 * Runs a menu entry that replaces the preset the builder edits, asking first when an edit
 * is unsaved, as Close and the preset picker do.
 * @param {string} kind
 * @param {(() => unknown) | undefined} fn
 * @param {string} message The consequence the question states.
 * @returns {Promise<void>}
 */
async function replaceEditedPreset(kind, fn, message) {
    if (!fn) {
        return;
    }
    if (PER_KIND.hasUnsavedEdit[kind]?.()) {
        if (!await confirmDialog({
            title: "Discard changes?",
            message,
            variant: "warning",
            okLabel: "Discard",
        })) {
            return;
        }
        PER_KIND.discard[kind]?.();
    }
    void fn();
}

/**
 * A menu entry that replaces the preset the builder edits.
 * @param {string} group A key of PER_KIND.
 * @param {(kind: string) => string} consequence The sentence the discard question shows.
 * @returns {(element: HTMLElement) => void}
 */
function replacingMenuEntry(group, consequence) {
    return (element) => {
        const kind = kindOf(element);
        closeBuilderHamburger(kind);
        void replaceEditedPreset(kind, PER_KIND[group][kind], consequence(kind));
    };
}

registerActions({
    "builder.close": byKind("close"),
    "builder.toggle-hamburger": (element) => {
        syncColumnRevertEntry();
        syncPresetHideEntry(kindOf(element));
        syncPresetMergeEntry(kindOf(element));
        toggleBuilderHamburger(kindOf(element));
    },
    "builder.new-preset": replacingMenuEntry("newPreset", (kind) => `Starting a new preset discards your unsaved ${kind} preset changes.`),
    "builder.duplicate-preset": replacingMenuEntry("duplicate", (kind) => `Duplicating copies the saved preset and discards your unsaved ${kind} preset changes.`),
    "builder.save-as-new": menuEntry("saveAsNew"),
    "builder.revert": menuEntry("revert"),
    "builder.open-merge": (element) => {
        closeBuilderHamburger(kindOf(element));
        openPresetMerge(kindOf(element));
    },
    "builder.hide-preset": (element) => {
        void setEditedPresetHidden(kindOf(element), true);
        closeBuilderHamburger(kindOf(element));
    },
    "builder.show-preset": (element) => {
        void setEditedPresetHidden(kindOf(element), false);
        closeBuilderHamburger(kindOf(element));
    },
    "builder.open-export": menuEntry("openExport"),
    "builder.open-import": menuEntry("openImport"),
    "builder.share-preset": (element) => {
        const kind = /** @type {"column"|"filter"|"style"} */ (kindOf(element));
        closeBuilderHamburger(kind);
        void openPresetShare(kind);
    },
    "builder.enter-templates": (element) => {
        const kind = kindOf(element);
        void enterTemplatesView(kind);
        closeBuilderHamburger(kind);
    },
    "builder.view-default": (element) => setBuilderView(kindOf(element), "default"),
    "builder.copy-export": (element) => void copyBuilderExport(kindOf(element)),
    "builder.download-export": (element) => void downloadBuilderExport(kindOf(element)),
    "builder.choose-import-file": (element) => chooseBuilderImportFile(kindOf(element)),
    "builder.import-preset": byKind("importPreset"),
    "builder.import-input": (element) => syncImportView(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.import-retry": (element) => void retryImport(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.review-back": (element) => backFromPresetReview(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.review-save": (element) => void savePresetReview(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.review-retry": (element) => retryPresetReview(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.review-update": (element) => void updatePresetReview(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.see-what-changed": (element) => void seeWhatChanged(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.leave-templates": (element) => backFromTemplates(kindOf(element)),
    "builder.template-origin": (element) => setTemplateOrigin(kindOf(element), String(element.dataset.origin || "")),
    "builder.online-turn-on": (element) => void turnOnOnline(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.online-retry": (element) => void retryList(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.template-retry": (element) => void retryPresetTemplates(/** @type {"column"|"filter"|"style"} */ (kindOf(element))),
    "builder.import-template": (element) => void importSelectedTemplates(kindOf(element)),
    "builder.add-template": (element) => {
        addSelectedTemplates(kindOf(element));
        const modal = element.closest("[data-builder]");
        if (modal instanceof HTMLElement) {
            refreshCommit(modal);
        }
    },
    "builder.template-selection-mode": (element) => toggleTemplateMultiSelect(kindOf(element)),
    "builder.customize-template": (element) => {
        const kind = kindOf(element);
        void replaceEditedPreset(kind, () => customizeSelectedTemplate(kind),
            `Customizing a template discards your unsaved ${kind} preset changes.`);
    },
    "builder.search-templates": (element) => searchTemplates(kindOf(element), /** @type {HTMLInputElement} */ (element).value),
    // The cards, rows, and details of the preset browser, which `app/preset-browser` builds in the
    // browser. The kind comes from the modal like every other action here, and only the preset's
    // own id, a category, a sort, or a column rides on the control.
    "builder.open-template": (element) => openTemplate(kindOf(element), String(element.dataset.templateId || "")),
    "builder.check-template": (element) => toggleTemplateCheck(kindOf(element), String(element.dataset.templateId || "")),
    "builder.close-template": (element) => closeTemplate(kindOf(element)),
    "builder.step-template": (element) => stepPreset(kindOf(element), Number(element.dataset.step) || 0),
    "builder.template-view": (element) => setBrowserView(kindOf(element), String(element.dataset.viewName || "")),
    "builder.template-sort": (element) => setBrowserSort(kindOf(element), String(element.dataset.sort || "")),
    "builder.template-category": (element) => setBrowserCategory(kindOf(element), String(element.dataset.category || "")),
    "builder.template-works": (element) => setBrowserWorks(kindOf(element), /** @type {HTMLInputElement} */ (element).checked),
    "builder.template-author": (element) => browseAuthor(kindOf(element), String(element.dataset.author || "")),
    "builder.template-details-tab": (element) => setDetailsTab(kindOf(element), String(element.dataset.tab || "")),
    "builder.template-details-search": (element) => searchDetails(kindOf(element), /** @type {HTMLInputElement} */ (element).value),
    "builder.template-yours": (element) => void drawOnYours(kindOf(element)),
    "builder.delete-preset": byKind("deletePreset"),
    "builder.save-preset": (element) => void savePreset(element),
    "builder.save-close": (element) => void saveAndClose(element),
    // The filter builder alone, whose result can be applied without being saved.
    "builder.apply-temp-filter": () => void applyFilterBuilderAsTempFilter(),
    // The "Edit … presets…" button at the foot of each preset combobox. These three name
    // the builder rather than reading it from `data-builder`, because the combobox menu
    // stands on the toolbar and is not inside any builder modal.
    "builder.open-column-from-select": () => openColumnBuilderFromSelect(),
    "builder.open-filter-from-select": () => openFilterBuilderFromSelect(),
    "builder.open-style-from-select": () => openStyleBuilderFromSelect(),
});

/**
 * Runs the builder's save and reads its gate again, because a finished save clears the edit
 * without an event the gate sees.
 *
 * @param {HTMLElement} element a control inside the builder
 * @returns {Promise<boolean>} whether a save ran
 */
async function savePreset(element) {
    const fn = PER_KIND.savePreset[kindOf(element)];
    const modal = element.closest("[data-builder]");
    if (!fn) {
        return false;
    }
    try {
        await fn();
    } finally {
        if (modal instanceof HTMLElement) {
            refreshCommit(modal);
        }
    }
    return true;
}

/**
 * Saves and then closes the builder. A save that fails or is refused, such as one with no
 * name, leaves the edit unsaved, so the builder stays open showing why.
 *
 * @param {HTMLElement} element the Save & Close button
 * @returns {Promise<void>}
 */
async function saveAndClose(element) {
    const kind = kindOf(element);
    const restore = markBuilderButtonBusy(element);
    let saved = false;
    try {
        saved = await savePreset(element);
    } finally {
        restore();
    }
    if (saved && !builderHasSomethingToSave(kind)) {
        await PER_KIND.close[kind]?.();
    }
}

/**
 * Whether the builder holds something to save. A new preset or a draft, which has no preset
 * id yet, is something to save already.
 *
 * @param {string} kind
 * @returns {boolean}
 */
function builderHasSomethingToSave(kind) {
    const hasUnsavedEdit = PER_KIND.hasUnsavedEdit[kind];
    if (!hasUnsavedEdit) {
        return false;
    }
    const presetId = document.getElementById(kind + "-builder-preset-id");
    const creating = !(presetId instanceof HTMLInputElement) || presetId.value.trim() === "";
    return creating || Boolean(hasUnsavedEdit());
}

/**
 * Holds a builder's Save and Save & Close while it shows a saved preset with no unsaved edit.
 *
 * @param {HTMLElement} modal a builder modal root, which carries `data-builder`
 */
function gateBuilderSave(modal) {
    const kind = String(modal.dataset.builder || "");
    const save = document.getElementById(kind + "-builder-save-btn");
    if (!(save instanceof HTMLButtonElement) || !PER_KIND.hasUnsavedEdit[kind]) {
        return;
    }
    gateCommit(modal, () => [save, ...modal.querySelectorAll("[data-builder-command=\"save-close\"]")]
        .filter((button) => button instanceof HTMLButtonElement), () => builderHasSomethingToSave(kind));
}

/** Gates every builder on the page. A second call on the same builder changes nothing. */
function gateBuilders() {
    document.querySelectorAll("[data-builder]").forEach((modal) => {
        if (modal instanceof HTMLElement) {
            gateBuilderSave(modal);
        }
    });
}

document.addEventListener("DOMContentLoaded", gateBuilders);
document.addEventListener("htmx:afterSettle", gateBuilders);
