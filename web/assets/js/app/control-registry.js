/**
 * Client helpers for the Media Table controls.
 *
 * It reads the descriptors and the gate values from `window.mediaUiBootstrap`, which the
 * server emits from MediaControlRegistry, and exports the one JS API for reading and writing
 * a control's value and for building the persisted payload, the request params and the
 * shareable URL params.
 *
 * It is the authority for a control's DOM id, which comes from `descriptor.domId`. No other
 * module spells one out.
 */

const _bootstrap = window.mediaUiBootstrap;

/** @type {Array<{key: string, domId: string, queryParam: string, settingKey: string|null, scope: string, gate: string|null, multiValue: boolean, inShareableUrl: boolean, default: string}>} */
const _descriptors = (_bootstrap && _bootstrap.controlRegistry) ? _bootstrap.controlRegistry : [];

/** @type {Record<string, string>} */
const _gates = (_bootstrap && _bootstrap.controlGates) ? _bootstrap.controlGates : {};

// --- The column preset on screen ---

/** The toolbar's column preset field, which holds the preset of what the table shows. */
const SHOWN_PRESET_ID = "column-preset-id";

/** @returns {boolean} whether the table shows titles */
export function showsTitles() {
    return document.querySelector('#media-table-wrapper .virtual-table-shell[data-view="posters"]') !== null;
}

/**
 * The control the toolbar's column preset is, because the Posters view remembers one of its own. A
 * page drawn without its rows says which before the table does.
 */
let shownPresetControl = _bootstrap?.showsTitles ? "posters_column_preset" : "column_preset";

/** Writes the toolbar's column preset into its control, which a request and the remembered state read. */
export function parkShownColumnPreset() {
    const descriptor = getDescriptor(shownPresetControl);
    const shown = /** @type {HTMLInputElement | null} */ (document.getElementById(SHOWN_PRESET_ID));
    if (descriptor && shown?.value) {
        writeControlValue(descriptor, shown.value);
    }
}

/**
 * Puts the column preset of the table just drawn in the toolbar's field, when the table went from
 * titles to files or back. Each keeps its own.
 *
 * @returns {string | null} the preset now shown, or null when it stayed
 */
export function followShownColumnPreset() {
    const control = showsTitles() ? "posters_column_preset" : "column_preset";
    if (control === shownPresetControl) {
        return null;
    }
    parkShownColumnPreset();
    shownPresetControl = control;
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    const id = shell instanceof HTMLElement ? shell.dataset.columnPresetId || "" : "";
    const shown = /** @type {HTMLInputElement | null} */ (document.getElementById(SHOWN_PRESET_ID));
    if (shown) {
        shown.value = id;
    }
    return id;
}

// --- Public API ---

/** @returns {Array<{key: string, domId: string, queryParam: string, settingKey: string|null, scope: string, gate: string|null, multiValue: boolean, inShareableUrl: boolean, default: string}>} */
export function getDescriptors() {
    return _descriptors;
}

/**
 * @param {string} key
 * @returns {{key: string, domId: string, queryParam: string, settingKey: string|null, scope: string, gate: string|null, multiValue: boolean, inShareableUrl: boolean, default: string}|undefined}
 */
export function getDescriptor(key) {
    return _descriptors.find((d) => d.key === key);
}

/**
 * A persistent gate is on when its setting value is 'last_used'. A control with no gate is
 * never gated.
 *
 * @param {{gate: string|null}} descriptor
 * @returns {boolean}
 */
export function isGateOn(descriptor) {
    if (!descriptor.gate) {
        return false;
    }
    return _gates[descriptor.gate] === "last_used";
}

/**
 * Reads the current value of a control from the DOM.
 *
 * @param {{domId: string, multiValue: boolean, key: string}} descriptor
 * @returns {string}
 */
export function readControlValue(descriptor) {
    const el = document.getElementById(descriptor.domId);
    if (!el) {
        return "";
    }

    // detail_visible uses the hidden attribute on the panel, not a form value. A panel folded
    // only until a library holds a file still stands for the user's choice, which is visible.
    if (descriptor.key === "detail_visible") {
        return el.hasAttribute("hidden") && el.dataset.awaitsFiles !== "1" ? "0" : "1";
    }

    // For multi-value controls like styles and library, read the hidden input's raw value.
    if (descriptor.multiValue) {
        const input = /** @type {HTMLInputElement | null} */ (el);
        return input ? input.value : "";
    }


    const formEl = /** @type {HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | null} */ (el);
    return formEl && "value" in formEl ? formEl.value : "";
}

/**
 * Writes a value into a control's DOM element.
 *
 * @param {{domId: string, multiValue: boolean, key: string}} descriptor
 * @param {string} value
 */
export function writeControlValue(descriptor, value) {
    const el = document.getElementById(descriptor.domId);
    if (!el) {
        return;
    }

    if (descriptor.key === "detail_visible") {
        if (value === "1") {
            el.removeAttribute("hidden");
        } else {
            el.setAttribute("hidden", "");
        }
        return;
    }

    // For the library control, __all__ means every library and stores as an empty string.
    if (descriptor.key === "library" && value === "__all__") {
        const formElLib = /** @type {HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | null} */ (el);
        if (formElLib && "value" in formElLib) {
            formElLib.value = "";
        }
        return;
    }

    const formEl = /** @type {HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | null} */ (el);
    if (formEl && "value" in formEl) {
        formEl.value = value;
    }
}

/** @type {Map<string, string>} the value the remembered state keeps for a control in place of the one on screen */
const _heldPersistedValues = new Map();

/**
 * Keeps `value` in the remembered state of the control `key` in place of the value on screen, or
 * ends that with null. `app/library-view` holds the person's own view while a library's view shows,
 * because a library's view is never remembered as theirs.
 *
 * @param {string} key
 * @param {string | null} value
 */
export function holdPersistedValue(key, value) {
    if (value === null || value === "") {
        _heldPersistedValues.delete(key);
    } else {
        _heldPersistedValues.set(key, value);
    }
}

/**
 * Builds the URLSearchParams for the remembered-state post.
 *
 * Only a persistent control whose gate is on, or that has none, is included. A multi-value control always sends
 * its value, empty included, so a clear is persisted. A value {@link holdPersistedValue} holds
 * takes the place of the one on screen.
 *
 * @returns {URLSearchParams}
 */
export function collectPersistedPayload() {
    parkShownColumnPreset();
    const params = new URLSearchParams();
    for (const d of _descriptors) {
        if (d.scope !== "persistent") {
            continue;
        }
        if (d.gate && !isGateOn(d)) {
            continue;
        }
        const value = _heldPersistedValues.get(d.key) ?? readControlValue(d);
        if (!d.multiValue && value === "") {
            continue;
        }
        params.set(d.queryParam, value);
    }
    return params;
}

/**
 * Builds the URLSearchParams for the full table-fetch request, including a control of every
 * scope.
 *
 * @returns {URLSearchParams}
 */
export function collectRequestParams() {
    parkShownColumnPreset();
    const params = new URLSearchParams();
    for (const d of _descriptors) {
        const value = readControlValue(d);
        // A fetch describes itself, so every persistent control is present
        // and the server never falls back to shared app_settings state mid-session. Omitting
        // a control is a shareable-URL nicety that applies to an ephemeral one.
        if (d.scope === "persistent") {
            // An empty single-value control means the DOM carries no value, because its
            // element is missing or uninitialized. Omit it so the server's settings-driven
            // fallback applies. Empty carries meaning for a multiValue control alone, where "" is a cleared
            // state that has to overwrite a stale stored value, and it is always sent.
            if (!d.multiValue && value === "") {
                continue;
            }
            params.set(d.queryParam, value);
        } else if (value === "" || value === d.default) {
            continue;
        } else {
            params.set(d.queryParam, value);
        }
    }
    return params;
}

/**
 * Builds the URLSearchParams for the shareable URL that history.pushState writes. Only a
 * control with `inShareableUrl` set is included.
 *
 * @returns {URLSearchParams}
 */
export function collectShareableUrlParams() {
    const params = new URLSearchParams();
    for (const d of _descriptors) {
        if (!d.inShareableUrl) {
            continue;
        }
        const value = readControlValue(d);
        if (value === "" || value === d.default) {
            continue;
        }
        params.set(d.queryParam, value);
    }
    return params;
}

/** The places and lenses a link built on the server needs to keep what a left click keeps. */
const TAB_STATE_CONTROLS = ["path", "title", "library", "filter_preset", "task_results", "q", "temp_filters", "additional_files"];

/**
 * The tab's places and lenses, which a request for a list of links sends so the server can
 * name in each href what the left click keeps. App\Web\Presenters\JumpLinks reads them. Each
 * goes under `tab_` and its URL name, so it never meets a field of the list's own, such as
 * the path of a favorite being saved or the top search's query.
 *
 * Every library is named `__all__`, because a blank value says nothing and the server would
 * restore the remembered library. The preset is named even at No Preset for the same reason.
 * A page without the media table has no controls and sends nothing.
 *
 * @returns {Record<string, string>}
 */
export function collectTabState() {
    /** @type {Record<string, string>} */
    const state = {};
    for (const key of TAB_STATE_CONTROLS) {
        const d = getDescriptor(key);
        if (!d || !document.getElementById(d.domId)) {
            continue;
        }
        const value = readControlValue(d).trim();
        if (key === "library") {
            state[`tab_${d.queryParam}`] = value === "" ? "__all__" : value;
        } else if (value !== "" && (key === "filter_preset" || value !== d.default)) {
            state[`tab_${d.queryParam}`] = value;
        }
    }
    return state;
}

/**
 * Applies each descriptor's default to its DOM element. The bootstrap parse calls it to
 * restore the control state.
 */
export function applyDescriptorsToDom() {
    for (const d of _descriptors) {
        writeControlValue(d, d.default);
    }
}
