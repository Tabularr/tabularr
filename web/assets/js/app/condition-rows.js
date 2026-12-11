/**
 * The condition-row engine behind the filter builders: rendering a row, building its controls on
 * their first use, and the add, remove, duplicate and drag actions.
 *
 * It exports `createConditionRows`, which drives one host-owned rule buffer. The host owns
 * the rules, the catalog and the lookup data, and this module stores none of them.
 */

import {isWholeColumn} from "app/builder-columns";
import {createBuilderRows} from "app/builder-rows";
import {closeColumnPicker, columnTriggerHtml, toggleColumnPicker} from "app/column-picker";
import {createComboBox} from "app/combobox";
import {
    applyConnectorChange,
    applyFieldChange,
    applyOperatorChange,
    applySourceChange,
    applyTrackChange,
    buildComparisonOperatorOptions,
    buildOperatorOptions,
    buildTrackOptions,
    comparisonCatalog,
    createEmptyRule,
    getFieldMeta,
    isMultiTrackSource,
    normalizeRule,
    PERCENT_COMPARISON_OPERATORS,
} from "app/condition-catalog";
import {createConditionValues} from "app/condition-values";
import {escapeHtml, flashBuilderRow} from "app/core";
import {markDropLine} from "app/drop-line";
import {bindRestingComboboxes, cellLabelHtml, restingComboboxHtml} from "app/resting-combobox";
import {sourceGroupsForReferences} from "app/source-options";

const CONNECTORS = [{value: "and", label: "AND"}, {value: "or", label: "OR"}];
const YES_NO = [{value: "1", label: "Yes"}, {value: "0", label: "No"}];

/**
 * @typedef {Object} ConditionRowsHost
 * @property {string} containerId
 * @property {() => Array<*>} getCatalog
 * @property {() => *} getLookupData
 * @property {() => Array<*>} getRules
 * @property {(rules: Array<*>) => void} setRules
 * @property {() => void} onChange
 * @property {{connector: boolean, drag: boolean, fieldPopulation?: boolean, fieldComparison?: boolean}} features
 * @property {(row: HTMLElement, rule: *, container: HTMLElement) => void} [onRowDrawn]
 * @property {(source: string) => "same"|undefined} [defaultTrack] the track a rule takes when it moves to a track source
 * @property {(source: string) => string|undefined} [sameTrackTitle] what Same means on a source, for its tooltip
 * @property {(rule: *, meta: *, query: string) => Promise<Array<{value:string,label:string,isTemplate?:boolean}>>} suggest
 */

/**
 * Creates the flat media-filter condition-row engine for one host-owned buffer.
 *
 * @param {ConditionRowsHost} host
 */
export function createConditionRows(host) {
    /** @type {WeakMap<Element, import('app/combobox').ComboboxApi[]>} the comboboxes of each drawn row */
    const rowComboboxes = new WeakMap();
    /** @type {number|null} */
    let dragIndex = null;
    const valueDrafts = new Map();
    const fieldDrafts = new Map();
    const percentDrafts = new Map();

    const values = createConditionValues({
        getRules: host.getRules,
        setRules: host.setRules,
        onChange: host.onChange,
        render: (ruleId) => redraw(ruleId),
        getFieldMeta: (source, field) => {
            const group = host.getCatalog().find((candidate) => candidate.group === source);
            return group?.fields?.find((candidate) => candidate.field === field) || null;
        },
        getLookupData: host.getLookupData,
        suggest: host.suggest,
        boolClassName: "condition-bool-combobox",
    });

    /** A column that may be blank, as the list of columns a cell names. @param {*} column */
    const wholeColumns = (column) => {
        const named = {source: String(column?.source || ""), field: String(column?.field || "")};
        return isWholeColumn(named) ? [named] : [];
    };

    /** @param {*} rule @returns {boolean} whether a rule compares two columns */
    const comparesColumns = (rule) => Boolean(host.features.fieldComparison) && Object.prototype.hasOwnProperty.call(rule, "compare_to");

    /**
     * The options and the value of one of a row's comboboxes, by its role.
     *
     * @type {Record<string, (rule: *) => Parameters<typeof restingComboboxHtml>[0]>}
     */
    const comboboxes = {
        "track-combo": (rule) => ({
            options: buildTrackOptions(rule.track, {same: true, sameTitle: host.sameTrackTitle?.(rule.source)}),
            value: String(rule.track ?? ""), className: "condition-track-select", freeText: true, ariaLabel: "Track",
        }),
        "operator-combo": (rule) => ({
            options: comparesColumns(rule)
                ? buildComparisonOperatorOptions(host.getCatalog(), rule.source, rule.field)
                : buildOperatorOptions(host.getCatalog(), rule.source, rule.field),
            value: rule.operator, className: "condition-operator-select", ariaLabel: "Operator", disabled: !rule.source || !rule.field,
        }),
        "bool-combo": (rule) => ({options: YES_NO, value: rule.values[0] || "1", className: "condition-bool-select", ariaLabel: "Value"}),
        "connector-combo": (rule) => ({options: CONNECTORS, value: rule.connector === "or" ? "or" : "and", className: "condition-connector-select", ariaLabel: "And/Or"}),
    };

    /** What a pick in each combobox does. @type {Record<string, (ruleId: string, value: string) => void>} */
    const comboboxChanges = {
        "track-combo": (ruleId, value) => onTrackChange(ruleId, value),
        "operator-combo": (ruleId, value) => onOperatorChange(ruleId, value),
        "bool-combo": (ruleId, value) => onBoolChange(ruleId, value),
        "connector-combo": (ruleId, value) => onConnectorChange(ruleId, value),
    };

    /** @param {*} rule @returns {string} */
    const renderComparisonCell = (rule) => {
        const fieldMode = Object.prototype.hasOwnProperty.call(rule, "compare_to");
        const meta = getFieldMeta(host.getCatalog(), rule.source, rule.field);
        if (!host.features.fieldComparison || (!meta?.comparison && !fieldMode)) {
            return values.renderValueCell(rule);
        }
        const id = escapeHtml(rule.id);
        const switcher = `<div class="condition-operand-mode" role="group" aria-label="Comparison mode">
            <button type="button" data-action="value-mode" data-rule-id="${id}" aria-pressed="${!fieldMode}">Value</button>
            <button type="button" data-action="field-mode" data-rule-id="${id}" aria-pressed="${fieldMode}">Field</button>
        </div>`;
        if (!fieldMode) {
            return `<div class="condition-comparison-cell">${switcher}${values.renderValueCell(rule)}</div>`;
        }
        const percentInput = PERCENT_COMPARISON_OPERATORS.has(rule.operator)
            ? `<label class="condition-percent-label" data-tooltip="Differs by % uses a strict threshold.">Percentage
                <input class="condition-percent-input" type="text" inputmode="decimal" data-rule-id="${id}" value="${escapeHtml(rule.percent || "")}" aria-label="Comparison percentage">
               </label>` : "";
        return `<div class="condition-comparison-cell">${switcher}
            <div class="condition-reference" data-role="comparison">${columnTriggerHtml(host.getCatalog(), wholeColumns(rule.compare_to), {
                attributes: `data-action="open-comparison" data-rule-id="${id}"`, empty: "Choose Field", title: "Choose the field to compare with", wrap: true,
            })}</div>
            ${percentInput}</div>`;
    };

    /**
     * The Track cell. A source without tracks has none, and the operator takes its slot.
     *
     * @param {*} rule
     * @returns {string}
     */
    const renderTrackCell = (rule) => {
        const id = escapeHtml(rule.id);
        if (!isMultiTrackSource(host.getCatalog(), rule.source)) {
            return "";
        }
        return `<div class="condition-track-combobox shared-builder-labeled" data-rule-id="${id}" data-role="track-combo">${cellLabelHtml("Track")}${restingComboboxHtml(comboboxes["track-combo"](rule))}</div>`;
    };

    /**
     * The AND group a rule belongs to, counted from 0.
     *
     * @param {Array<*>} rules @param {number} index @returns {number}
     */
    const groupOf = (rules, index) => host.features.connector
        ? rules.slice(0, index).filter((rule) => rule.connector === "or").length
        : 0;

    /** The combobox that joins a rule to the next one. @param {*} rule @returns {string} */
    const connectorHtml = (rule) => `<div class="condition-connector-combobox" data-rule-id="${escapeHtml(rule.id)}" data-role="connector-combo">`
        + restingComboboxHtml(comboboxes["connector-combo"](rule)) + "</div>";

    /** @param {*} rule @param {number} index @param {import("app/builder-rows").RowList} list @returns {string} */
    const rowHtml = (rule, index, list) => {
        const id = escapeHtml(rule.id);
        const last = index === list.items.length - 1;
        const group = groupOf(list.items, index);
        return `<div class="condition-row shared-builder-row${group % 2 === 1 ? " shared-builder-row--group-alt" : ""}" data-rule-id="${id}" data-group-index="${group}">
            <div class="shared-builder-row-ctl">
                <label class="shared-builder-enabled-label" data-tooltip="Enable/disable rule">
                    <input class="shared-builder-enabled-check" type="checkbox" data-rule-id="${id}" data-action="toggle-enabled"${rule.enabled !== false ? " checked" : ""}>
                </label>
                ${host.features.drag ? '<button class="shared-builder-drag-handle" type="button" data-tooltip="Drag to reorder" aria-label="Drag to reorder" tabindex="-1" draggable="true">⣿</button>' : ""}
                <span class="shared-builder-row-num">${index + 1}</span>
            </div>
            <div class="condition-column" data-role="column">${columnTriggerHtml(host.getCatalog(), wholeColumns(rule), {
                attributes: `data-action="open-column" data-rule-id="${id}"`, empty: "Choose Column", title: "Choose the column this rule checks", wrap: true,
            })}</div>
            ${renderTrackCell(rule)}
            <div class="condition-operator-combobox${isMultiTrackSource(host.getCatalog(), rule.source) ? "" : " condition-operator-combobox--wide"}" data-rule-id="${id}" data-role="operator-combo">${restingComboboxHtml(comboboxes["operator-combo"](rule))}</div>
            ${renderComparisonCell(rule)}
            ${host.features.connector ? `<div class="condition-connector-cell" data-rule-id="${id}">${last ? "" : connectorHtml(rule)}</div>` : ""}
            <div class="shared-builder-row-actions">
                <button class="shared-builder-row-action shared-builder-row-remove" type="button" data-tooltip="Remove rule" data-action="remove-rule" data-rule-id="${id}">−</button>
                <button class="shared-builder-row-action shared-builder-row-duplicate" type="button" data-tooltip="Duplicate rule" data-action="duplicate-rule" data-rule-id="${id}">◻</button>
                <button class="shared-builder-row-action shared-builder-row-add" type="button" data-tooltip="Add rule below" data-action="add-rule-after" data-rule-id="${id}">+</button>
            </div>
        </div>`;
    };

    const rows = createBuilderRows({
        rowClass: "condition-row shared-builder-row",
        id: (rule) => String(rule.id),
        html: rowHtml,
        afterHtml: (rule, index, list) => host.features.connector && index < list.items.length - 1 && rule.connector === "or"
            ? '<div class="shared-builder-divider condition-or-divider" aria-hidden="true"><span>OR</span></div>'
            : "",
        mount: (row, rule, list) => {
            row.classList.toggle("is-disabled", rule.enabled === false);
            fillBooleanValue(row, rule);
            values.mountValueFields(row);
            host.onRowDrawn?.(row, rule, list.container);
        },
        release: (row) => {
            rowComboboxes.get(row)?.forEach((combobox) => combobox.destroy());
            values.destroyValueFields(row);
            if (row.querySelector('.columns-picker-trigger[aria-expanded="true"]')) {
                closeColumnPicker();
            }
        },
        renumber: (row, index, list) => {
            const rule = list.items[index];
            const group = groupOf(list.items, index);
            row.classList.toggle("shared-builder-row--group-alt", group % 2 === 1);
            row.dataset.groupIndex = String(group);
            const number = row.querySelector(".shared-builder-row-num");
            if (number) {
                number.textContent = String(index + 1);
            }
            // The last rule joins nothing, so its cell empties and the one that was last gets
            // its combobox.
            const cell = row.querySelector(".condition-connector-cell");
            const last = index === list.items.length - 1;
            if (cell && last === (cell.childElementCount > 0)) {
                cell.innerHTML = last ? "" : connectorHtml(rule);
            }
        },
    });

    /** Draws the closed Yes or No of a row whose value cell holds one. @param {HTMLElement} row @param {*} rule */
    const fillBooleanValue = (row, rule) => {
        const cell = row.querySelector('[data-role="bool-combo"]');
        if (cell) {
            cell.innerHTML = restingComboboxHtml(comboboxes["bool-combo"](rule));
        }
    };

    /** Lights the rows of the AND groups once an OR splits them. @param {HTMLElement} container @param {Array<*>} rules */
    const markGroups = (container, rules) => {
        container.classList.toggle("shared-builder-rows--grouped", Boolean(host.features.connector)
            && rules.some((rule, index) => index < rules.length - 1 && rule.connector === "or"));
    };

    /** Brings the rows in step after a rule was added, removed, moved, or joined another way. */
    const sync = () => {
        const container = document.getElementById(host.containerId);
        if (!container || host.getRules().length === 0) {
            render();
            return;
        }
        markGroups(container, host.getRules());
        rows.sync(container, host.getRules());
    };

    /** @param {string} [targetId] */
    const render = (targetId = host.containerId) => {
        const container = document.getElementById(targetId);
        if (!container) {
            return;
        }
        let rules = host.getRules();
        if (rules.length === 0) {
            rules = [createEmptyRule()];
            host.setRules(rules);
        }
        markGroups(container, rules);
        rows.render(container, rules);
        bindRowEvents(container);
    };

    /** Draws one row of the host's own list again. @param {string} ruleId */
    const redraw = (ruleId) => {
        const container = document.getElementById(host.containerId);
        if (container) {
            rows.redraw(container, ruleId);
        }
    };

    /** @param {string} ruleId @returns {*} */
    const ruleOf = (ruleId) => host.getRules().find((candidate) => String(candidate.id) === ruleId);

    /**
     * Builds one combobox of a row.
     *
     * @param {HTMLElement} cell
     * @returns {import('app/combobox').ComboboxApi|null}
     */
    const buildCombobox = (cell) => {
        const role = String(cell.dataset.role || "");
        const ruleId = String(cell.dataset.ruleId || "");
        const rule = ruleOf(ruleId);
        const row = cell.closest(".condition-row");
        if (!rule || !row || !comboboxes[role]) {
            return null;
        }
        const {options, value, className, ariaLabel, freeText = false} = comboboxes[role](rule);
        const combobox = createComboBox({
            container: cell,
            ariaLabel,
            options,
            selectedValue: value,
            placeholder: "",
            onChange: (next) => comboboxChanges[role](ruleId, next),
            className,
            allowFreeText: freeText,
        });
        rowComboboxes.set(row, [...(rowComboboxes.get(row) || []), combobox]);
        return combobox;
    };

    /**
     * Opens the column picker of a rule's column, or of the column it compares with.
     *
     * @param {HTMLElement} button
     * @param {string} ruleId
     * @param {{action: string, groups: Array<*>, column: *, onPick: (column: {source: string, field: string}) => void}} cell
     */
    const openColumn = (button, ruleId, {action, groups, column, onPick}) => {
        const referenced = host.getRules().map((candidate) => String(candidate?.source || ""));
        /** @type {{source: string, field: string}|null} */
        let picked = null;
        toggleColumnPicker(button, {
            groups: sourceGroupsForReferences(groups, [...referenced, String(column?.source || "")]),
            columns: wholeColumns(column),
            loadPopulation: host.features.fieldPopulation !== false,
            onChange: ([next]) => {
                picked = next;
            },
            onClose: (restoreFocus) => {
                if (picked) {
                    onPick(picked);
                    redraw(ruleId);
                }
                if (restoreFocus) {
                    const container = document.getElementById(host.containerId);
                    const row = container ? rows.rowOf(container, ruleId) : null;
                    /** @type {HTMLElement|null} */ (row?.querySelector(`[data-action="${action}"]`))?.focus();
                }
            },
        });
    };

    /** The actions a row's buttons name. @type {Record<string, (ruleId: string, button: HTMLElement) => void>} */
    const rowActions = {
        "open-column": (ruleId, button) => openColumn(button, ruleId, {
            action: "open-column", groups: host.getCatalog(), column: ruleOf(ruleId),
            onPick: (column) => onColumnChange(ruleId, column),
        }),
        "open-comparison": (ruleId, button) => {
            const rule = ruleOf(ruleId);
            openColumn(button, ruleId, {
                action: "open-comparison", column: rule.compare_to,
                groups: comparisonCatalog(host.getCatalog(), rule.source, rule.field, rule.compare_to),
                onPick: (column) => onComparisonChange(ruleId, column.source + "." + column.field),
            });
        },
        "remove-rule": (ruleId) => removeRule(ruleId),
        "add-rule-after": (ruleId) => addRule(ruleId),
        "duplicate-rule": (ruleId) => duplicateRule(ruleId),
        "apply-datetime-now": (ruleId) => values.applyDateTimeValue(ruleId, "now"),
        "apply-datetime-today": (ruleId) => values.applyDateTimeValue(ruleId, "today"),
        "apply-datetime-picked": (ruleId) => values.applyDateTimeValue(ruleId, "picked"),
        "value-mode": (ruleId) => onModeChange(ruleId, "value"),
        "field-mode": (ruleId) => onModeChange(ruleId, "field"),
    };

    /**
     * Binds the rows' buttons, checkboxes, and percentage fields once, on the container that
     * outlives them.
     *
     * @param {HTMLElement} container
     */
    const bindRowEvents = (container) => {
        bindRestingComboboxes(container, buildCombobox);
        if (container.dataset.conditionEventsBound === "1") {
            return;
        }
        container.dataset.conditionEventsBound = "1";
        container.addEventListener("click", (event) => {
            const button = event.target instanceof Element ? event.target.closest("button[data-action][data-rule-id]") : null;
            const ruleId = String(button?.getAttribute("data-rule-id") || "");
            if (button instanceof HTMLElement && ruleOf(ruleId)) {
                rowActions[String(button.dataset.action)]?.(ruleId, button);
            }
        });
        container.addEventListener("change", (event) => {
            const checkbox = event.target instanceof Element ? event.target.closest('[data-action="toggle-enabled"]') : null;
            const rule = checkbox ? host.getRules().find((candidate) => candidate.id === /** @type {HTMLElement} */ (checkbox).dataset.ruleId) : null;
            if (!rule) {
                return;
            }
            rule.enabled = /** @type {HTMLInputElement} */ (checkbox).checked;
            checkbox?.closest(".condition-row")?.classList.toggle("is-disabled", !rule.enabled);
            host.onChange();
        });
        container.addEventListener("input", (event) => {
            const input = event.target instanceof Element ? event.target.closest(".condition-percent-input") : null;
            const rule = input ? host.getRules().find((candidate) => candidate.id === /** @type {HTMLInputElement} */ (input).dataset.ruleId) : null;
            if (rule) {
                rule.percent = /** @type {HTMLInputElement} */ (input).value.trim();
                percentDrafts.set(rule.id, rule.percent);
                host.onChange();
            }
        });
        if (host.features.drag) {
            bindDrag(container);
        }
    };

    /** @param {HTMLElement} container */
    const clearDropLines = (container) => {
        container.querySelectorAll(".condition-row").forEach((row) => row.classList.remove("is-drag-over-before", "is-drag-over-after"));
    };

    /** @param {HTMLElement} container */
    const bindDrag = (container) => {
        // Delegated and bound once on the stable container, so a rerender that rebuilds
        // the rows never wires drag to a stale element. Only the drag handle carries
        // draggable="true", so a drag starts there alone, no mousedown arming flag is
        // needed, and selecting text in an input starts no row drag. This mirrors
        // track-editor-ordering.js.
        if (container.dataset.dragBound === "1") {
            return;
        }
        container.dataset.dragBound = "1";

        /** @param {Element} row @returns {number} */
        const indexOfRow = (row) => Array.from(container.querySelectorAll(".condition-row")).indexOf(row);

        const endDrag = () => {
            dragIndex = null;
            clearDropLines(container);
            container.querySelectorAll(".condition-row.is-dragging").forEach((row) => row.classList.remove("is-dragging"));
        };

        container.addEventListener("dragstart", (event) => {
            const handle = event.target instanceof Element ? event.target.closest(".shared-builder-drag-handle") : null;
            const row = handle instanceof Element ? handle.closest(".condition-row") : null;
            if (!(row instanceof HTMLElement)) {
                event.preventDefault();
                return;
            }
            dragIndex = indexOfRow(row);
            row.classList.add("is-dragging");
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = "move";
                // Firefox refuses to start a drag unless dragstart sets transfer data.
                // Without this the handle drag does nothing there.
                if (typeof event.dataTransfer.setData === "function") {
                    event.dataTransfer.setData("text/plain", String(dragIndex));
                }
            }
        });

        container.addEventListener("dragover", (event) => {
            if (dragIndex === null) {
                return;
            }
            const row = event.target instanceof Element ? event.target.closest(".condition-row") : null;
            if (!(row instanceof HTMLElement)) {
                return;
            }
            event.preventDefault();
            clearDropLines(container);
            const target = indexOfRow(row);
            if (dragIndex !== target) {
                markDropLine(row, dragIndex < target);
            }
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = "move";
            }
        });

        container.addEventListener("drop", (event) => {
            const row = event.target instanceof Element ? event.target.closest(".condition-row") : null;
            if (!(row instanceof HTMLElement) || dragIndex === null) {
                dragIndex = null;
                return;
            }
            event.preventDefault();
            const target = indexOfRow(row);
            if (dragIndex !== target) {
                const rules = [...host.getRules()];
                const [moved] = rules.splice(dragIndex, 1);
                rules.splice(target, 0, moved);
                host.setRules(rules);
                host.onChange();
                sync();
            }
            endDrag();
        });

        container.addEventListener("dragend", endDrag);
    };

    /**
     * Moves a rule to another column. A move to another source starts the rule over on it.
     *
     * @param {string} ruleId @param {{source: string, field: string}} column
     */
    const onColumnChange = (ruleId, column) => {
        if (ruleOf(ruleId)?.source !== column.source) {
            onSourceChange(ruleId, column.source);
        }
        onFieldChange(ruleId, column.field);
    };

    /** @param {string} ruleId @param {string} source */
    const onSourceChange = (ruleId, source) => mutateRule(ruleId, (rule) => {
        const right = rule.compare_to ? {...rule.compare_to} : null;
        const operator = rule.operator;
        applySourceChange(rule, host.getCatalog(), source);
        if (host.defaultTrack) {
            delete rule.track;
            applyTrackChange(rule, host.defaultTrack(source) ?? "", {same: true});
        }
        if (right) {
            rule.compare_to = right;
            const leftMeta = getFieldMeta(host.getCatalog(), rule.source, rule.field)?.comparison;
            const rightMeta = getFieldMeta(host.getCatalog(), right.source, right.field)?.comparison;
            if (!leftMeta || !rightMeta || leftMeta.domain !== rightMeta.domain) {
                rule.compare_to = {source: "", field: ""};
            }
            rule.operator = buildComparisonOperatorOptions(host.getCatalog(), rule.source, rule.field)
                .some((option) => option.value === operator) ? operator : "eq";
        }
    });

    /** @param {string} ruleId @param {string} value */
    const onTrackChange = (ruleId, value) => mutateRule(ruleId, (rule) => {
        applyTrackChange(rule, value, {same: true});
    });

    /** @param {string} ruleId @param {string} field */
    const onFieldChange = (ruleId, field) => mutateRule(ruleId, (rule) => {
        const operator = rule.operator;
        applyFieldChange(rule, host.getCatalog(), field);
        if (Object.prototype.hasOwnProperty.call(rule, "compare_to")) {
            const left = getFieldMeta(host.getCatalog(), rule.source, rule.field)?.comparison;
            const right = getFieldMeta(host.getCatalog(), rule.compare_to?.source, rule.compare_to?.field)?.comparison;
            if (!left || !right || left.domain !== right.domain) {
                rule.compare_to = {source: "", field: ""};
            }
            rule.operator = buildComparisonOperatorOptions(host.getCatalog(), rule.source, rule.field)
                .some((option) => option.value === operator) ? operator : "eq";
        }
    });

    /** @param {string} ruleId @param {string} operator */
    const onOperatorChange = (ruleId, operator) => mutateRule(ruleId, (rule) => {
        const wasPercent = PERCENT_COMPARISON_OPERATORS.has(rule.operator);
        const isPercent = PERCENT_COMPARISON_OPERATORS.has(operator);
        if (wasPercent && !isPercent) {
            percentDrafts.set(ruleId, String(rule.percent || ""));
            delete rule.percent;
        } else if (!wasPercent && isPercent) {
            rule.percent = String(percentDrafts.get(ruleId) || "");
        }
        applyOperatorChange(rule, operator);
    });

    /** @param {string} ruleId @param {string} value */
    const onComparisonChange = (ruleId, value) => mutateRule(ruleId, (rule) => {
        const dot = value.indexOf(".");
        rule.compare_to = dot > 0
            ? {source: value.slice(0, dot), field: value.slice(dot + 1)}
            : {source: "", field: ""};
    });

    /** @param {string} ruleId @param {"value"|"field"} mode */
    const onModeChange = (ruleId, mode) => mutateRule(ruleId, (rule) => {
        const fieldMode = Object.prototype.hasOwnProperty.call(rule, "compare_to");
        if ((mode === "field") === fieldMode) {
            return;
        }
        if (mode === "field") {
            valueDrafts.set(ruleId, {values: [...rule.values], operator: rule.operator});
            const draft = fieldDrafts.get(ruleId);
            rule.compare_to = draft?.compare_to ? {...draft.compare_to} : {source: "", field: ""};
            const operatorOptions = buildComparisonOperatorOptions(host.getCatalog(), rule.source, rule.field);
            const requestedOperator = draft?.operator || rule.operator;
            rule.operator = operatorOptions.some((option) => option.value === requestedOperator)
                ? requestedOperator : "eq";
            if (PERCENT_COMPARISON_OPERATORS.has(rule.operator)) {
                rule.percent = String(draft?.percent || percentDrafts.get(ruleId) || "");
            } else {
                delete rule.percent;
            }
            rule.values = [];
        } else {
            if (PERCENT_COMPARISON_OPERATORS.has(rule.operator)) {
                percentDrafts.set(ruleId, String(rule.percent || ""));
            }
            fieldDrafts.set(ruleId, {
                compare_to: {...rule.compare_to},
                percent: String(rule.percent || percentDrafts.get(ruleId) || ""),
                operator: rule.operator,
            });
            delete rule.compare_to;
            delete rule.percent;
            const draft = valueDrafts.get(ruleId);
            rule.values = draft?.values || [];
            rule.operator = draft?.operator || "eq";
        }
    });

    /** @param {string} ruleId @param {string} connector */
    const onConnectorChange = (ruleId, connector) => {
        const rule = host.getRules().find((candidate) => candidate.id === ruleId);
        if (!rule) {
            return;
        }
        applyConnectorChange(rule, connector);
        host.onChange();
        // The connector moves the rows below it to another group.
        queueMicrotask(() => sync());
    };

    /** @param {string} ruleId @param {string} value */
    const onBoolChange = values.setBooleanValue;

    /** @param {string} ruleId @param {(rule:*) => void} mutation */
    const mutateRule = (ruleId, mutation) => {
        const rule = host.getRules().find((candidate) => candidate.id === ruleId);
        if (!rule) {
            return;
        }
        mutation(rule);
        host.onChange();
        queueMicrotask(() => redraw(ruleId));
    };

    /** @param {string} ruleId */
    const removeRule = (ruleId) => {
        const rules = host.getRules().filter((rule) => rule.id !== ruleId);
        host.setRules(rules.length > 0 ? rules : [createEmptyRule()]);
        host.onChange();
        sync();
    };

    /** @param {string|null} [afterRuleId] */
    const addRule = (afterRuleId = null) => {
        const rules = [...host.getRules()];
        const rule = createEmptyRule();
        const index = afterRuleId ? rules.findIndex((candidate) => candidate.id === afterRuleId) : -1;
        if (afterRuleId && index >= 0) {
            rules.splice(index + 1, 0, rule);
        } else {
            rules.push(rule);
        }
        host.setRules(rules);
        host.onChange();
        sync();
        flashRow(rule.id);
    };

    /** @param {string} ruleId */
    const duplicateRule = (ruleId) => {
        const rules = [...host.getRules()];
        const index = rules.findIndex((rule) => rule.id === ruleId);
        if (index < 0) {
            return;
        }
        const source = rules[index];
        const clone = normalizeRule({...source, id: undefined, values: [...source.values],
            ...(source.compare_to ? {compare_to: {...source.compare_to}} : {})});
        rules.splice(index + 1, 0, clone);
        host.setRules(rules);
        host.onChange();
        sync();
        flashRow(clone.id);
    };

    /** @param {string} ruleId */
    const flashRow = (ruleId) => {
        const escaped = typeof CSS !== "undefined" && typeof CSS.escape === "function" ? CSS.escape(ruleId) : ruleId;
        const row = document.querySelector(`.condition-row[data-rule-id="${escaped}"]`);
        if (row instanceof HTMLElement) {
            flashBuilderRow(row);
        }
    };

    /** @type {*} */
    const api = {
        ...values,
        addRule,
        bindRowEvents,
        duplicateRule,
        onBoolChange,
        onColumnChange,
        onConnectorChange,
        onComparisonChange,
        onFieldChange,
        onModeChange,
        onOperatorChange,
        onSourceChange,
        onTrackChange,
        releaseRows: () => {
            const container = document.getElementById(host.containerId);
            if (container) {
                rows.release(container);
            }
        },
        removeRule,
        render,
    };
    return api;
}
