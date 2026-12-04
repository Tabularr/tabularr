import {FILTER_OPERATOR_LABELS, trackLabel} from "app/condition-catalog";
import {idValueLabel} from "app/condition-values";
import {getDescriptor, readControlValue, writeControlValue} from "app/control-registry";
import {dismissCtxDialog} from "app/context-menus";
import {beginJump, clearTaskResultsFilter, submitFilters} from "app/filters";
import {renderFilterPresetSelect, renderLibraryPresetSelect} from "app/presets";
import {appState} from "app/state";
import {conditionValueLabel, TASK_RESULT_SOURCE, taskResultConditionGroup} from "app/task-result-conditions";

/**
 * The temporary filter, which is a set of filter rules carried in the URL as
 * `?temp_filters=<json>` and merged with the active filter preset on the server.
 *
 * The rules take the shape the filter-preset builder authors, so anything the builder can
 * express is expressible here. This module owns the hidden input, the rule labels and the
 * delegated `[data-temp-filter]` click handler that lets any link in the page apply one.
 *
 * The chip is not owned here. A temporary filter is shown as an ordinary filter chip in the
 * path-nav breadcrumbs, and in the empty-table overlay, beside the search, preset and library
 * chips, which filter-chips.js owns. Both render off the table fetch as every other chip
 * does, so applying or clearing one needs no chip bookkeeping in this module.
 */

/** Each operator, against its glyph: the filter builder's, and the ones a comparison and a URL add. */
const OPERATOR_GLYPHS = {
    ...FILTER_OPERATOR_LABELS,
    percent_above_gte: "at least % above",
    percent_below_gte: "at least % below",
    percent_difference_gt: "differs by %",
    in: "in",
};

/** @returns {{key: string, domId: string, multiValue: boolean}|undefined} */
function tempFilterDescriptor() {
    return getDescriptor("temp_filters");
}

/**
 * The active temporary filter's rules.
 *
 * @returns {Array<Object>} empty where there is no temporary filter, or where it is
 *                          unreadable, because the chip never throws on a hand-edited URL
 */
export function getTempFilterRules() {
    const descriptor = tempFilterDescriptor();
    if (!descriptor) {
        return [];
    }

    const raw = String(readControlValue(descriptor) || "").trim();
    if (raw === "") {
        return [];
    }

    try {
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

/**
 * Replaces the temporary filter and fetches the table again.
 *
 * It replaces rather than appends, because a chip click asks to see one thing and an
 * accumulated filter nobody asked for is confusing. The wire format is a rule list, so a
 * temporary filter of several rules works, which the `und` language chip relies on by sending
 * two, and an additive behavior can be built later without changing the format.
 *
 * @param {Array<Object>} rules
 * @param {{silent?: boolean}} [opts] with silent, the input is updated and the table is not fetched
 */
export function setTempFilterRules(rules, opts) {
    const descriptor = tempFilterDescriptor();
    if (!descriptor) {
        return;
    }

    const list = Array.isArray(rules) ? rules : [];
    writeControlValue(descriptor, list.length > 0 ? JSON.stringify(list) : "");

    if (!opts || !opts.silent) {
        appState._nextTableFetchReason = "tempFilter";
        submitFilters();
    }
}

/** Clears the temporary filter and fetches the table again. */
export function clearTempFilter() {
    setTempFilterRules([]);
}

/** Opens the filter builder, seeded with the active temporary filter's rules. */
export function editTempFilter() {
    // The import is lazy, because the filter builder is a large module and the chip is rarely
    // edited.
    void import("app/filter-builder").then((m) => {
        void m.openFilterBuilderWithRules(getTempFilterRules());
    });
}

/**
 * Splits one rule into a chip's muted key and its accent value, such as a key of
 * "Video · Format: " and a value of "AV1". A rule on one track names it, as in
 * "Audio · Track 2 · Language: ".
 *
 * The label projection uses the builder catalog's source, so no field name is written here.
 *
 * The operator lives in the key rather than in the value. The value slot holds the thing the
 * reader recognizes, and it is what the accent color picks out. An equals sign drops to a
 * plain colon, because it otherwise reads as builder syntax where the other chips read as
 * prose, such as "Library: Movies". A value that is an id reads by the name of its row.
 *
 * @param {Object} rule
 * @returns {{key: string, value: string}} the value is "" where the rule is unreadable
 */
export function describeTempFilterRule(rule) {
    const source = String(rule?.source || "");
    const field = String(rule?.field || "");
    if (source === "" || field === "") {
        return {key: "", value: ""};
    }

    // A recorded value takes its labels from the run in view, and its group alone elsewhere.
    const group = (source === TASK_RESULT_SOURCE ? taskResultConditionGroup() : null)
        ?? (appState.conditionLabels || []).find((g) => g.group === source);
    const groupLabel = String(group?.label || "");
    const fieldMeta = (group?.fields || []).find((f) => f.field === field);
    const fieldLabel = String(fieldMeta?.label || field);
    // The server ignores a track on a source without tracks, so the chip does too.
    const track = group?.multi_track ? trackLabel(rule?.track) : "";
    const scope = [groupLabel, track].filter((part) => part !== "").join(" · ");
    const prefix = scope !== "" ? `${scope} · ${fieldLabel}` : fieldLabel;

    const operator = String(rule?.operator || "");
    // An own-property check rather than a bare index, because the rules come from the URL and
    // a hand-edited operator such as "constructor" otherwise reads Object.prototype and puts
    // a function's source on the chip rather than falling back to the raw operator.
    const glyph = Object.prototype.hasOwnProperty.call(OPERATOR_GLYPHS, operator)
        ? OPERATOR_GLYPHS[operator]
        : operator;

    const values = Array.isArray(rule?.values) ? rule.values.map((v) => idValueLabel(appState.filterLookupData, fieldMeta, conditionValueLabel(fieldMeta, String(v)))) : [];
    if (rule?.compare_to && typeof rule.compare_to === "object") {
        const rightSource = String(rule.compare_to.source || "");
        const rightField = String(rule.compare_to.field || "");
        const rightGroup = (appState.conditionLabels || []).find((g) => g.group === rightSource);
        const rightMeta = (rightGroup?.fields || []).find((f) => f.field === rightField);
        const rightGroupLabel = String(rightGroup?.label || rightSource);
        const rightFieldLabel = String(rightMeta?.label || rightField);
        const percent = String(rule.percent || "");
        const suffix = percent !== "" ? ` ${percent}%` : "";
        return {
            key: `${prefix} ${glyph}${suffix}: `,
            value: rightGroupLabel !== "" ? `${rightGroupLabel} · ${rightFieldLabel}` : rightFieldLabel,
        };
    }
    if (values.length === 0) {
        // A valueless operator, such as is_empty and is_not_empty, is itself the value.
        return {key: `${prefix} `, value: glyph};
    }

    return {
        key: operator === "eq" ? `${prefix}: ` : `${prefix} ${glyph} `,
        value: values.join(", "),
    };
}

/**
 * Points the whole table at a temporary filter and nothing else.
 *
 * A temporary filter is a scope rather than a condition stacked on the current view. Every
 * caller means to show these rows, and the count a caller quotes, from a tooltip's number or
 * a search hit, is computed with no folder and no text search, so both are cleared here
 * rather than left to combine with the new rules and produce an empty table nobody asked for.
 * The task results view goes for the same reason, and because a new tab opened from the link
 * never restores it. The caller clears the preset and library scopes, because it knows whether
 * it means the whole library or the inside of one.
 *
 * `lensOnly` is the exception, and it belongs to the path-nav tags list, a lens that
 * replaces the temporary filter alone. Its caller has already made any jump the tag
 * setting asks for, per docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
 *
 * @param {Array<Object>} rules
 * @param {{lensOnly?: boolean}} [opts]
 */
function applyTempFilterScope(rules, opts) {
    if (opts?.lensOnly) {
        setTempFilterRules(rules);
        return;
    }

    const pathInput = /** @type {HTMLInputElement|null} */ (document.getElementById("filter-path"));
    if (pathInput) {
        pathInput.value = "";
    }
    // submitFilters() copies path-nav-input over filter-path before every fetch, so this is
    // the load-bearing clear, and the breadcrumbs render off it after the swap.
    const pathNavInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = "";
    }

    const qInput = /** @type {HTMLInputElement|null} */ (document.getElementById("filter-q"));
    if (qInput) {
        qInput.value = "";
    }
    const topSearch = /** @type {HTMLInputElement|null} */ (document.getElementById("top-search"));
    if (topSearch) {
        topSearch.value = "";
    }

    clearTaskResultsFilter();
    setTempFilterRules(rules);
}

/**
 * Points the filter-preset control at one preset id, in all four of its homes.
 *
 * `#preset-id` is the canonical element, because submitFilters() copies it over
 * `#filter-preset-id` before every fetch, so writing the descriptor's input alone is undone
 * before the request is built. parseBootstrap() reads mediaUiBootstrap again on every table
 * swap, including the one the caller is about to trigger.
 *
 * @param {string} presetId
 */
function writeFilterPreset(presetId) {
    const presetDescriptor = getDescriptor("filter_preset");
    if (presetDescriptor) {
        writeControlValue(presetDescriptor, presetId);
    }
    const presetInput = /** @type {HTMLInputElement|null} */ (document.getElementById("preset-id"));
    if (presetInput) {
        presetInput.value = presetId;
    }
    appState.currentFilterPresetId = presetId;
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentFilterPresetId = presetId;
    }
    renderFilterPresetSelect();
}

/**
 * Points the library control at one library scope, where `__all__` clears it.
 *
 * @param {string} libraryIds
 */
function writeLibraryScope(libraryIds) {
    const libraryDescriptor = getDescriptor("library");
    if (!libraryDescriptor) {
        return;
    }
    writeControlValue(libraryDescriptor, libraryIds);
    // This mirrors initLibraryPresetCombo()'s subscriber without its fetch, keeping the
    // combobox display in step with the hidden input.
    renderLibraryPresetSelect();
}

/**
 * Applies a temporary filter chosen from the top-search dropdown, which is an artist or a
 * person, the hits that span folders and so cannot be opened by path.
 *
 * With `allLibraries` it first jumps to every library, as docs/MEDIA_CONTROL_REGISTRY.md
 * "Places, lenses and view settings" states for a top search. Without it the places stay.
 * Either way the picked rules replace the temporary filter, and the typed query goes,
 * because the suggestion answers it.
 *
 * @param {Array<Object>} rules
 * @param {{allLibraries: boolean}} opts the answer of `ui.top_search_all_libraries`
 */
export function applySearchHintFilter(rules, opts) {
    if (!Array.isArray(rules) || rules.length === 0) {
        return;
    }
    if (opts.allLibraries) {
        beginJump("all_libraries");
    }
    const qInput = /** @type {HTMLInputElement|null} */ (document.getElementById("filter-q"));
    if (qInput) {
        qInput.value = "";
    }
    const topSearch = /** @type {HTMLInputElement|null} */ (document.getElementById("top-search"));
    if (topSearch) {
        topSearch.value = "";
    }
    setTempFilterRules(rules);
}

/**
 * Applies the temporary filter a URL encodes, in place.
 *
 * The caller's element is an `<a>` whose href encodes the filter, so it works on a middle
 * click, in a new tab and with scripting off. Applying it here avoids a page reload where the
 * click lands on the Media Table, which is where the library panel lives. The href stays
 * the one source of truth: the rules, the preset and the library scope are read back out of
 * it, and a scope the href does not name is left as it is.
 *
 * A work folder view is left to the browser. The page renders it without the path bar and
 * the library picker, so only a page load can leave it, and the href lands where a new tab
 * would.
 *
 * @param {string} href
 * @param {{lensOnly?: boolean}} [opts] with lensOnly, the link replaces the temporary filter
 *        and leaves the folder and the search as they are
 * @returns {boolean} true when it was handled in the page
 */
export function applyTempFilterFromUrl(href, opts) {
    if (!opts?.lensOnly && Number(/** @type {HTMLInputElement|null} */ (document.getElementById("filter-work-folder-id"))?.value || 0) > 0) {
        return false;
    }

    let url;
    try {
        url = new URL(href, window.location.origin);
    } catch {
        return false;
    }

    const raw = url.searchParams.get("temp_filters");
    if (!raw) {
        return false;
    }

    let rules;
    try {
        rules = JSON.parse(raw);
    } catch {
        return false;
    }
    if (!Array.isArray(rules) || rules.length === 0) {
        return false;
    }

    // A chip link resets the filter preset, so the row count matches the number the tooltip
    // showed, and the link says so rather than this module assuming it.
    const presetParam = url.searchParams.get("filter_preset_id");
    if (presetParam) {
        writeFilterPreset(presetParam);
    }

    const libraryParam = url.searchParams.get("library_ids");
    if (libraryParam) {
        writeLibraryScope(libraryParam);
    }

    applyTempFilterScope(rules, opts);
    return true;
}

/** True once the delegated link listener is attached to the document, which happens once. */
let _linksBound = false;

/**
 * Binds one delegated listener for every present and future `[data-temp-filter]` link. The
 * tooltip tables are rendered again by an HTMX swap, so a per-element binding goes stale. It
 * is guarded, so a repeated init, from page-init reentry or from a test, cannot stack
 * listeners and apply a click twice.
 */
export function initTempFilter() {
    if (_linksBound) {
        return;
    }
    _linksBound = true;
    document.addEventListener("click", (event) => {
        const target = /** @type {Element|null} */ (event.target);
        const anchor = /** @type {HTMLAnchorElement|null} */ (target?.closest?.("a[data-temp-filter]"));
        if (!anchor) {
            return;
        }
        // The browser handles a modified click, which opens a new tab or window.
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }
        if (applyTempFilterFromUrl(anchor.href)) {
            event.preventDefault();
            // A link inside a modal, such as the library-stats breakdown, has filtered the
            // table behind it, and leaving the modal up hides the result it was clicked for.
            // It is dismissed after the rules are applied rather than before, because the
            // href is read off the anchor the dismissal detaches.
            if (anchor.closest(".modal-backdrop")) {
                dismissCtxDialog();
            }
        }
    });
}
