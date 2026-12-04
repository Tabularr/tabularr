/**
 * Connects directory settings to one chooser trigger.
 *
 * The desktop shell uses its native chooser. A browser tab opens the shared server folder
 * picker as an anchored popover, or as a modal at the narrow settings breakpoint.
 *
 * One picker layer is open at a time, so the page-wide resize listener is installed once per
 * document and dispatches to {@link activeBrowserPicker} rather than being registered per
 * trigger. An open picker is a menu on app/menu-controller, so opening another menu closes
 * it, an outside click closes it, and Escape closes it, a combobox open inside it first, with
 * the settings dialog around it left open.
 */

import {emptyLineHtml, loadingStateHtml} from "app/empty-state";
import {openMenu} from "app/menu-controller";
import {loadFolderPicker, pickerScope} from "app/folder-picker";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {toast} from "app/toast";

/**
 * One wired trigger and the layer it owns.
 *
 * @typedef {object} BrowserPicker
 * @property {HTMLElement} layer the body-mounted popover, or the modal backdrop in the narrow form
 * @property {HTMLButtonElement} button the trigger the layer is anchored to
 * @property {(restoreFocus?: boolean) => void} close
 * @property {() => void} present re-anchors the layer, or switches it to the modal form
 */

/** The classes the layer carries in the anchored form. */
const POPOVER_CLASSES = ["popover", "popover--flush", "popover--fixed"];

/** The classes the dialog carries in the narrow form, where the layer is the backdrop. */
const MODAL_CLASSES = ["modal-content", "modal-size--md"];

/** @type {BrowserPicker | null} */
let activeBrowserPicker = null;
let browserPickerSequence = 0;

/**
 * The documents whose shared listeners are installed.
 *
 * @type {WeakSet<Document>}
 */
const delegatedDocuments = new WeakSet();

/**
 * Wires every directory chooser on the current settings page.
 *
 * @param {any} tauri the desktop shell API, or null in a browser tab
 * @param {Document} [doc]
 * @returns {boolean} whether at least one chooser was wired
 */
export function initSettingsDirectoryPickers(tauri, doc = document) {
    const invoke = typeof tauri?.core?.invoke === "function"
        ? tauri.core.invoke.bind(tauri.core)
        : null;

    let wired = false;
    doc.querySelectorAll("[data-directory-picker]:not(.directory-picker-initialized)").forEach((element) => {
        if (!(element instanceof HTMLButtonElement)) {
            return;
        }

        const button = element;
        const control = button.closest("[data-directory-control]");
        const input = control?.querySelector("input[type='text']");
        if (!(input instanceof HTMLInputElement)) {
            return;
        }

        button.classList.add("directory-picker-initialized");
        button.hidden = false;
        button.closest(".control-join")?.classList.add("has-end");
        if (invoke && button.dataset.directoryScope !== "outside-libraries") {
            button.addEventListener("click", () => void chooseNativeDirectory(button, input, invoke));
        } else {
            wireBrowserDirectoryPicker(button, input, doc);
        }
        wired = true;
    });

    return wired;
}

/**
 * Opens the native chooser and writes its result into the settings input.
 *
 * @param {HTMLButtonElement} button
 * @param {HTMLInputElement} input
 * @param {(command: string, args?: object) => Promise<any>} invoke
 * @returns {Promise<void>}
 */
async function chooseNativeDirectory(button, input, invoke) {
    const initialDirectory = startingDirectory(input);

    button.disabled = true;
    try {
        const selected = await invoke("pick_directory", {initialDirectory: initialDirectory || null});
        if (typeof selected !== "string" || selected.trim() === "") {
            return;
        }

        writeDirectory(input, selected);
    } catch (error) {
        toast.error("The directory picker could not be opened. " + String(error?.message ?? error));
    } finally {
        button.disabled = false;
    }
}

/**
 * Gives a browser trigger the shared server folder picker.
 *
 * @param {HTMLButtonElement} button
 * @param {HTMLInputElement} input
 * @param {Document} doc
 */
function wireBrowserDirectoryPicker(button, input, doc) {
    installBrowserPickerDelegation(doc);

    const layer = browserPickerLayer(doc);
    const dialog = /** @type {HTMLElement} */ (layer.querySelector("[data-settings-directory-dialog]"));
    const host = /** @type {HTMLElement} */ (layer.querySelector("[data-settings-directory-host]"));
    const closeButton = /** @type {HTMLButtonElement} */ (layer.querySelector(".modal-close"));
    const layerId = `settings-directory-picker-${++browserPickerSequence}`;
    layer.id = layerId;
    button.setAttribute("aria-controls", layerId);
    button.setAttribute("aria-expanded", "false");
    button.setAttribute("aria-haspopup", "dialog");
    doc.body.appendChild(layer);

    // A trigger inside a modal dialog, such as the task picker's folder field, opens the
    // layer above that dialog rather than behind it.
    const zIndex = button.closest("[aria-modal='true']") !== null ? "calc(var(--z-modal) + 1)" : "var(--z-popover)";

    /** @type {any} */
    let picker = null;
    /** @type {(() => void) | null} */
    let stopTracking = null;

    function isNarrow() {
        return typeof window.matchMedia === "function" && window.matchMedia("(width < 960px)").matches;
    }

    function setPresentation() {
        if (stopTracking) {
            stopTracking();
            stopTracking = null;
        }
        unpinPopover(layer);

        const modal = isNarrow();
        POPOVER_CLASSES.forEach((name) => layer.classList.toggle(name, !modal));
        layer.classList.toggle("modal-backdrop", modal);
        MODAL_CLASSES.forEach((name) => dialog.classList.toggle(name, modal));
        dialog.setAttribute("aria-modal", modal ? "true" : "false");
        if (!modal && !layer.hidden) {
            // The trigger ends its field, so the layer opens below it like a menu with the
            // two right edges in line.
            const placement = {zIndex, maxHeight: 560, end: true};
            pinPopoverToAnchor(button, layer, placement);
            stopTracking = trackAnchor(button, layer, placement);
        }
    }

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let escapeLayer = null;

    /** @param {boolean} [restoreFocus] */
    function close(restoreFocus = true) {
        if (layer.hidden) {
            return;
        }
        escapeLayer?.release();
        escapeLayer = null;
        layer.hidden = true;
        button.setAttribute("aria-expanded", "false");
        if (stopTracking) {
            stopTracking();
            stopTracking = null;
        }
        unpinPopover(layer);
        if (activeBrowserPicker === entry) {
            activeBrowserPicker = null;
        }
        if (restoreFocus) {
            button.focus();
        }
    }

    async function open() {
        if (!layer.hidden) {
            close();
            return;
        }
        activeBrowserPicker = entry;
        layer.hidden = false;
        // The menu controller closes any other open menu and closes this layer on a click
        // outside it and its button, which in the narrow modal form is never.
        escapeLayer = openMenu({element: layer, anchor: button, dismiss: () => close(), close: () => close(false)});
        button.setAttribute("aria-expanded", "true");
        host.innerHTML = loadingStateHtml("Loading folders…");
        setPresentation();

        picker?.destroy();
        picker = null;
        button.disabled = true;
        const configured = input.value.trim();
        try {
            picker = await loadFolderPicker({
                container: host,
                multiSelect: false,
                selected: configured === "" ? [] : [configured],
                targetInput: input,
                scope: directoryScope(button),
                selectCurrent: true,
                initialPath: startingDirectory(input),
                flush: true,
                onChange: () => close(),
            });
            if (!layer.hidden) {
                setPresentation();
                closeButton.focus();
            }
        } catch {
            host.innerHTML = emptyLineHtml("Failed to load the folder browser.", {icon: "error-alert", error: true});
            if (!layer.hidden) {
                setPresentation();
            }
        } finally {
            button.disabled = false;
        }
    }

    /** @type {BrowserPicker} */
    const entry = {layer, button, close, present: setPresentation};

    button.addEventListener("click", () => void open());
    closeButton.addEventListener("click", () => close());
    layer.addEventListener("pointerdown", (event) => {
        if (isModalForm(layer) && event.target === layer) {
            close();
        }
    });
}

/**
 * Gives a document the listeners every trigger on it shares.
 *
 * @param {Document} doc
 */
function installBrowserPickerDelegation(doc) {
    if (delegatedDocuments.has(doc)) {
        return;
    }
    delegatedDocuments.add(doc);

    window.addEventListener("resize", () => {
        openBrowserPicker()?.present();
    });
}

/**
 * Reads the picker the shared listeners act on.
 *
 * A layer that was hidden or removed without going through its own close, which a settings
 * page replacing its body does, releases the slot here rather than answering a later press.
 *
 * @returns {BrowserPicker | null}
 */
function openBrowserPicker() {
    if (activeBrowserPicker && (activeBrowserPicker.layer.hidden || !activeBrowserPicker.layer.isConnected)) {
        activeBrowserPicker = null;
    }

    return activeBrowserPicker;
}

/**
 * Whether the layer is in its narrow form, a modal backdrop around the dialog.
 *
 * @param {HTMLElement} layer
 * @returns {boolean}
 */
function isModalForm(layer) {
    return layer.classList.contains("modal-backdrop");
}

/**
 * Builds the layer in its anchored form, a flush popover holding a dialog header and the host.
 *
 * @param {Document} doc
 * @returns {HTMLDivElement}
 */
function browserPickerLayer(doc) {
    const layer = doc.createElement("div");
    layer.className = ["settings-directory-picker-layer", ...POPOVER_CLASSES].join(" ");
    layer.hidden = true;
    layer.innerHTML = `
        <section data-settings-directory-dialog role="dialog" aria-label="Choose a Directory">
            <header class="modal-header modal-header--sm">
                ${modalTitleHtml("Choose a Directory", {extra: "modal-title--sm"})}
                ${modalHelpHtml("directory-picker")}
                ${modalCloseHtml({label: "Close directory picker"})}
            </header>
            <div class="settings-directory-picker-host" data-settings-directory-host></div>
        </section>`;

    return layer;
}

/**
 * The scope a trigger browses: the one its `data-directory-scope` names, else `server`.
 *
 * @param {HTMLButtonElement} button
 * @returns {import("app/folder-picker").FolderPickerScope}
 */
function directoryScope(button) {
    const named = button.dataset.directoryScope;

    return named === undefined || named === "" ? "server" : pickerScope(named);
}

/**
 * @param {HTMLInputElement} input
 * @returns {string}
 */
function startingDirectory(input) {
    const configured = input.value.trim();
    if (configured !== "") {
        return configured;
    }

    return input.closest(".control-affix")?.getAttribute("title")?.trim() || "";
}

/**
 * @param {HTMLInputElement} input
 * @param {string} selected
 */
function writeDirectory(input, selected) {
    input.value = selected;
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
}
