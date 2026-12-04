/**
 * The Only When panel of a style: the condition rows that decide which files, or which tracks,
 * the style applies to. The rows are built when the panel opens.
 */

import {badgeHtml} from "app/badge";
import {createEmptyRule, createMediaSuggest, isBlankRule, normalizeRule, rulesWithout} from "app/condition-catalog";
import {createConditionRows} from "app/condition-rows";
import {escapeHtml} from "app/core";
import {formatCount} from "app/count-formatter";
import {iconHtml} from "app/icons";
import {TASK_RESULT_SOURCE} from "app/task-result-conditions";

/** What the When cell reads. */
const ALWAYS = {label: "Always"};
const ONLY_WHEN = {label: "Only When"};

/** @param {*} raw @returns {Array<*>} */
export function normalizeWhen(raw) {
    return (Array.isArray(raw) ? raw : []).map((rule) => normalizeRule(rule));
}

/** @param {*} rule @returns {boolean} whether a rule names what it compares */
const isComplete = (rule) => Boolean(rule?.source) && Boolean(rule?.field);

/**
 * The rules a save sends, which are all but the blank rows. A save refuses one that is incomplete.
 *
 * @param {*} style
 * @returns {Array<*>}
 */
export function filledWhen(style) {
    return rulesWithout(style.when, isBlankRule);
}

/**
 * The cell that says when a style applies.
 *
 * @param {*} style @param {boolean} isOpen @returns {string}
 */
export function whenButtonHtml(style, isOpen) {
    const count = style.when.filter((rule) => isComplete(rule) && rule.enabled !== false).length;
    return `<button class="btn btn--sm style-when-trigger${count > 0 ? " btn--active" : ""}" type="button" data-rule-id="${escapeHtml(style.id)}"
        data-action="toggle-when" aria-expanded="${isOpen}" data-tooltip="Choose the files and tracks the style applies to">
        ${iconHtml("filter-match")}<span>${escapeHtml((count > 0 ? ONLY_WHEN : ALWAYS).label)}</span>${count > 0 ? badgeHtml(formatCount(count), {tone: "accent", small: true}) : ""}</button>`;
}

/** @param {*} style @returns {string} the panel under the row of a style whose panel is open */
export function whenPanelHtml(style) {
    const id = escapeHtml(style.id);
    return `<div class="style-when">
        <div class="style-when-head"><strong>Only When</strong>
            <span class="field-help">The style applies where these conditions match.</span>
            <button class="btn btn--ghost btn--sm" type="button" data-action="clear-when" data-rule-id="${id}">Remove</button>
        </div>
        <div id="${whenRowsId(style.id)}" class="shared-builder-rows"></div>
    </div>`;
}

/** @param {string} styleId @returns {string} */
const whenRowsId = (styleId) => "style-when-" + styleId;

/**
 * Creates the Only When panels of one builder. A panel's condition rows live as long as its
 * row does, and its open state as long as the builder holds the style.
 *
 * @param {{getStyle: (id: string) => *, getCatalog: () => Array<*>, getLookupData: () => *, isTrackSource: (style: *, source: string) => boolean, onChange: (id: string) => void}} host
 */
export function createStyleWhen(host) {
    /** @type {Set<string>} */
    const open = new Set();
    /** @type {Map<string, *>} the condition rows of each open panel, by style id */
    const engines = new Map();
    const catalog = () => host.getCatalog().filter((group) => group.group !== TASK_RESULT_SOURCE);

    /** @param {string} id @returns {*} */
    const engineFor = (id) => {
        const existing = engines.get(id);
        if (existing) {
            return existing;
        }
        const engine = createConditionRows({
            containerId: whenRowsId(id),
            getCatalog: catalog,
            getLookupData: host.getLookupData,
            getRules: () => host.getStyle(id)?.when || [],
            setRules: (rules) => {
                const style = host.getStyle(id);
                if (style) {
                    style.when = rules;
                }
            },
            onChange: () => host.onChange(id),
            features: {connector: true, drag: true, fieldComparison: true},
            defaultTrack: (source) => host.isTrackSource(host.getStyle(id), source) ? "same" : undefined,
            sameTrackTitle: (source) => host.isTrackSource(host.getStyle(id), source)
                ? "The cell's own track, and the one track every Same rule on this source must match"
                : undefined,
            suggest: createMediaSuggest({getCatalog: catalog, getLookupData: host.getLookupData}),
        });
        engines.set(id, engine);
        return engine;
    };

    return {
        /** @param {string} id */
        isOpen: (id) => open.has(id),

        /** Opens or closes a style's panel. An empty one opens with one rule. @param {string} id */
        toggle: (id) => {
            if (open.delete(id)) {
                return;
            }
            const style = host.getStyle(id);
            if (style && style.when.length === 0) {
                style.when = [createEmptyRule()];
            }
            open.add(id);
        },

        /** Removes a style's conditions and closes its panel. @param {string} id */
        clear: (id) => {
            const style = host.getStyle(id);
            if (style) {
                style.when = [];
            }
            open.delete(id);
            engines.delete(id);
        },

        /** Draws the condition rows of a style whose row was just drawn. @param {string} id */
        mount: (id) => {
            if (open.has(id)) {
                engineFor(id).render();
            }
        },

        /** Destroys the condition rows of a row about to be removed. @param {string} id */
        release: (id) => engines.get(id)?.releaseRows(),

        /** Commits text typed and not yet committed in every open panel, and says whether all of it was. */
        flush: () => [...engines].map(([id, engine]) => {
            const container = document.getElementById(whenRowsId(id));
            return !container || engine.flushPendingText(container);
        }).every((isRead) => isRead),

        /** Forgets every panel, when the builder loads another preset. */
        reset: () => {
            open.clear();
            engines.clear();
        },
    };
}
