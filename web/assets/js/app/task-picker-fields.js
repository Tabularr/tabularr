/**
 * Renders task option fields and reads their values.
 * app/task-options-editor owns each mounted form and its preset bar.
 */
import {countText} from "app/count-formatter";
import {calloutHtml} from "app/callout";
import {unitFor} from "app/control-affix";
import {escapeHtml, markedHtml, optionNameHtml} from "app/core";
import {taskKey as roleKey} from "app/dom";
import {getCombobox} from "app/combobox";
import {dateFieldHtml} from "app/date-field";
import {emptyLineHtml} from "app/empty-state";
import {learnMoreHtml} from "app/help-topics";
import {iconClasses, iconHtml} from "app/icons";
import {toggleSwitchHtml} from "app/toggle-switch";
import {getTokenField} from "app/token-field";
import {ROW_ID_CATALOGS} from "app/value-catalogs";

/**
 * The fallback section titles, for a definition payload carrying no `master_sections`. The
 * live source is MasterOptions::SECTIONS, which TaskDefinitionPresenter ships per task.
 * @type {Record<string, string>}
 */
const MASTER_SECTION_FALLBACK = {
    mode: "Run Mode",
    filters: "File Filters",
    selection: "Selection",
    logging: "Logging",
    processing: "Processing",
    pacing: "Pacing",
    side_effects: "After the Run",
};

/** The master section behind the Live and Dry Run switch. */
const MODE_SECTION = "mode";

/** The master section drawn as File Filters, behind its Add Filter menu. */
const FILTERS_SECTION = "filters";

/** The group title for a master field whose section the payload does not name. */
const UNKNOWN_SECTION_TITLE = "Other";

/** The title of a panel's closed fold. */
const FOLD_TITLE = "Advanced";

/**
 * The two kinds of options, each a tab of the form, with the tab's name.
 * @type {Record<"task"|"run", string>}
 */
export const OPTION_PANELS = {task: "Task Options", run: "Run Options"};

/** What the Task Options tab says for a task with no options of its own. */
const NO_TASK_OPTIONS_NOTE = "This task has no options of its own. The Run Options tab holds the options that every task shares.";

/**
 * What Edit Tracks' Task Options tab says above its options, because the track changes it makes
 * come from the presets chosen in the Presets field above the tabs.
 */
const EDIT_TRACKS_OPTIONS_NOTE = "Edit Tracks makes the track changes of the presets chosen in the Presets field above. "
    + "The Edit Presets button beside that field makes a new preset or changes one.";

/** @type {Record<string, {className: string, icon: string}>} */
/** @type {Record<string, {tone: import("app/callout").CalloutToneName, icon: string}>} */
const NOTICE_STYLES = {
    info: {tone: "info", icon: "status-info"},
    warning: {tone: "warning", icon: "status-warning"},
    danger: {tone: "danger", icon: "status-error"},
};

export const REQUIRES_OPTION_MESSAGE = "This task changes nothing until one of its options is set.";

/** Mirrors TaskOptionRequirements::isSet() for the launch check. @param {unknown} value */
export function optionIsSet(value) {
    if (Array.isArray(value)) {
        return value.some((item) => ["string", "number", "boolean"].includes(typeof item) && String(item === false ? "" : item).trim() !== "");
    }
    if (typeof value === "boolean") {
        return value;
    }
    if (typeof value === "number") {
        return value > 0;
    }
    return typeof value === "string" && value.trim() !== "";
}

/** @param {Record<string, unknown>} def @param {Record<string, unknown>} values */
export function hasRequiredOption(def, values) {
    return !Array.isArray(def.requires_one_of) || def.requires_one_of.length === 0
        || def.requires_one_of.some((key) => optionIsSet(values[String(key)]));
}

/** Reads escaped references rendered by AppLink in the page bootstrap. */
function settingReference(key) {
    const references = window.mediaUiBootstrap?.runOptionReferences ?? {};
    return Object.hasOwn(references, key) ? references[key] : null;
}

/**
 * @typedef {Record<string, unknown>} SchemaField
 * @typedef {{title: string, fields: SchemaField[]}} FieldGroup
 * @typedef {{collapsed?: (f: SchemaField) => boolean, removable?: boolean, rowsClass?: string}} RowsOptions
 */

/** @param {SchemaField} f */
const fieldKey = (f) => String(f.key || "");

/** @param {SchemaField} f */
const isMasterField = (f) => String(f.group || "") === "master";

/**
 * Where a field's control sits: the Task Options panel, the Run Options panel, or the Live and
 * Dry Run switch.
 * @param {SchemaField} f
 * @returns {"task"|"run"|"mode"}
 */
export function optionPart(f) {
    if (!isMasterField(f)) {
        return "task";
    }
    return String(f.section || "") === MODE_SECTION ? "mode" : "run";
}

/**
 * The catalog a field picks from: the one it suggests, or the one its row ids are of.
 * @param {SchemaField} f
 * @returns {string}
 */
export function fieldCatalog(f) {
    if (typeof f.suggest === "string" && f.suggest !== "") {
        return f.suggest;
    }
    return typeof f.reference === "string" && ROW_ID_CATALOGS.includes(f.reference) ? f.reference : "";
}

/**
 * Whether a field holds one row id as a number, which is 0 where it names no row.
 * @param {SchemaField} f
 */
export const holdsOneRowId = (f) => f.type === "number" && ROW_ID_CATALOGS.includes(fieldCatalog(f));

/** Whether a field's value is a list. @param {SchemaField} f */
const isList = (f) => f.type === "tag-input" || f.type === "ordered-list";

/**
 * Whether a field draws as a token field. Every list option does, and so does every option of
 * row ids, which a person picks by name.
 * @param {SchemaField} f
 */
const isTokenField = (f) => isList(f) || holdsOneRowId(f)
    || (String(f.type || "text") === "text" && ROW_ID_CATALOGS.includes(fieldCatalog(f)));

/**
 * How an extension field rewrites a value as it becomes a token: lowercase, with a leading
 * dot dropped, so `.MKV` reads `mkv`. TaskOptionApplier does the same on the server, which is
 * the authority for a preset, the API, a webhook and the CLI.
 */
export const EXTENSION_NORMALIZE = {lowercase: true, dropLeading: "."};

/**
 * The value catalogs the fields name in `suggest`, for one prefetch before they render.
 * @param {SchemaField[]} fields
 * @returns {string[]}
 */
export function suggestedCatalogs(fields) {
    return [...new Set(fields.filter(isTokenField).map(fieldCatalog).filter((id) => id !== ""))];
}

/**
 * Whether a field renders inside its panel's fold. A required field never folds, because a
 * launch waits for it and a closed fold would hide what is missing.
 * @param {SchemaField} f
 */
const isFoldedField = (f) => f.folded === true && f.required !== true;

/**
 * The key of the field this one only makes sense beside, from `depends_on`.
 * @param {SchemaField} f
 * @returns {string}
 */
export function dependencyKey(f) {
    return typeof f.depends_on === "string" ? f.depends_on : "";
}

/**
 * Splits fields into titled groups in order of first appearance, keeping each group's fields in
 * schema order.
 * @param {SchemaField[]} fields
 * @param {(f: SchemaField) => string} titleOf
 * @returns {FieldGroup[]}
 */
function groupFields(fields, titleOf) {
    /** @type {Map<string, SchemaField[]>} */
    const groups = new Map();
    fields.forEach((f) => {
        const title = titleOf(f);
        const bucket = groups.get(title);
        if (bucket) {
            bucket.push(f);
        } else {
            groups.set(title, [f]);
        }
    });
    return Array.from(groups, ([title, grouped]) => ({title, fields: grouped}));
}

/**
 * Renders the whole option form for `def`, with `values` over the task's defaults: a tab for
 * the task's own options, a tab for the run options every task shares, and the Live and Dry Run
 * switch at the end of the strip.
 *
 * A task with one kind of options has no strip, and its switch sits alone in a
 * `[data-run-mode-row]`. Both panels are always in the page and the one not shown is `hidden`,
 * so every `[data-option-key]` reader finds every field.
 * @param {Record<string, unknown>} def
 * @param {Record<string, unknown>} [values]
 * @returns {string}
 */
export function renderOptionFields(def, values = {}) {
    const schema = /** @type {SchemaField[]} */ (Array.isArray(def.options_schema) ? def.options_schema : []);
    const taskDefaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
    const merged = {...taskDefaults, ...values};
    const sections = /** @type {Record<string, string>} */ ((typeof def.master_sections === "object" && def.master_sections !== null)
        ? def.master_sections
        : MASTER_SECTION_FALLBACK);

    const fieldsOf = (/** @type {string} */ part) => schema.filter((f) => optionPart(f) === part);
    const taskFields = fieldsOf("task");
    const runFields = fieldsOf("run");
    const modeFields = fieldsOf("mode");
    /** @type {Array<["task"|"run", string]>} */
    const panels = [];
    if (taskFields.length > 0) {
        const note = String(def.key ?? "") !== "" && def.key === roleKey("editTracks") ? emptyLineHtml(EDIT_TRACKS_OPTIONS_NOTE) : "";
        panels.push(["task", note + groupedFieldsHtml(taskFields, merged, FOLD_TITLE, {foldOpensPanel: note === ""})]);
    } else if (runFields.length > 0) {
        // The Task Options tab stays when a task has none of its own, so a person never takes
        // the run options every task shares for options of this task.
        panels.push(["task", emptyLineHtml(NO_TASK_OPTIONS_NOTE)]);
    }
    if (runFields.length > 0) {
        panels.push(["run", runPanelHtml(runFields, sections, merged)]);
    }
    const tabbed = panels.length > 1;

    return stripHtml(tabbed, modeFields.length > 0)
        + "<div class=\"task-picker-panels\">"
        + panels.map(([part, html], index) => `<section class="task-picker-panel" id="picker-panel-${part}" data-option-panel="${part}"`
            + (tabbed ? ` role="tabpanel" aria-labelledby="picker-tab-${part}"${index === 0 ? "" : " hidden"}` : "")
            + `>${html}</section>`).join("")
        + (schema.length === 0 ? emptyLineHtml("This task has no options.") : "")
        + "</div>"
        + modeFields.map((f) => runModeInputHtml(f, merged)).join("");
}

/**
 * The strip above the panels: a tab for each kind of options, with the run mode switch at its
 * end. A form with one panel draws the switch alone, or nothing.
 * @param {boolean} tabbed
 * @param {boolean} hasMode
 * @returns {string}
 */
function stripHtml(tabbed, hasMode) {
    const switchHtml = hasMode ? runModeSwitchHtml() : "";
    if (!tabbed) {
        return hasMode ? `<div class="task-picker-mode-row" data-run-mode-row>${switchHtml}</div>` : "";
    }
    const tabsHtml = Object.entries(OPTION_PANELS).map(([part, name], index) => `<button type="button" class="tabs__tab" role="tab"
            id="picker-tab-${escapeHtml(part)}" aria-controls="picker-panel-${escapeHtml(part)}" aria-selected="${index === 0 ? "true" : "false"}" tabindex="${index === 0 ? 0 : -1}"
            data-action="task-options.open-tab" data-option-tab="${escapeHtml(part)}">${escapeHtml(name)}<span class="tabs__summary tabs__summary--changed" data-tab-changed="${escapeHtml(part)}" hidden></span></button>`).join("");
    return "<div class=\"task-picker-strip\"><div class=\"tabs tabs--framed\">"
        + `<div class="task-picker-kinds" role="tablist" aria-label="Options">${tabsHtml}</div>`
        + switchHtml
        + "</div></div>";
}

/** The Live and Dry Run switch, which drives the form's hidden run mode input. */
function runModeSwitchHtml() {
    return `<div class="segmented-control segmented-control--sm task-picker-run-mode" role="group" aria-label="Run mode" data-run-mode-switch>
        <button type="button" class="segmented-control__item" data-action="task-options.set-run-mode"
                data-run-mode-value="live" aria-pressed="true" data-tooltip="The run changes files.">${iconHtml("run-live")}Live</button>
        <button type="button" class="segmented-control__item segmented-control__item--warning" data-action="task-options.set-run-mode"
                data-run-mode-value="dry" aria-pressed="false" data-tooltip="The run reports what would happen and changes no file.">${iconHtml("run-dry")}Dry Run</button>
    </div>`;
}

/**
 * The notices a host shows above the form: that the task needs an option set, then the task's own.
 * @param {Record<string, unknown>} def
 * @returns {string}
 */
export function taskNoticesHtml(def) {
    return (Array.isArray(def.requires_one_of) && def.requires_one_of.length > 0
        ? taskNoticeHtml({message: REQUIRES_OPTION_MESSAGE, type: "info"}) : "")
        + taskNoticeHtml(def.notice)
        + (def.live_notices === true
            ? `<div hx-get="/partials/tasks/live-notices?task_key=${encodeURIComponent(String(def.key))}" hx-trigger="load" hx-swap="outerHTML"></div>` : "");
}

/**
 * The icon of a task's own notice, or "" for a task without one.
 * @param {unknown} notice
 * @returns {string}
 */
export function taskNoticeIcon(notice) {
    const type = typeof notice === "object" && notice !== null && "type" in notice ? String(notice.type) : "";

    return Object.hasOwn(NOTICE_STYLES, type) ? NOTICE_STYLES[/** @type {keyof typeof NOTICE_STYLES} */ (type)].icon : "";
}

/**
 * Renders a task's notice as plain text in the shared callout style.
 * @param {unknown} notice
 * @param {string} [icon]  an icon in place of the one of the notice's type
 * @returns {string}
 */
export function taskNoticeHtml(notice, icon = "") {
    if (typeof notice !== "object" || notice === null || !("message" in notice)
        || typeof notice.message !== "string" || notice.message.trim() === "") {
        return "";
    }
    const type = "type" in notice && typeof notice.type === "string" && Object.hasOwn(NOTICE_STYLES, notice.type)
        ? notice.type : "info";
    const style = NOTICE_STYLES[type];

    return calloutHtml(notice.message, {tone: style.tone, icon: icon || style.icon, small: true, attributes: {role: "note"}, tag: "aside"});
}

/**
 * The File Filters group: its title, the Add Filter menu with the filter count, then one row
 * per filter that carries a value. An empty filter is rendered folded away rather than left out,
 * so every `[data-option-key]` reader still finds it.
 * @param {SchemaField[]} fields
 * @param {string} title
 * @param {Record<string, unknown>} merged
 * @returns {string}
 */
function filtersHtml(fields, title, merged) {
    if (fields.length === 0) {
        return "";
    }
    const active = activeFilterKeys(fields, merged);

    return "<div class=\"task-picker-filters\" data-file-filters>"
        + `<p class="option-group-label">${escapeHtml(title)}</p>`
        + "<div class=\"task-picker-scope-bar\">"
        + addFilterMenuHtml(fields, active)
        + "<span class=\"task-picker-panel-note\" data-filter-count></span>"
        + "</div>"
        + rowsHtml(fields, merged, {
            collapsed: (f) => !active.has(fieldKey(f)),
            removable: true,
            rowsClass: "option-rows--mono",
        })
        + "</div>";
}

/**
 * The Add Filter menu, one item per filter that is not a dependent, grouped by `heading`. An
 * item for a filter already on screen is rendered hidden, so removing that filter shows it again.
 * @param {SchemaField[]} fields
 * @param {Set<string>} active
 * @returns {string}
 */
function addFilterMenuHtml(fields, active) {
    const offered = fields.filter((f) => dependencyKey(f) === "");
    const anyOffered = offered.some((f) => !active.has(fieldKey(f)));
    const groupsHtml = groupFields(offered, (f) => String(f.heading || "")).map((group) => {
        const allActive = group.fields.every((f) => active.has(fieldKey(f)));
        return `<div class="task-picker-add-filter-group" data-filter-group${allActive ? " hidden" : ""}>`
            + (group.title !== "" ? `<div class="menu-heading">${escapeHtml(group.title)}</div>` : "")
            + group.fields.map((f) => `<button type="button" class="menu-item task-picker-add-filter-item" data-add-filter="${escapeHtml(fieldKey(f))}"${active.has(fieldKey(f)) ? " hidden" : ""}>`
                + escapeHtml(String(f.label || f.key || "")) + "</button>").join("")
            + "</div>";
    }).join("");

    return `<details class="task-picker-add-filter" data-add-filter-menu${anyOffered ? "" : " hidden"}>`
        + `<summary class="btn btn--sm task-picker-add-filter-btn"><i class="${iconClasses("add-item")} button-icon" aria-hidden="true"></i>Add Filter</summary>`
        + `<div class="menu task-picker-add-filter-menu">${groupsHtml}</div>`
        + "</details>";
}

/**
 * A task's own fields under their `heading`, with the folded ones in a closed fold titled
 * `foldTitle`, as the Task Options panel draws them.
 *
 * Another host passes `rowsClass` for a size of the rows, such as `option-rows--sm`.
 * `foldOpensPanel` says the fields open their panel, so a fold with no rows before it draws no
 * rule of its own.
 * @param {SchemaField[]} fields
 * @param {Record<string, unknown>} merged
 * @param {string} foldTitle
 * @param {{rowsClass?: string, foldOpensPanel?: boolean}} [options]
 * @returns {string}
 */
export function groupedFieldsHtml(fields, merged, foldTitle, options = {}) {
    const {rowsClass = "", foldOpensPanel = false} = options;
    /** @param {SchemaField} f */
    const headingOf = (f) => String(f.heading || "");
    const unfolded = groupsHtml(groupFields(fields.filter((f) => !isFoldedField(f)), headingOf), true, merged, rowsClass);
    return unfolded
        + foldHtml(foldTitle, groupFields(fields.filter(isFoldedField), headingOf), merged, rowsClass, foldOpensPanel && unfolded === "");
}

/**
 * The Run Options panel: the options every task shares, in `master_sections` order, with File
 * Filters first. The folded ones group under their section title in the fold.
 * @param {SchemaField[]} fields
 * @param {Record<string, string>} sections
 * @param {Record<string, unknown>} merged
 * @returns {string}
 */
function runPanelHtml(fields, sections, merged) {
    const order = Object.keys(sections);
    /** @param {SchemaField} f */
    const rank = (f) => {
        const index = order.indexOf(String(f.section || ""));
        return index < 0 ? order.length : index;
    };
    /** @param {SchemaField} f */
    const titleOf = (f) => sections[String(f.section || "")] ?? UNKNOWN_SECTION_TITLE;
    /** @param {SchemaField} f */
    const isFilter = (f) => String(f.section || "") === FILTERS_SECTION;
    const sorted = fields.filter((f) => !isFilter(f)).sort((a, b) => rank(a) - rank(b));
    const shownHtml = filtersHtml(fields.filter(isFilter), sections[FILTERS_SECTION] ?? MASTER_SECTION_FALLBACK[FILTERS_SECTION], merged)
        + groupsHtml(groupFields(sorted.filter((f) => !isFoldedField(f)), titleOf), true, merged);

    const defaultsHtml = settingReference("defaults")?.html ?? "";
    return (defaultsHtml ? `<p class="task-picker-panel-note task-picker-panel-lead">Shared by every task, with defaults set in ${defaultsHtml}.</p>` : "")
        + shownHtml
        + foldHtml(FOLD_TITLE, groupFields(sorted.filter(isFoldedField), titleOf), merged, "", shownHtml === "");
}

/**
 * Field groups, each an optional title over a block of rows.
 * @param {FieldGroup[]} groups
 * @param {boolean} showTitles
 * @param {Record<string, unknown>} merged
 * @param {string} [rowsClass=""]
 * @returns {string}
 */
function groupsHtml(groups, showTitles, merged, rowsClass = "") {
    return groups.map((group) => (showTitles && group.title !== ""
        ? `<p class="option-group-label">${escapeHtml(group.title)}</p>`
        : "") + rowsHtml(group.fields, merged, {rowsClass})).join("");
}

/**
 * A closed fold holding the options most runs leave alone. Its summary counts them, and
 * refreshFoldSummaries() adds how many are changed, so a changed value never hides unnoticed.
 * @param {string} title
 * @param {FieldGroup[]} groups
 * @param {Record<string, unknown>} merged
 * @param {string} [rowsClass=""]
 * @param {boolean} [first=false] whether the fold sits with no rows before it in its panel
 * @returns {string}
 */
function foldHtml(title, groups, merged, rowsClass = "", first = false) {
    const count = groups.reduce((sum, group) => sum + group.fields.length, 0);
    if (count === 0) {
        return "";
    }
    return `<details class="option-fold${first ? " option-fold--first" : ""}" data-more>`
        + "<summary class=\"option-fold-summary\">"
        + `<i class="${iconClasses("expand-row")} option-fold-chevron" aria-hidden="true"></i>`
        + `<span class="option-fold-title">${escapeHtml(title)}</span>`
        + `<span class="option-fold-meta" data-more-meta>${optionCountText(count)}</span>`
        + "</summary>"
        + `<div class="option-fold-body">${groupsHtml(groups, true, merged, rowsClass)}</div>`
        + "</details>";
}

/** @param {number} count */
function optionCountText(count) {
    return countText(count, "option", "options");
}

/**
 * A block of rows. A switch takes one of two columns and any other control takes the full
 * width. A switch with no other beside it in a block of other controls takes their columns, and
 * so does the only option of a block, so its switch sits where a switch sits in other tasks.
 * @param {SchemaField[]} fields
 * @param {Record<string, unknown>} merged
 * @param {RowsOptions} options
 * @returns {string}
 */
function rowsHtml(fields, merged, options) {
    const {collapsed = () => false, removable = false, rowsClass = ""} = options;
    /** @param {SchemaField | undefined} f */
    const isSwitch = (f) => f !== undefined && String(f.type || "text") === "checkbox";
    const mixed = !fields.every(isSwitch);
    const rowHtml = fields.map((f, index) => renderOptionField(f, merged, {
        alone: (mixed || fields.length === 1) && isSwitch(f) && !isSwitch(fields[index - 1]) && !isSwitch(fields[index + 1]),
        collapsed: collapsed(f),
        removable: removable && dependencyKey(f) === "",
    })).join("");
    return `<div class="option-rows${rowsClass !== "" ? " " + rowsClass : ""}">${rowHtml}</div>`;
}

/**
 * The hidden input behind the Live and Dry Run switch. It is a field like any other,
 * so collecting, remembering and resetting the options need nothing special for it.
 * @param {SchemaField} f
 * @param {Record<string, unknown>} merged
 * @returns {string}
 */
function runModeInputHtml(f, merged) {
    const value = merged[fieldKey(f)];
    const checked = value === true || value === 1 || value === "1" || value === "true";
    return `<input type="checkbox" class="task-picker-field-input" data-option-key="${escapeHtml(fieldKey(f))}"`
        + ` data-run-mode hidden${checked ? " checked" : ""}>`;
}

/**
 * One option as a settings row: the bold label and the description on the left, the control
 * on the right. Every field gets a hidden dot beside its label, marking a value away from the
 * default, which app/task-options-editor shows and resets.
 *
 * `collapsed` renders the field hidden rather than leaving it out, so every `[data-option-key]`
 * reader is unaffected. A `live_only` field carries `data-live-only`, which the dialog hides
 * while the run mode is Dry Run. `removable` adds the button that clears a filter and folds it away.
 * `alone` is a switch that takes the columns of the other controls.
 * @param {SchemaField} f
 * @param {Record<string, unknown>} merged
 * @param {{alone?: boolean, collapsed?: boolean, removable?: boolean}} [options]
 * @returns {string}
 */
export function renderOptionField(f, merged, options = {}) {
    const {alone = false, collapsed = false, removable = false} = options;
    const key = fieldKey(f);
    const label = String(f.label || key);
    const type = String(f.type || "text");
    const descriptionHtml = optionDescriptionHtml(f);
    const inputId = "picker-opt-" + key;
    // A combobox or token field container is not labelable. Each gives its inner text input
    // the id `<container-id>-input`, which is the element the label names.
    const labelFor = type === "select" || (type === "text" && Array.isArray(f.suggestions)) || isTokenField(f) ? inputId + "-input" : inputId;
    const dependsAttr = (dependencyKey(f) !== "" ? ` data-depends-on="${escapeHtml(dependencyKey(f))}"` : "")
        + (f.live_only === true ? " data-live-only" : "");
    const classes = ["field", "task-picker-field", "option-row"];
    if (type === "checkbox") {
        classes.push("option-row--toggle");
    }
    if (alone) {
        classes.push("option-row--alone");
    }
    if (isTokenField(f)) {
        classes.push("option-row--list");
    }
    if (collapsed) {
        classes.push("task-picker-field--collapsed");
    }

    const removeHtml = removable
        ? `<button type="button" class="btn btn--icon btn--sm btn--quiet task-picker-remove-filter" data-remove-filter="${escapeHtml(key)}"`
        + ` data-tooltip="Remove filter" aria-label="Remove the ${escapeHtml(label)} filter">`
        + `<i class="${iconClasses("remove-item")}" aria-hidden="true"></i></button>`
        : "";

    return `<div class="${classes.join(" ")}"${dependsAttr}>`
        + "<div class=\"option-row-key\">"
        + "<span class=\"option-row-label\">"
        + `<label class="option-row-title" for="${escapeHtml(labelFor)}">${escapeHtml(label)}</label>`
        + `<button type="button" class="option-row-reset" data-reset-key="${escapeHtml(key)}"`
        + ` data-tooltip="Reset ${escapeHtml(label)} to its default" aria-label="Reset ${escapeHtml(label)} to its default" hidden></button>`
        + "</span>"
        + (descriptionHtml !== "" ? `<span class="option-row-desc">${descriptionHtml}</span>` : "")
        + "</div>"
        + `<div class="option-row-value">${fieldControlHtml(f, merged[key], inputId)}${removeHtml}</div>`
        + "</div>";
}

/**
 * Escapes option copy and links a settings reference declared by the field. A field's `warning`
 * follows its description, behind the warning icon. A setting either of them names by its own
 * name is drawn bold and linked to the setting. A field's `help`, a topic and the question it
 * answers, ends the text as a link that opens the help panel at the answer, while a page claims it.
 */
function optionDescriptionHtml(field) {
    const escaped = namedHtml(String(field.description || ""), field.names);
    const key = fieldKey(field);
    const setting = settingReference(isMasterField(field) ? key : (field.suggest === "extension" ? "include_extensions" : ""));
    const html = linkSettingNames(setting ? linkOnce(escaped, escapeHtml(setting.text), setting.html) : escaped);
    const warning = String(field.warning || "");
    const help = field.help && typeof field.help === "object" ? learnMoreHtml(String(field.help.topic ?? ""), String(field.help.label ?? "")) : "";
    const text = warning === "" ? html : `${html} <i class="${iconClasses("status-warning")} caveat-icon" aria-hidden="true"></i>${linkSettingNames(namedHtml(warning, field.names))}`;

    return help === "" ? text : `${text} ${help}`;
}

/**
 * Escapes option copy from the server and sets in semibold each name it marks, as `markedHtml()`
 * draws one, and each name of another option or of a choice in the words between the marks.
 * @param {string} text
 * @param {unknown} names
 * @returns {string}
 */
function namedHtml(text, names) {
    return markedHtml(text, (words) => markOptionNames(escapeHtml(words), names));
}

/**
 * Sets each name of another option or of a choice in escaped text in semibold, as the `option-name`
 * mark that `optionNameHtml()` writes. The server lists the names in `names`, longest first, and
 * a name counts only as whole words, so "Delete" in "Deleted" stays as it is.
 * @param {string} escaped
 * @param {unknown} names
 * @returns {string}
 */
function markOptionNames(escaped, names) {
    const list = Array.isArray(names) ? names.map((name) => escapeHtml(String(name))).filter((name) => name !== "") : [];
    if (list.length === 0) {
        return escaped;
    }
    const alternatives = list.map((name) => name.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join("|");
    const pattern = new RegExp(`(^|[^\\p{L}\\p{N}])(${alternatives})(?=[^\\p{L}\\p{N}]|$)`, "gu");

    return escaped.replace(pattern, (_match, before, name) => `${before}<span class="option-name">${name}</span>`);
}

/**
 * Replaces each setting name the page bootstrap lists, in escaped text, with its bold link.
 * @param {string} escaped
 * @returns {string}
 */
function linkSettingNames(escaped) {
    const names = /** @type {Record<string, string>} */ (window.mediaUiBootstrap?.settingNameReferences ?? {});
    return Object.entries(names).reduce((html, [name, link]) => html.split(optionNameHtml(name))
        .map((piece) => piece.split(escapeHtml(name)).join(link)).join(link), escaped);
}

/**
 * Replaces the first settings page the escaped text names with its link. A page the server marked
 * as a name is replaced with its mark, because the link is a name of its own.
 * @param {string} escaped
 * @param {string} page the page's escaped text
 * @param {string} link
 * @returns {string}
 */
function linkOnce(escaped, page, link) {
    const marked = `<span class="option-name">${page}</span>`;
    return escaped.includes(marked) ? escaped.replace(marked, () => link) : escaped.replace(page, () => link);
}

/**
 * The control of one field, carrying `data-option-key`, which is what every reader looks for.
 * @param {SchemaField} f
 * @param {unknown} value
 * @param {string} inputId
 * @returns {string}
 */
function fieldControlHtml(f, value, inputId) {
    const key = escapeHtml(fieldKey(f));
    const id = escapeHtml(inputId);
    const type = String(f.type || "text");

    if (type === "checkbox") {
        const checked = value === true || value === 1 || value === "1" || value === "true";
        return toggleSwitchHtml({
            checked,
            attributes: {"id": inputId, "class": "task-picker-field-input", "data-option-key": fieldKey(f)},
            small: true,
        });
    }

    if (type === "number" && !isTokenField(f)) {
        const val = value !== undefined && value !== null ? escapeHtml(String(value)) : "";
        // The min, max and step are advisory here. The server clamps at launch, because a
        // preset, a webhook or the API can post a value that never met this input.
        const attrs = ["min", "max", "step"]
            .filter((a) => f[a] !== undefined && f[a] !== null)
            .map((a) => ` ${a}="${escapeHtml(String(f[a]))}"`)
            .join("");
        const input = `<input type="number" id="${id}" class="task-picker-field-input" data-option-key="${key}"${attrs} value="${val}">`;
        const unit = String(f.unit || "");
        const zeroLabel = String(f.zero_label || "");
        const zeroAttr = zeroLabel === "" ? "" : ` data-zero-label="${escapeHtml(zeroLabel)}"`;
        return unit === ""
            ? input
            : `<span class="control-affix control-affix--with-unit">${input}<span class="control-affix-unit" data-unit="${escapeHtml(unit)}"${zeroAttr}>${escapeHtml(unitFor(value, unit, zeroLabel))}</span></span>`;
    }

    if (type === "select" && Array.isArray(f.options)) {
        // The editor upgrades the combobox. Its configuration carries the value before that.
        const comboOptions = /** @type {unknown[]} */ (f.options).map((opt) => {
            const record = /** @type {Record<string, unknown>} */ (opt);
            const optVal = typeof opt === "object" && opt !== null ? String(record.value ?? record.label ?? opt) : String(opt);
            const optLabel = typeof opt === "object" && opt !== null ? String(record.label ?? optVal) : optVal;
            return {value: optVal, label: optLabel};
        });
        const selected = String(value ?? "") !== "" && comboOptions.some((o) => o.value === String(value))
            ? String(value)
            : (comboOptions[0]?.value ?? "");
        const comboCfg = JSON.stringify({options: comboOptions, value: selected, className: "task-picker-combo"});
        return `<div id="${id}" class="task-picker-field-input task-picker-field-combo" data-option-key="${key}"`
            + ` data-field-type="select" data-combo="${escapeHtml(comboCfg)}"></div>`;
    }

    if (isTokenField(f)) {
        // The editor upgrades the token field. Its configuration carries the values before that.
        const tokenCfg = JSON.stringify({
            values: holdsOneRowId(f) && Number(value) === 0 ? [] : listValue(typeof value === "number" ? String(value) : value),
            surface: "task-options",
            catalog: fieldCatalog(f) || null,
            ...(holdsOneRowId(f) ? {maxValues: 1} : {}),
            orderable: type === "ordered-list",
            inputId: inputId + "-input",
            ...(f.suggest === "extension" ? {normalize: EXTENSION_NORMALIZE} : {}),
            // A string a person types may hold a comma, so a comma does not end it.
            ...(f.whole_values === true ? {wholeValues: true, separator: "\n"} : {}),
        });
        return `<div id="${id}" class="task-picker-field-input" data-option-key="${key}"`
            + ` data-field-type="${escapeHtml(type)}" data-token-field="${escapeHtml(tokenCfg)}"></div>`;
    }

    if (type === "text" && Array.isArray(f.suggestions)) {
        // A free text combobox: the menu offers the suggestions, and any typed text is the value.
        const comboCfg = JSON.stringify({
            options: suggestionOptions(f.suggestions),
            value: String(value ?? ""),
            className: "task-picker-combo",
            allowFreeText: true,
        });
        return `<div id="${id}" class="task-picker-field-input task-picker-field-combo" data-option-key="${key}"`
            + ` data-field-type="select" data-combo="${escapeHtml(comboCfg)}"></div>`;
    }

    const val = value !== undefined && value !== null ? escapeHtml(String(value)) : "";
    if (type === "date") {
        // A calendar date as YYYY-MM-DD, or blank, in Tabularr's own date field. The server
        // refuses any other shape.
        return dateFieldHtml({
            kind: "date",
            value: value !== undefined && value !== null ? String(value) : "",
            min: typeof f.min === "string" ? f.min : "",
            max: typeof f.max === "string" ? f.max : "",
            id: inputId,
            inputClass: "task-picker-field-input",
            attributes: {"data-option-key": fieldKey(f)},
        });
    }
    const textInputHtml = `<input type="text" id="${id}" class="task-picker-field-input" data-option-key="${key}" value="${val}">`;
    if (type === "folder") {
        // Browse stands apart from the box at the box's height, as a button beside a field does.
        return `<span class="task-picker-folder-control" data-directory-control>${textInputHtml}`
            + '<button type="button" class="btn" data-directory-picker data-directory-scope="outside-libraries">Browse</button></span>';
    }
    return textInputHtml;
}

/**
 * A text option's suggestions as combobox options, each with its note as the second line.
 * @param {unknown[]} suggestions
 * @returns {{value: string, label: string, description?: string}[]}
 */
function suggestionOptions(suggestions) {
    return suggestions.map((suggestion) => {
        if (typeof suggestion !== "object" || suggestion === null) {
            return {value: String(suggestion), label: String(suggestion)};
        }
        const record = /** @type {Record<string, unknown>} */ (suggestion);
        const value = String(record.value ?? "");
        const description = String(record.description ?? "");
        return {value, label: String(record.label ?? value), ...(description === "" ? {} : {description})};
    });
}

/**
 * A list option's value as a list of strings. A preset or a remembered launch may carry the
 * comma string an older form posted.
 * @param {unknown} value
 * @returns {string[]}
 */
function listValue(value) {
    if (Array.isArray(value)) {
        return value.map(String).map((s) => s.trim()).filter((s) => s !== "");
    }
    return typeof value === "string" ? value.split(",").map((s) => s.trim()).filter((s) => s !== "") : [];
}

// Reading a field back.

/**
 * Reads one option field's current value, in the shape it is collected in. The launch, the
 * markers and the filter count share this one reader, so none of them can disagree with what
 * a launch posts.
 * @param {Element} el
 * @returns {unknown}
 */
export function readFieldValue(el) {
    const type = el.getAttribute("data-field-type");
    if (el instanceof HTMLInputElement && el.type === "checkbox") {
        return el.checked;
    }
    if (el instanceof HTMLInputElement && el.type === "number") {
        return el.value !== "" ? Number(el.value) : null;
    }
    if (el.hasAttribute("data-token-field")) {
        const values = readTokenFieldValues(el);
        return type === "number" ? Number(values[0] ?? 0) : (type === "text" ? values.join(",") : values);
    }
    if (type === "select") {
        return readComboFieldValue(el);
    }
    return el instanceof HTMLInputElement || el instanceof HTMLSelectElement ? el.value : "";
}

/**
 * A combobox-backed select field's value. The live instance is the authority once the container
 * is upgraded. Before that, the `data-combo` config carries the selected value, so a launch
 * cannot post an empty string because the upgrade had not run.
 * @param {Element} el
 * @returns {string}
 */
function readComboFieldValue(el) {
    const api = el.id !== "" ? getCombobox(el.id) : null;
    if (api) {
        const v = api.getValue();
        return Array.isArray(v) ? String(v[0] ?? "") : String(v);
    }
    try {
        const cfg = JSON.parse(el.getAttribute("data-combo") || "{}");
        return String(cfg.value ?? "");
    } catch {
        return "";
    }
}

/**
 * A token field's values. The live instance is the authority once the container is upgraded,
 * and before that the `data-token-field` config carries them.
 * @param {Element} el
 * @returns {string[]}
 */
function readTokenFieldValues(el) {
    const api = el.id !== "" ? getTokenField(el.id) : null;
    if (api) {
        return api.getValues();
    }
    try {
        return listValue(JSON.parse(el.getAttribute("data-token-field") || "{}").values);
    } catch {
        return [];
    }
}

/**
 * Writes a token field's values into the live instance and its config, which a reset and a
 * cleared filter do. The instance fires no event, so the caller refreshes the markers.
 * @param {Element} el
 * @param {string[]} values
 */
export function setTokenFieldValues(el, values) {
    try {
        const cfg = JSON.parse(el.getAttribute("data-token-field") || "{}");
        cfg.values = values;
        el.setAttribute("data-token-field", JSON.stringify(cfg));
    } catch { /* the config is malformed, so the live instance stays the authority */ }
    if (el.id !== "") {
        getTokenField(el.id)?.setValues(values);
    }
}

/**
 * Whether a value in the shape readFieldValue() produces carries something.
 * @param {unknown} value
 * @returns {boolean}
 */
export function valueIsSet(value) {
    if (Array.isArray(value)) {
        return value.length > 0;
    }
    if (typeof value === "boolean") {
        return value;
    }
    return value !== undefined && value !== null && String(value).trim() !== "";
}

// The file filters.

/**
 * Which filters open on screen: the ones carrying a value, and any field that declares
 * `depends_on` one of those. A filter pinned by the task's own defaults counts, because it is
 * scoping the run even at its default.
 * @param {SchemaField[]} fields
 * @param {Record<string, unknown>} merged
 * @returns {Set<string>}
 */
function activeFilterKeys(fields, merged) {
    /** @type {Set<string>} */
    const active = new Set();
    fields.forEach((f) => {
        if (fieldKey(f) !== "" && dependencyKey(f) === "" && valueIsSet(merged[fieldKey(f)])) {
            active.add(fieldKey(f));
        }
    });
    // A second pass, so a dependent listed before its parent still follows it.
    fields.forEach((f) => {
        if (dependencyKey(f) !== "" && active.has(dependencyKey(f))) {
            active.add(fieldKey(f));
        }
    });
    return active;
}

/**
 * Shows or hides a filter row and the rows depending on it, and its item in the Add Filter menu.
 * @param {Element} host  the option form
 * @param {string} key
 * @param {boolean} shown
 * @returns {Element|null} the filter's control, or null when there is no such filter
 */
function setFilterShown(host, key, shown) {
    const el = host.querySelector(`[data-option-key="${key}"]`);
    const field = el ? el.closest(".task-picker-field") : null;
    if (!el || !field) {
        return null;
    }
    field.classList.toggle("task-picker-field--collapsed", !shown);
    host.querySelectorAll(`.task-picker-field[data-depends-on="${key}"]`).forEach((dep) => {
        dep.classList.toggle("task-picker-field--collapsed", !shown);
    });
    const item = host.querySelector(`[data-add-filter="${key}"]`);
    if (item instanceof HTMLElement) {
        item.hidden = shown;
    }
    refreshAddFilterMenu(host);
    return el;
}

/**
 * Hides a heading whose filters are all on screen, and the whole menu when nothing is left to add.
 * @param {Element} host
 */
function refreshAddFilterMenu(host) {
    host.querySelectorAll("[data-filter-group]").forEach((group) => {
        if (group instanceof HTMLElement) {
            group.hidden = group.querySelector("[data-add-filter]:not([hidden])") === null;
        }
    });
    const menu = host.querySelector("[data-add-filter-menu]");
    if (menu instanceof HTMLDetailsElement) {
        menu.hidden = menu.querySelector("[data-add-filter]:not([hidden])") === null;
        menu.open = false;
    }
}

/**
 * Puts the cursor in an option's control.
 * @param {Element} el the element carrying `data-option-key`
 */
export function focusField(el) {
    if (el.getAttribute("data-field-type") === "select") {
        getCombobox(el.id)?.focus();
    } else if (el.hasAttribute("data-token-field")) {
        getTokenField(el.id)?.focus();
    } else if (el instanceof HTMLElement) {
        el.focus();
    }
}

/**
 * Brings a folded filter on screen from the Add Filter menu and puts the cursor in it.
 * @param {Element} host
 * @param {string} key
 */
export function expandFilterField(host, key) {
    const el = key !== "" ? setFilterShown(host, key, true) : null;
    if (el) {
        focusField(el);
    }
}

/**
 * Clears a filter and folds it away, which returns it to the Add Filter menu. The editor
 * resets its dependents, because a reset needs the task's defaults.
 * @param {Element} host
 * @param {string} key
 */
export function removeFilterField(host, key) {
    const el = key !== "" ? host.querySelector(`[data-option-key="${key}"]`) : null;
    if (el instanceof HTMLInputElement) {
        el.value = "";
    } else if (el?.hasAttribute("data-token-field")) {
        setTokenFieldValues(el, []);
    }
    if (el) {
        setFilterShown(host, key, false);
    }
    const menu = host.querySelector("[data-add-filter-menu] summary");
    if (menu instanceof HTMLElement && !menu.closest("[hidden]")) {
        menu.focus();
    }
}

/**
 * Folds away each option that depends on a switch while that switch is off, such as Fewest
 * Words Kept in the Show's Title beside Shorten the Show's Title, because its value does
 * nothing then. A switch that depends on another is off while that one is off, so Merge
 * Duplicates Only folds away with Merge and Split Cues as well as with Merge Duplicate Cues. It
 * is hidden rather than removed, so every `[data-option-key]` reader still finds it. A
 * filter's dependents follow the filter instead, through {@see setFilterShown}.
 * @param {Element} host
 */
export function refreshSwitchDependents(host) {
    /** @type {Map<string, boolean>} */
    const on = new Map();
    /**
     * Whether a switch is on and every switch above it is on too. A loop of dependencies
     * reads as on, so a schema mistake never hides a field for good.
     * @param {string} key
     * @param {Set<string>} seen
     * @returns {boolean}
     */
    const switchedOn = (key, seen) => {
        const known = on.get(key);
        if (known !== undefined) {
            return known;
        }
        const control = host.querySelector(`[data-option-key="${CSS.escape(key)}"]`);
        if (!(control instanceof HTMLInputElement) || control.type !== "checkbox") {
            return true;
        }
        const parent = String(control.closest(".task-picker-field")?.getAttribute("data-depends-on") || "");
        const result = control.checked && (parent === "" || seen.has(parent) || switchedOn(parent, new Set([...seen, key])));
        on.set(key, result);
        return result;
    };
    host.querySelectorAll(".task-picker-field[data-depends-on]").forEach((dep) => {
        const key = String(dep.getAttribute("data-depends-on") || "");
        const control = host.querySelector(`[data-option-key="${CSS.escape(key)}"]`);
        if (control instanceof HTMLInputElement && control.type === "checkbox") {
            dep.classList.toggle("task-picker-field--switched-off", !switchedOn(key, new Set()));
        }
    });
    // A heading over options that are all folded away by their switches is folded away too,
    // so Merging does not stand empty while Merge and Split Cues is off.
    host.querySelectorAll(".option-group-label").forEach((label) => {
        const rows = label.nextElementSibling?.classList.contains("option-rows")
            ? Array.from(label.nextElementSibling.querySelectorAll(":scope > .task-picker-field"))
            : [];
        /** @type {HTMLElement} */ (label).hidden = rows.length > 0
            && rows.every((row) => row.classList.contains("task-picker-field--switched-off"));
    });
    // A More Options fold is folded away the same way, so it never opens on nothing, as the
    // Clean panel's fold would while Advertisements is off.
    host.querySelectorAll("[data-more]").forEach((fold) => {
        const rows = Array.from(fold.querySelectorAll(".task-picker-field"));
        /** @type {HTMLElement} */ (fold).hidden = rows.length > 0
            && rows.every((row) => row.classList.contains("task-picker-field--switched-off"));
    });
}

/**
 * Whether the option an element sits in is folded away by its switch, as
 * {@see refreshSwitchDependents} last left it.
 * @param {Element} el
 * @returns {boolean}
 */
export function isSwitchedOff(el) {
    return el.closest(".task-picker-field")?.classList.contains("task-picker-field--switched-off") ?? false;
}

/**
 * Writes the File Filters note, which says whether the run is filtered now that the empty
 * filters are folded away. A dependent is part of its parent's filter and is not counted.
 * @param {Element} host
 */
export function refreshFilterSummary(host) {
    const out = host.querySelector("[data-filter-count]");
    const group = out ? out.closest("[data-file-filters]") : null;
    if (!group || !(out instanceof HTMLElement)) {
        return;
    }
    let count = 0;
    group.querySelectorAll(".task-picker-field:not([data-depends-on])").forEach((field) => {
        const el = field.querySelector("[data-option-key]");
        if (el && valueIsSet(readFieldValue(el))) {
            count++;
        }
    });
    if (count === 0) {
        out.textContent = "No filters. Every selected file is processed.";
    } else {
        out.textContent = countText(count, "filter narrows the files.", "filters narrow the files.");
    }
}

/**
 * Writes each fold's summary: how many options it holds and how many of those are changed,
 * read from the default markers the editor sets. An option folded away because its switch is
 * off is not counted, because the fold does not show it.
 * @param {Element} host
 */
export function refreshFoldSummaries(host) {
    host.querySelectorAll("[data-more]").forEach((fold) => {
        const meta = fold.querySelector("[data-more-meta]");
        if (!meta) {
            return;
        }
        const total = fold.querySelectorAll(".task-picker-field:not(.task-picker-field--switched-off)").length;
        const changed = fold.querySelectorAll(".option-row-reset:not([hidden])").length;
        meta.textContent = optionCountText(total);
        if (changed > 0) {
            const note = document.createElement("span");
            note.className = "option-fold-changed";
            note.textContent = changed + " changed";
            meta.append(", ", note);
        }
    });
}
