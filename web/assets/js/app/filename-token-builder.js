/**
 * The collapsible token builder under the Bulk Rename Template editor.
 *
 * Closed it is one row of category chips. Clicking a category opens a fixed-height
 * drawer of that category's tokens, token on the left and the first selected file's
 * sample on the right, with the highlighted token's modifiers beside them. The drawer
 * sits directly under the chip editor, so the editor and the preview stay visible while
 * a token lands.
 *
 * Library Fields lists its sources down the left as the preset builders' source menu does,
 * with the same order, families, and icons, because both read the one annotated catalog. A
 * source with nothing behind it, such as a provider's Details group while every connection
 * keeps Standard, is left out unless the template names it, and then it is grayed with the
 * sentence that says what brings it.
 *
 * The catalog comes from `App\Library\Rename\FilenameTemplateTokenTable`, and the
 * samples and the rendered preview come from the same engine the preview list uses, so
 * a row can never promise a value the rename would not produce.
 */

import {badgeClass} from "app/badge";
import {columnCategoryHeadingHtml, sourceEntries} from "app/builder-columns";
import {calloutHtml} from "app/callout";
import {emptyLineHtml} from "app/empty-state";
import {parseParts, renderFilenameTemplate, requiredKeysFor, simplifyToken} from "app/filename-template";
import {logoHtml} from "app/logo";
import {searchFieldHtml} from "app/search-field";
import {sourceGroupsForReferences} from "app/source-options";

/** The key of the synthetic category holding this app's own `{group.field}` columns. */
const FIELDS_CATEGORY = "library_fields";

const FIELDS_NOTE = "Library fields print the indexed value, with multiple tracks joined by |. A field a filename cannot hold, such as a path, is listed and cannot be inserted.";

/**
 * Wrap goes inside the braces, so a blank value drops the brackets with it.
 * The `TAG_WRAPS` are the engine's `{tag-{Token}}` forms, each offered on the one token it names.
 */
const WRAP_OPTIONS = [
    {value: "none", label: "none", prefix: "", suffix: ""},
    {value: "brackets", label: "[ ]", prefix: "[", suffix: "]"},
    {value: "parens", label: "( )", prefix: "(", suffix: ")"},
    {value: "spaced-dash", label: "␣-␣", prefix: " - ", suffix: ""},
    {value: "dash", label: "-", prefix: "-", suffix: ""},
    {value: "dot", label: ".", prefix: ".", suffix: ""},
];

const TAG_WRAPS = [
    {value: "edition", label: "edition-{ }"},
    {value: "imdb", label: "imdb-{ }"},
    {value: "tmdb", label: "tmdb-{ }"},
    {value: "tvdb", label: "tvdb-{ }"},
];

const TRUNCATE_OPTIONS = [
    {value: "", label: "no"},
    {value: "30", label: "30"},
    {value: "50", label: "50"},
    {value: "-30", label: "-30"},
];

/**
 * Sentinel letters around a fragment the engine renders on its own.
 *
 * The engine trims the leading and trailing separators of a whole name, which would eat
 * the ` - ` of `{ - Episode Title}` and make three wrap choices look identical. The
 * letters keep the fragment mid-name, and they cannot be rewritten by the cleanup.
 */
const EDGE = "zz";

/**
 * Columns in the drawer, which is also how many column headers it carries. Library Fields
 * keeps one beside its list of sources, because a field's name, such as
 * `mediamanager_title.original_title`, needs the room.
 */
const GRID_COLUMNS = 2;

/**
 * The token an insert string names, which is the text before its formatter.
 * @param {string} insert
 * @returns {string}
 */
function tokenName(insert) {
    const colon = insert.indexOf(":");
    return colon === -1 ? insert : insert.slice(0, colon);
}

/**
 * The formatter an insert string carries, empty when it has none.
 * @param {string} insert
 * @returns {string}
 */
function tokenFormatter(insert) {
    const colon = insert.indexOf(":");
    return colon === -1 ? "" : insert.slice(colon + 1);
}

/**
 * The id a row is marked "in template" by.
 *
 * A padded number is its own row, so `{season:0}` and `{season:00}` are told apart by
 * their formatter. Every other formatter is a modifier the user chose, so the token
 * alone decides and `{Series Title:30}` still marks the Series Title row.
 *
 * @param {{insert: string, modifiers: string[]}} row
 * @returns {string}
 */
function rowTokenId(row) {
    const insert = String(row.insert);
    if (insert.includes(".")) {
        return insert;
    }
    const formatter = tokenFormatter(insert);
    const name = simplifyToken(tokenName(insert));
    if (formatter !== "" && !row.modifiers.includes("name")) {
        return name + ":" + formatter;
    }
    return name;
}

/**
 * The token ids a template names, as `simplified:formatter` and as `group.field`.
 * @param {string} template
 * @returns {Set<string>}
 */
function templateTokenIds(template) {
    const ids = new Set();
    for (const part of parseParts(String(template || ""))) {
        if (part.kind === "field") {
            ids.add(part.token);
            continue;
        }
        if (part.kind !== "naming" && part.kind !== "edition") {
            continue;
        }
        const key = simplifyToken(part.token);
        ids.add(key);
        ids.add(key + ":" + (part.formatter || ""));
    }
    return ids;
}

/**
 * @param {string} tag
 * @param {string} className
 * @param {string} [text]
 * @returns {HTMLElement}
 */
function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== undefined) {
        node.textContent = text;
    }
    return node;
}

/**
 * A button that never submits the surrounding rename form.
 * @param {string} className
 * @param {string} text
 * @returns {HTMLButtonElement}
 */
function button(className, text) {
    const node = /** @type {HTMLButtonElement} */ (el("button", className, text));
    node.type = "button";
    return node;
}

/**
 * The `{group.field}` categories, as one category whose groups are the sources down its left.
 * Each group keeps the catalog's own record as `source`, which says whether it is available.
 * @param {Array<Record<string, unknown>>} fieldGroups
 * @returns {{key: string, label: string, note: string, groups: Array<{key: string, label: string, source: Record<string, unknown>, rows: Array<Record<string, unknown>>}>}}
 */
function fieldCategory(fieldGroups) {
    const groups = [];
    for (const group of fieldGroups) {
        const options = Array.isArray(group.options) ? group.options : [];
        const rows = options.map((option) => ({
            insert: String(option.column_key || ""),
            key: String(option.column_key || ""),
            sample: "",
            required: false,
            unfillable: false,
            disabled: Boolean(option.disabled),
            disabledReason: String(option.disabled_reason || ""),
            blank: "blank for this file",
            modifiers: ["wrap"],
        })).filter((row) => row.insert !== "");
        if (rows.length > 0) {
            groups.push({key: String(group.key || ""), label: String(group.label || ""), source: group, rows});
        }
    }
    return {key: FIELDS_CATEGORY, label: "Library Fields", note: FIELDS_NOTE, groups};
}

/**
 * Builds the token builder into `host` and returns its handle.
 *
 * @param {HTMLElement} host
 * @param {{
 *   scopes: Record<string, {label: string, required?: Array<string>, categories: Array<Record<string, unknown>>}>,
 *   fieldGroups: Array<Record<string, unknown>>,
 *   onInsert: (raw: string) => void,
 *   getTemplate: () => string,
 *   getContext: () => {values: Record<string, unknown>, scope: string, filename: string}|null,
 *   tip?: import("app/callout").CalloutTip|null,
 * }} options The tip names the tip under the search, which the dialog leaves out once it was hidden.
 * @returns {{setScope: (scope: string) => void, getScope: () => string, close: () => void, refresh: () => void}}
 */
function createFilenameTokenBuilder(host, options) {
    const scopes = options.scopes || {};
    const fields = fieldCategory(Array.isArray(options.fieldGroups) ? options.fieldGroups : []);
    const scopeKeys = Object.keys(scopes);

    let scope = scopeKeys[0] || "";
    let openCategory = "";
    let fieldGroupKey = "";
    /** @type {Record<string, unknown>|null} */
    let selected = null;
    let mods = {wrap: "none", truncate: "", name: "FormatName"};
    let query = "";

    host.classList.add("br-builder");
    host.textContent = "";

    const bar = el("div", "br-builder-bar");
    const toggle = button("br-builder-toggle", "Insert");
    toggle.setAttribute("aria-expanded", "false");
    toggle.prepend(el("i", "fa-solid fa-caret-right br-builder-caret"));
    toggle.dataset.tooltip = "Show or hide the token list";
    const tabs = el("div", "br-builder-categories");
    tabs.setAttribute("role", "tablist");
    const scopeBox = el("div", "br-builder-scope");
    scopeBox.append(el("span", "br-group-label", "Scope"));
    const scopeSwitch = el("div", "segmented-control segmented-control--sm br-builder-scope-switch");
    scopeSwitch.setAttribute("role", "group");
    scopeSwitch.setAttribute("aria-label", "Token scope");
    scopeBox.append(scopeSwitch);
    bar.append(toggle, tabs, scopeBox);

    const panel = el("div", "br-builder-panel");
    panel.hidden = true;
    const list = el("div", "br-builder-list");
    const subtabs = el("div", "br-builder-groups");
    const grid = el("div", "br-builder-grid");
    const note = el("p", "br-builder-note");
    const foot = el("div", "br-builder-foot");
    foot.innerHTML = searchFieldHtml({small: true, attributes: {
        placeholder: "Search all categories", autocomplete: "off", spellcheck: "false", "aria-label": "Search tokens",
    }});
    const search = /** @type {HTMLInputElement} */ (foot.querySelector(".search-field-input"));
    if (options.tip) {
        foot.insertAdjacentHTML("beforeend", calloutHtml("Click a token to set its options. Double-click inserts it.", {
            tone: "guide", icon: "guide", small: true, extra: "br-builder-hint", tip: options.tip,
        }));
    }
    list.append(subtabs, grid, note, foot);

    const pane = el("div", "br-builder-options");
    panel.append(list, pane);
    host.append(bar, panel);

    /**
     * The field groups the list shows, in the source menu's order: every group with what it
     * needs, and a grayed group the template names, whose rows cannot be inserted and say what
     * brings it.
     * @returns {Array<{key: string, label: string, family: string, icon: *, iconTitle: string, disabled: boolean, title: string, rows: Array<Record<string, unknown>>}>}
     */
    function shownGroups() {
        const named = new Set();
        for (const part of parseParts(String(options.getTemplate() || ""))) {
            if (part.kind === "field") {
                named.add(part.group);
            }
        }
        const byKey = new Map(fields.groups.map((group) => [group.key, group]));
        return sourceEntries(sourceGroupsForReferences(fields.groups.map((group) => group.source), named)).flatMap((entry) => {
            const group = byKey.get(entry.source);
            if (!group) {
                return [];
            }
            const rows = entry.disabled
                ? group.rows.map((row) => ({...row, disabled: true, disabledReason: entry.title}))
                : group.rows;
            return [{
                key: group.key, label: entry.label, family: entry.family, icon: entry.icon,
                iconTitle: entry.iconTitle, disabled: entry.disabled, title: entry.title, rows,
            }];
        });
    }

    /** The group the list has open, which is the first one until another is chosen. */
    function openGroup() {
        const groups = shownGroups();
        return groups.find((item) => item.key === fieldGroupKey) || groups[0] || null;
    }

    /**
     * @returns {Array<Record<string, unknown>>}
     */
    function categories() {
        const scoped = scopes[scope] && Array.isArray(scopes[scope].categories) ? scopes[scope].categories : [];
        const out = scoped.slice();
        if (fields.groups.length > 0) {
            out.push(fields);
        }
        return out;
    }

    /**
     * @param {string} key
     * @returns {Record<string, unknown>|null}
     */
    function category(key) {
        return categories().find((item) => item.key === key) || null;
    }

    /**
     * The rows a category shows, which for Library fields is the chosen group's.
     * @param {Record<string, unknown>} cat
     * @returns {Array<Record<string, unknown>>}
     */
    function categoryRows(cat) {
        if (cat.key !== FIELDS_CATEGORY) {
            return Array.isArray(cat.rows) ? cat.rows : [];
        }
        const group = openGroup();
        return group ? group.rows : [];
    }

    /**
     * Renders one insert fragment through the rename engine against the first selected
     * file, so the builder never shows a value the rename would not produce.
     * @param {string} insert
     * @returns {string}
     */
    function renderFragment(insert) {
        const context = options.getContext();
        if (!context) {
            return "";
        }
        const rendered = renderFilenameTemplate(EDGE + insert + EDGE, context.values, {required: requiredKeysFor(scopes, context.scope)});
        const stem = rendered.stem || "";
        if (!stem.startsWith(EDGE) || !stem.endsWith(EDGE)) {
            return "";
        }
        return stem.slice(EDGE.length, stem.length - EDGE.length);
    }

    /**
     * The sample column for one row: the live value, the canned value when no file
     * context is loaded, and the reason it is blank otherwise.
     * @param {Record<string, unknown>} row
     * @returns {{text: string, blank: boolean}}
     */
    function sampleFor(row) {
        if (row.disabled) {
            return {text: String(row.disabledReason), blank: true};
        }
        if (row.unfillable) {
            return {text: String(row.blank), blank: true};
        }
        const context = options.getContext();
        if (!context) {
            const canned = String(row.sample || "");
            return canned === "" ? {text: String(row.blank), blank: true} : {text: canned, blank: false};
        }
        const live = renderFragment("{" + row.insert + "}");
        return live === "" ? {text: String(row.blank), blank: true} : {text: live, blank: false};
    }

    /**
     * The template text the options pane would insert for the highlighted row.
     * @param {Record<string, unknown>} row
     * @returns {string}
     */
    function buildInsert(row) {
        const modifiers = Array.isArray(row.modifiers) ? row.modifiers : [];
        let inner = String(row.insert);
        if (modifiers.includes("name")) {
            inner = tokenName(inner) + ":" + (mods.name || "FormatName");
        }
        if (modifiers.includes("truncate") && mods.truncate !== "") {
            inner += ":" + mods.truncate;
        }
        if (TAG_WRAPS.some((tag) => tag.value === mods.wrap)) {
            return "{" + mods.wrap + "-{" + inner + "}}";
        }
        const wrap = WRAP_OPTIONS.find((item) => item.value === mods.wrap) || WRAP_OPTIONS[0];
        return "{" + wrap.prefix + inner + wrap.suffix + "}";
    }

    /**
     * @param {Record<string, unknown>} row
     * @returns {Array<{value: string, label: string}>}
     */
    function wrapChoices(row) {
        const modifiers = Array.isArray(row.modifiers) ? row.modifiers : [];
        const out = WRAP_OPTIONS.map((item) => ({value: item.value, label: item.label}));
        for (const tag of TAG_WRAPS) {
            if (modifiers.includes(tag.value)) {
                out.push(tag);
            }
        }
        return out;
    }

    function renderScopeSwitch() {
        scopeSwitch.textContent = "";
        for (const key of scopeKeys) {
            const item = button("segmented-control__item" + (key === scope ? " is-active" : ""), String(scopes[key].label || key));
            item.dataset.scope = key;
            item.setAttribute("aria-pressed", key === scope ? "true" : "false");
            scopeSwitch.append(item);
        }
    }

    function renderTabs() {
        tabs.textContent = "";
        for (const cat of categories()) {
            const rows = cat.key === FIELDS_CATEGORY ? [] : categoryRows(cat);
            const allBlank = rows.length > 0 && rows.every((row) => row.unfillable);
            const tab = button(
                "chip"
                + (cat.key === openCategory ? " is-active" : "")
                + (allBlank ? " chip--muted" : "")
                + (cat.key === FIELDS_CATEGORY ? " br-builder-fields" : ""),
                String(cat.label),
            );
            tab.dataset.category = String(cat.key);
            tab.setAttribute("role", "tab");
            tab.setAttribute("aria-selected", cat.key === openCategory ? "true" : "false");
            tabs.append(tab);
        }
    }

    function renderSubtabs() {
        const showing = openCategory === FIELDS_CATEGORY && query === "";
        subtabs.hidden = !showing;
        list.classList.toggle("br-builder-list--sources", showing);
        subtabs.textContent = "";
        if (!showing) {
            return;
        }
        const active = openGroup();
        let family = "";
        for (const group of shownGroups()) {
            if (group.family !== family && group.family !== "") {
                subtabs.insertAdjacentHTML("beforeend", columnCategoryHeadingHtml(group.family));
            }
            family = group.family;
            const tab = button(
                "br-builder-source"
                + (active && group.key === active.key ? " is-active" : "")
                + (group.disabled ? " br-builder-source--unavailable" : ""),
                "",
            );
            tab.dataset.fieldGroup = group.key;
            tab.setAttribute("aria-pressed", active && group.key === active.key ? "true" : "false");
            tab.dataset.tooltip = group.title || group.label;
            if (typeof group.icon === "string") {
                const icon = el("i", group.icon + " br-builder-source-icon");
                icon.setAttribute("aria-hidden", "true");
                tab.append(icon);
            } else if (group.icon) {
                tab.insertAdjacentHTML("beforeend", logoHtml(group.icon.logo, {className: "br-builder-source-icon", title: group.icon.title || group.iconTitle}));
            }
            tab.append(el("span", "br-builder-source-label", group.label));
            subtabs.append(tab);
        }
    }

    /**
     * @param {Record<string, unknown>} row
     * @param {Set<string>} used
     * @returns {HTMLElement}
     */
    function rowNode(row, used) {
        const node = button(
            "br-builder-row"
            + (row.unfillable ? " br-builder-row--blank" : "")
            + (row.disabled ? " br-builder-row--disabled" : ""),
            "",
        );
        node.dataset.insert = String(row.insert);
        node.disabled = Boolean(row.disabled);
        if (row.disabledReason) {
            node.dataset.tooltip = String(row.disabledReason);
        }
        if (selected && selected.insert === row.insert && selected.key === row.key) {
            node.classList.add("is-selected");
        }
        const token = el("span", "br-builder-token");
        token.append(el("span", "br-builder-brace", "{"), document.createTextNode(String(row.insert)), el("span", "br-builder-brace", "}"));
        const sample = sampleFor(row);
        const sampleNode = el("span", "br-builder-sample" + (sample.blank ? " br-builder-sample--blank" : ""), sample.text);
        const tags = el("span", "br-builder-tags");
        if (row.required) {
            tags.append(el("span", badgeClass({small: true}), "Skips if blank"));
        }
        if (row.unfillable) {
            tags.append(el("span", badgeClass({small: true, tone: "muted"}), "Always blank"));
        }
        if (row.disabled) {
            tags.append(el("span", badgeClass({small: true, tone: "muted"}), "Not available"));
        }
        if (used.has(rowTokenId(/** @type {{insert: string, modifiers: string[]}} */ (row)))) {
            tags.append(el("span", badgeClass({small: true, tone: "accent"}), "In template"));
        }
        node.append(token, sampleNode, tags);
        return node;
    }

    /**
     * One column header per grid column, so the Sample label sits over the samples it
     * names rather than over the next column's tokens.
     */
    function appendHeads() {
        const context = options.getContext();
        const fieldList = openCategory === FIELDS_CATEGORY && query === "";
        const tokenLabel = fieldList ? "Field" : "Token";
        for (let column = 0; column < (fieldList ? 1 : GRID_COLUMNS); column++) {
            const node = el("div", "list-head list-head--sm br-builder-head");
            const sample = el("span", "list-head__name");
            sample.append(document.createTextNode("Sample "), el("em", "br-builder-head-file", context ? context.filename : "example values"));
            node.append(el("span", "list-head__name", tokenLabel), sample, el("span", ""));
            grid.append(node);
        }
    }

    function renderRows() {
        const used = templateTokenIds(options.getTemplate());
        grid.textContent = "";
        appendHeads();
        if (query !== "") {
            const needle = query.toLowerCase();
            let matches = 0;
            for (const cat of categories()) {
                const rows = (cat.key === FIELDS_CATEGORY
                    ? shownGroups().flatMap((group) => group.rows)
                    : categoryRows(cat)
                ).filter((row) => String(row.insert).toLowerCase().includes(needle));
                if (rows.length === 0) {
                    continue;
                }
                matches += rows.length;
                grid.insertAdjacentHTML("beforeend", columnCategoryHeadingHtml(String(cat.label)));
                for (const row of rows) {
                    grid.append(rowNode(row, used));
                }
            }
            if (matches === 0) {
                grid.insertAdjacentHTML("beforeend", emptyLineHtml("No token matches this search."));
            }
            note.textContent = "";
            note.hidden = true;
            return;
        }
        const cat = category(openCategory);
        if (!cat) {
            return;
        }
        for (const row of categoryRows(cat)) {
            grid.append(rowNode(row, used));
        }
        note.textContent = String(cat.note || "");
        note.hidden = String(cat.note || "") === "";
    }

    /**
     * @param {string} label
     * @param {Array<{value: string, label: string}>} choices
     * @param {string} current
     * @param {string} name
     */
    function radioGroup(label, choices, current, name) {
        pane.append(el("h4", "br-builder-opt-head", label));
        const group = el("div", "br-builder-radios");
        group.setAttribute("role", "group");
        group.setAttribute("aria-label", label);
        for (const choice of choices) {
            const item = button("chip chip--sm", choice.label);
            item.dataset.mod = name;
            item.dataset.value = choice.value;
            item.setAttribute("aria-pressed", choice.value === current ? "true" : "false");
            group.append(item);
        }
        pane.append(group);
    }

    /** Repaints the exact text an insert writes and what it renders to. */
    function updateResult() {
        const insertText = pane.querySelector(".br-builder-result-insert");
        const renderText = pane.querySelector(".br-builder-result-render");
        if (!selected || !(insertText instanceof HTMLElement) || !(renderText instanceof HTMLElement)) {
            return;
        }
        const insert = buildInsert(selected);
        insertText.textContent = insert;
        const rendered = renderFragment(insert);
        renderText.textContent = rendered === "" ? String(selected.blank) : rendered;
        renderText.classList.toggle("br-builder-result-render--blank", rendered === "");
    }

    function renderOptions() {
        pane.textContent = "";
        if (!selected) {
            pane.append(el("p", "empty-state empty-state--sm", "Choose a token to set its options."));
            return;
        }
        const modifiers = Array.isArray(selected.modifiers) ? selected.modifiers : [];
        pane.append(el("h4", "br-builder-opt-head", "Selected"));
        pane.append(el("div", "br-builder-selected", "{" + selected.insert + "}"));
        if (modifiers.includes("name")) {
            pane.append(el("h4", "br-builder-opt-head", "Format name"));
            const input = /** @type {HTMLInputElement} */ (el("input", "control control--sm br-input br-builder-name"));
            input.type = "text";
            input.value = mods.name;
            input.autocomplete = "off";
            input.spellcheck = false;
            input.setAttribute("aria-label", "Format name");
            pane.append(input);
        }
        radioGroup("Wrap", wrapChoices(selected), mods.wrap, "wrap");
        if (modifiers.includes("truncate")) {
            radioGroup("Truncate", TRUNCATE_OPTIONS, mods.truncate, "truncate");
        }
        const result = el("div", "br-builder-result");
        result.append(el("span", "br-builder-result-label", "Inserts"));
        result.append(el("span", "br-builder-result-text br-builder-result-insert"));
        result.append(el("span", "br-builder-result-label", "Renders"));
        result.append(el("span", "br-builder-result-text br-builder-result-render"));
        pane.append(result);
        pane.append(button("btn btn--primary br-builder-insert", "Insert at caret"));
        updateResult();
    }

    function render() {
        renderScopeSwitch();
        renderTabs();
        renderSubtabs();
        panel.hidden = openCategory === "";
        toggle.setAttribute("aria-expanded", openCategory === "" ? "false" : "true");
        toggle.querySelector(".br-builder-caret")?.classList.toggle("fa-caret-down", openCategory !== "");
        toggle.querySelector(".br-builder-caret")?.classList.toggle("fa-caret-right", openCategory === "");
        if (openCategory === "") {
            return;
        }
        renderRows();
        renderOptions();
    }

    /**
     * @param {string} key
     */
    function openOn(key) {
        openCategory = openCategory === key ? "" : key;
        if (openCategory === "") {
            query = "";
            search.value = "";
        }
        selected = null;
        render();
    }

    /**
     * @param {Record<string, unknown>} row
     */
    function select(row) {
        selected = row;
        const modifiers = Array.isArray(row.modifiers) ? row.modifiers : [];
        mods = {
            wrap: modifiers.includes("edition") ? "edition" : "none",
            truncate: "",
            name: mods.name,
        };
        render();
    }

    toggle.addEventListener("click", () => {
        openOn(openCategory === "" ? String(categories()[0]?.key || "") : openCategory);
    });

    tabs.addEventListener("click", (event) => {
        const tab = event.target instanceof Element ? event.target.closest(".chip") : null;
        if (tab instanceof HTMLElement) {
            query = "";
            search.value = "";
            openOn(tab.dataset.category || "");
        }
    });

    scopeSwitch.addEventListener("click", (event) => {
        const item = event.target instanceof Element ? event.target.closest(".segmented-control__item") : null;
        if (item instanceof HTMLElement && item.dataset.scope) {
            setScope(item.dataset.scope);
        }
    });

    subtabs.addEventListener("click", (event) => {
        const tab = event.target instanceof Element ? event.target.closest(".br-builder-source") : null;
        if (tab instanceof HTMLElement) {
            fieldGroupKey = tab.dataset.fieldGroup || "";
            selected = null;
            render();
        }
    });

    /**
     * @param {Element} target
     * @returns {Record<string, unknown>|null}
     */
    function rowFrom(target) {
        const node = target.closest(".br-builder-row");
        if (!(node instanceof HTMLElement)) {
            return null;
        }
        if (node instanceof HTMLButtonElement && node.disabled) {
            return null;
        }
        const insert = node.dataset.insert || "";
        for (const cat of categories()) {
            const rows = cat.key === FIELDS_CATEGORY ? shownGroups().flatMap((group) => group.rows) : categoryRows(cat);
            const found = rows.find((row) => row.insert === insert);
            if (found) {
                return found;
            }
        }
        return null;
    }

    grid.addEventListener("click", (event) => {
        const row = event.target instanceof Element ? rowFrom(event.target) : null;
        if (row) {
            select(row);
        }
    });

    grid.addEventListener("dblclick", (event) => {
        const row = event.target instanceof Element ? rowFrom(event.target) : null;
        if (row) {
            select(row);
            options.onInsert(buildInsert(row));
        }
    });

    pane.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        const radio = target.closest("[data-mod]");
        if (radio instanceof HTMLElement) {
            mods = {...mods, [radio.dataset.mod || ""]: radio.dataset.value || ""};
            renderOptions();
            return;
        }
        if (target.closest(".br-builder-insert") && selected) {
            options.onInsert(buildInsert(selected));
        }
    });

    pane.addEventListener("input", (event) => {
        if (event.target instanceof HTMLInputElement && event.target.classList.contains("br-builder-name")) {
            mods = {...mods, name: event.target.value};
            updateResult();
        }
    });

    search.addEventListener("input", () => {
        query = search.value.trim();
        if (query !== "" && openCategory === "") {
            openCategory = String(categories()[0]?.key || "");
        }
        render();
    });

    /**
     * @param {string} next
     */
    function setScope(next) {
        if (!scopeKeys.includes(next) || next === scope) {
            return;
        }
        scope = next;
        selected = null;
        if (openCategory !== "" && openCategory !== FIELDS_CATEGORY && !category(openCategory)) {
            openCategory = String(categories()[0]?.key || "");
        }
        render();
    }

    render();

    return {
        setScope,
        getScope: () => scope,
        close: () => {
            if (openCategory !== "") {
                openOn(openCategory);
            }
        },
        refresh: () => {
            if (openCategory === "") {
                return;
            }
            // The options pane stays, because a repaint on every keystroke of the template
            // would take the caret out of the Format name field. The sources are drawn again,
            // because a template that names a source with nothing behind it shows it grayed.
            renderSubtabs();
            renderRows();
            updateResult();
        },
    };
}

export {createFilenameTokenBuilder, WRAP_OPTIONS, TRUNCATE_OPTIONS};
