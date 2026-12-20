/**
 * Empty-field hints for the column, filter and style builders.
 *
 * It marks a builder dropdown's field options that hold no data anywhere in the library, so
 * a field that will never match is visible at a glance. The marker is a hint, so a missing
 * or late one is harmless and every check errs toward leaving an option unmarked, because an
 * empty marker on a populated field is the one thing to avoid.
 *
 * Only a field is marked. A source or group option is left undecorated, because the source
 * combobox already carries a per-source family icon and a second glyph on the row reads as
 * clutter.
 *
 * `appState.fieldPopulation` is the one source, mapping "group.field" to whether the field
 * holds data. It is fetched once per group per page from /ui/media/field-population and
 * memoized on the client.
 *
 * Nothing about these hints belongs on the page-load path. An eager tier that embedded a
 * group-level map in the page payload cost a per-group probe on every /media render, which
 * twice became a full-table scan after unrelated schema work, and bought only a premarked
 * empty source's fields and a skipped fetch. The server's pass over an empty table is the
 * cheapest one it runs and returns the same verdicts.
 *
 * A marker key matches a builder option key byte for byte. The column builder uses
 * `column_key`, which is already "group.field", and the filter and style builders use each
 * field's `key`, which is `source.field`.
 */

import {requestJson} from "app/json-request";
import {appState} from "app/state";
import {TASK_RESULT_SOURCE} from "app/task-result-conditions";

/** Muted icon that must read "no data", not "error", so it shares no shape with a failure. */
const EMPTY_ICON = "fa-solid fa-minus";
const EMPTY_OPTION_CLASS = "combobox-option--empty";
const EMPTY_FIELD_TITLE = "No data in this field.";

/**
 * Says whether the server reported this field as empty. An absent or not yet fetched entry
 * reads as false and leaves the option unmarked.
 * @param {string} fieldKey "group.field"
 * @returns {boolean}
 */
export function isFieldEmpty(fieldKey) {
    return appState.fieldPopulation?.[fieldKey] === false;
}

/**
 * Merges the empty-marker properties onto a ComboboxOption in place.
 * @param {import('app/combobox').ComboboxOption} option
 * @param {string} title
 * @returns {import('app/combobox').ComboboxOption}
 */
function applyEmptyMarker(option, title) {
    option.icon = EMPTY_ICON;
    option.optClass = option.optClass ? option.optClass + " " + EMPTY_OPTION_CLASS : EMPTY_OPTION_CLASS;
    option.title = option.title ? title + "\n" + option.title : title;
    return option;
}

/**
 * Decorates a field option when the field is empty.
 *
 * The option stays selectable, because the marker is a hint rather than a disable.
 * @param {import('app/combobox').ComboboxOption} option
 * @param {string} fieldKey full "group.field" key (matches the server map)
 * @returns {import('app/combobox').ComboboxOption}
 */
export function decorateFieldOption(option, fieldKey) {
    if (isFieldEmpty(fieldKey)) {
        applyEmptyMarker(option, EMPTY_FIELD_TITLE);
    }
    return option;
}

/** @param {string} groupKey @returns {boolean} */
function isGroupFetched(groupKey) {
    const prefix = groupKey + ".";
    // The same defensive read as isFieldEmpty. This runs on every builder render, and a map
    // that is not initialized yet means not fetched rather than a TypeError.
    return Object.keys(appState.fieldPopulation || {}).some((k) => k.startsWith(prefix));
}

/**
 * The queue that serializes the field-population fetches.
 *
 * A builder open fires one request per group it uses, which is 7 to 9 for a wide preset.
 * Even with a warm server cache the first open after a data change recomputes several
 * aggregates of a few seconds each, and firing them together occupies the worker pool at the
 * moment Save is clicked, so the Save request queues behind them. These hints are
 * decorative, so their order and their latency do not matter, while a Save clicked among
 * them needs a free worker. At most one field-population fetch is therefore in flight and
 * the rest are queued on the client and drained one at a time.
 *
 * `appState._fieldPopulationFetching` keeps its meaning for other readers as the set of
 * groups with a request in flight or queued, and the queue adds the order and the
 * single-flight latch on top.
 *
 * @typedef {{ group: string, onLoaded: (() => void) | undefined}} PendingFetch
 */
/** @type {PendingFetch[]} */ const fetchQueue = [];
let fetchInFlight = false;

/**
 * Makes sure the population map for a group has been fetched.
 *
 * Nothing waits on it: there is no spinner, no error toast and no blocking, and an endpoint
 * that does not answer leaves the builders unmarked. The response is merged into
 * `appState.fieldPopulation` and `onLoaded` runs once, so the caller rerenders with the
 * fresh markers.
 *
 * A group already fetched, in flight or queued is skipped. Any other group is appended to
 * the {@link fetchQueue} and the drain is started, and one fetch runs at a time.
 *
 * A group whose table holds no rows takes the same path. The server's pass over an empty
 * table is the cheapest one it runs, and skipping it cost a probe on every page render, which
 * the module docblock covers.
 *
 * @param {string} groupKey
 * @param {() => void} [onLoaded]
 */
export function ensureGroupFieldPopulation(groupKey, onLoaded) {
    if (!groupKey || isGroupFetched(groupKey)) {
        return;
    }
    // A calculated group has no backing table to probe. The population endpoint is a
    // per-table aggregate that knows about blanks, so asking it about a derived value logs
    // an unknown-group warning and comes back empty.
    if (groupKey.startsWith("calc_")) {
        return;
    }
    // A run's recorded values are no table either, and every one of them holds data.
    if (groupKey === TASK_RESULT_SOURCE) {
        return;
    }
    if (appState._fieldPopulationFetching.has(groupKey)) {
        return;
    }
    appState._fieldPopulationFetching.add(groupKey);
    fetchQueue.push({group: groupKey, onLoaded});
    drainFetchQueue();
}

/**
 * Starts the next queued fetch when nothing is in flight.
 *
 * Each fetch settles, on success or on failure, before the next begins, so the requests land
 * one at a time. A rejected fetch still advances the queue.
 */
function drainFetchQueue() {
    if (fetchInFlight) {
        return;
    }
    const next = fetchQueue.shift();
    if (!next) {
        return;
    }
    fetchInFlight = true;

    requestJson("/ui/media/field-population?group=" + encodeURIComponent(next.group), {headers: {Accept: "application/json"}})
        .then((result) => (result.ok ? result.data : null))
        .then((payload) => {
            appState._fieldPopulationFetching.delete(next.group);
            if (payload && payload.ok === true && payload.data && typeof payload.data === "object") {
                if (!appState.fieldPopulation) {
                    appState.fieldPopulation = {};
                }
                Object.assign(appState.fieldPopulation, payload.data);
                if (typeof next.onLoaded === "function") {
                    next.onLoaded();
                }
            }
        })
        .catch(() => {
            appState._fieldPopulationFetching.delete(next.group);
        })
        .finally(() => {
            fetchInFlight = false;
            // Drain the next queued group. The queue is rechecked rather than assumed to
            // hold one, so an enqueue between two shifts is safe.
            drainFetchQueue();
        });
}

/**
 * The open surfaces a builder row render would close: a combobox menu, a token field menu,
 * the style builder's color popover inside a row, and the body-mounted icon and columns
 * pickers that a row's button owns and the render destroys with it.
 */
const OPEN_ROW_SURFACES = [
    ".combobox.is-open",
    ".token-field-menu:not([hidden])",
    ".color-popover:not([hidden])",
    ".icon-picker-panel:not([hidden])",
    ".columns-picker",
].join(", ");

/**
 * Reruns a builder's row render to paint markers that have just arrived, while nothing a row
 * owns is open and no token field holds the focus.
 *
 * A rerender rebuilds the comboboxes, the value fields and the icon pickers, so it would
 * close an open menu or picker and drop the text being typed into a value field. A skipped
 * refresh costs nothing, because the markers land on the next render.
 * @param {() => void} renderFn
 */
export function refreshMarkersWhenIdle(renderFn) {
    const focused = document.activeElement;
    if (document.querySelector(OPEN_ROW_SURFACES)
        || (focused instanceof Element && focused.closest(".token-field"))) {
        return;
    }
    renderFn();
}
