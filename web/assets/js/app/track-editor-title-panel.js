/**
 * The title format popover of the Edit Tracks rows.
 *
 * Each row's title button opens one popover the whole dialog shares, as the language picker
 * is shared, so a large folder stays light. It lists the formats, None first and Custom last,
 * and below them how the format combines with the current title. A pick writes at once, the
 * way a row's other controls do, and the popover stays open so both can be set.
 */
import {watchDialogRemoval} from "app/dialog-removal";
import {escapeHtml} from "app/core";
import {openMenu} from "app/menu-controller";
import {iconClasses} from "app/icons";
import {pinPopoverToAnchor, trackAnchor} from "app/popover-anchor";
import {trackOfElement} from "app/track-editor-model";
import {
    COMBINE_CHOICES,
    CUSTOM,
    activeTemplate,
    getTitleFormatConfig,
    pickRowFormat,
    pickRowPolicy,
    rowTitlePolicy,
} from "app/track-editor-title-format";

/** @type {HTMLElement|null} */
let panel = null;
/** The track the popover is open on. @type {import("app/track-editor-model").TrackRecord|null} */
let panelRow = null;
/** @type {HTMLButtonElement|null} */
let panelButton = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let escapeLayer = null;
/** @type {(() => void)|null} */
let stopTracking = null;
/** @type {MutationObserver|null} */
let dialogObserver = null;

/** Whether the popover is on screen. */
function panelOpen() {
    return panel instanceof HTMLElement && !panel.hidden;
}

/**
 * The formats the list offers, in its order: None, the shipped formats, the saved ones, and
 * Custom, which opens the editor.
 *
 * @returns {Array<{value: string, label: string}>}
 */
function formatChoices() {
    const config = /** @type {{premades: Array<{name: string, template: string}>, saved: Array<{name: string, template: string}>}} */ (
        getTitleFormatConfig()
    );
    return [
        {value: "", label: "None"},
        ...config.premades.map((format) => ({value: String(format.template), label: String(format.name)})),
        ...config.saved.map((format) => ({value: String(format.template), label: String(format.name)})),
        {value: CUSTOM, label: "Custom…"},
    ];
}

/** @returns {HTMLElement} */
function buildPanel() {
    const el = document.createElement("div");
    el.className = "popover popover--fixed popover--flush et-title-panel";
    el.setAttribute("role", "dialog");
    el.setAttribute("aria-label", "Title format");
    el.hidden = true;
    const combineHtml = COMBINE_CHOICES.map((choice) => '<button type="button" class="segmented-control__item" aria-pressed="false"'
        + ` data-title-policy="${escapeHtml(choice.policy)}">${escapeHtml(choice.label)}</button>`).join("");
    el.innerHTML = '<div class="menu-heading" id="et-title-panel-format">Format</div>'
        + '<div class="et-title-panel-formats" role="group" aria-labelledby="et-title-panel-format"></div>'
        + '<div class="menu-sep" role="presentation"></div>'
        + '<div class="menu-heading" id="et-title-panel-combine">Current Title</div>'
        + '<div class="et-title-panel-combine">'
        + '<div class="segmented-control segmented-control--sm segmented-control--fill" role="group"'
        + ` aria-labelledby="et-title-panel-combine">${combineHtml}</div>`
        + "</div>";
    el.addEventListener("click", onPanelClick);
    el.addEventListener("keydown", onPanelKeydown);
    document.body.appendChild(el);
    return el;
}

/** Draws the format list and the combine choice for the row the popover is open on. */
function renderPanel() {
    if (!panel || !panelRow) {
        return;
    }
    const template = activeTemplate(panelRow);
    const choices = formatChoices();
    const named = template === "" || choices.some((choice) => choice.value === template);
    const checkIcon = `<i class="${escapeHtml(iconClasses("selected-check"))} menu-item-check" aria-hidden="true"></i>`;
    const list = panel.querySelector(".et-title-panel-formats");
    if (list instanceof HTMLElement) {
        list.innerHTML = choices.map((choice) => {
            // An unnamed template is the Custom entry's, so Custom carries its check mark.
            const checked = choice.value === CUSTOM ? !named : choice.value === template;
            return `<button type="button" class="menu-item" role="menuitemradio" aria-checked="${checked ? "true" : "false"}"`
                + ` data-title-format-value="${escapeHtml(choice.value)}">${checkIcon}`
                + `<span class="menu-item-label">${escapeHtml(choice.label)}</span></button>`;
        }).join("");
    }
    const policy = rowTitlePolicy(panelRow);
    panel.querySelectorAll("[data-title-policy]").forEach((item) => {
        item.setAttribute("aria-pressed", item.getAttribute("data-title-policy") === policy ? "true" : "false");
    });
}

/** @param {MouseEvent} event */
function onPanelClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    const row = panelRow;
    if (!target || !row) {
        return;
    }
    const format = target.closest("[data-title-format-value]");
    if (format instanceof HTMLElement) {
        const value = format.getAttribute("data-title-format-value") || "";
        if (value === CUSTOM) {
            // The Custom editor is a popover of its own, anchored on the same button.
            closePanel({focusButton: false});
        }
        pickRowFormat(row, value);
        renderPanel();
        return;
    }
    const combine = target.closest("[data-title-policy]");
    if (combine instanceof HTMLElement) {
        pickRowPolicy(row, combine.getAttribute("data-title-policy") || "leave");
        renderPanel();
    }
}

/**
 * Moves through the format list with the arrow keys, wrapping at both ends.
 *
 * @param {KeyboardEvent} event
 */
function onPanelKeydown(event) {
    if (event.key !== "ArrowDown" && event.key !== "ArrowUp") {
        return;
    }
    const items = panel ? Array.from(panel.querySelectorAll(".et-title-panel-formats .menu-item")) : [];
    const at = items.indexOf(/** @type {Element} */ (document.activeElement));
    if (at === -1 || items.length === 0) {
        return;
    }
    event.preventDefault();
    const step = event.key === "ArrowDown" ? 1 : -1;
    const next = items[(at + step + items.length) % items.length];
    if (next instanceof HTMLElement) {
        next.focus();
    }
}

/** @param {HTMLButtonElement} button */
function openPanel(button) {
    const row = trackOfElement(button);
    if (!row) {
        return;
    }
    closePanel({focusButton: false});
    panel = panel && document.body.contains(panel) ? panel : buildPanel();
    panelRow = row;
    panelButton = button;
    renderPanel();
    panel.hidden = false;
    button.setAttribute("aria-expanded", "true");
    pinPopoverToAnchor(button, panel);
    stopTracking = trackAnchor(button, panel);
    // Closes the popover once the dialog owning its button has gone, because a dismiss removes
    // the modal a tick after the click that asked for it and no click handler sees the removal.
    dialogObserver = watchDialogRemoval(() => panelButton, () => closePanel({focusButton: false}));
    // The menu controller closes any other open menu and closes the popover on a click outside
    // it and its button. Escape leaves the popover for its button, and the dialog and its
    // unsaved edits stay.
    escapeLayer = openMenu({
        element: panel,
        anchor: button,
        dismiss: () => closePanel(),
        close: () => closePanel({focusButton: false}),
        returnFocus: button,
    });
    const current = panel.querySelector('.et-title-panel-formats [aria-checked="true"]')
        || panel.querySelector(".et-title-panel-formats .menu-item");
    if (current instanceof HTMLElement) {
        current.focus();
    }
}

/** @param {{focusButton?: boolean}} [options] */
function closePanel({focusButton = true} = {}) {
    escapeLayer?.release();
    escapeLayer = null;
    if (panel) {
        panel.hidden = true;
    }
    if (stopTracking) {
        stopTracking();
        stopTracking = null;
    }
    if (dialogObserver) {
        dialogObserver.disconnect();
        dialogObserver = null;
    }
    const button = panelButton;
    panelRow = null;
    panelButton = null;
    if (button) {
        button.setAttribute("aria-expanded", "false");
        if (focusButton && button.isConnected) {
            button.focus();
        }
    }
}

function install() {
    // A row the list lets go of takes its open popover with it.
    document.addEventListener("edit-tracks:file-undrawn", (event) => {
        const element = /** @type {CustomEvent} */ (event).detail?.element;
        if (panelButton && element instanceof Element && element.contains(panelButton)) {
            closePanel({focusButton: false});
        }
    });
    document.body.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest("#edit-tracks-root .et-title-format") : null;
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        if (panelOpen() && panelButton === button) {
            closePanel();
        } else {
            openPanel(button);
        }
    });
}

install();

export {closePanel, openPanel};
