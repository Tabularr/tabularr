import {toast} from "app/toast";
import {markDropLine} from "app/drop-line";
import {
    clearBuilderStatus,
    holdBuilderDraft,
    setBuilderView,
    showBuilderSaved,
    showPresetNotes,
    syncBuilderDeleteButton,
    syncBuilderPresetList,
    withBuilderSaveBusy,
} from "app/builder-modes";
import {loadConditionCatalog, prepareBuilderCatalog} from "app/builder-catalogs";
import {loadBuilderExport, resetBuilderImportFile} from "app/builder-io";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {escapeHtml, extractErrorMessage, flashBuilderRow} from "app/core";
import {automaticIcon, automaticSampleHtml} from "app/automatic-icons";
import {createBuilderRows} from "app/builder-rows";
import {bindRestingComboboxes, cellLabelHtml, restingComboboxHtml} from "app/resting-combobox";
import {createComboBox, getCombobox} from "app/combobox";
import {
    closeColorPopovers,
    colorCssValue,
    colorLabel,
    fillCssValue,
    fillInkCssValue,
    isAdaptiveColor,
    isCompleteColor,
    markSelectedColor,
    normalizeColor,
    openColorPopover,
    renderColorChoices,
    renderColorSwatches,
    repositionColorPopover,
    textCssValue,
} from "app/color-picker";
import {
    applyOperatorChange,
    applyTrackChange,
    buildOperatorOptions,
    buildTrackOptions,
    createMediaSuggest,
    defaultOperatorForField,
    getFieldMeta,
    isMultiTrackSource,
    normalizeRule,
} from "app/condition-catalog";
import {createConditionValues} from "app/condition-values";
import {confirmDialog} from "app/confirm";
import {postForm} from "app/detail-panel";
import {iconHtml} from "app/icons";
import {isHiddenPreset, presetOptions, shownPresetsFirst, toolbarPresets} from "app/preset-lists";
import {fetchTable} from "app/presets";
import {resetImportView, reviewImportedPreset} from "app/preset-check";
import {exportSourceFields, presetSourceFields} from "app/preset-source";
import {builderDescriptionIsDirty, descriptionFields, markBuilderDescriptionSaved, presetDescription, showBuilderDescription, withPresetDescription} from "app/preset-description";
import {appState} from "app/state";
import {initIconPicker} from "app/icon-picker";
import {isDrawableIcon} from "app/icon-picker-validation";
import {fontAwesomeClass} from "app/font-awesome-icons";
import {ICONIFY_PREFIXES, ICONIFY_PREFIX_MAP, iconifySvgUrl} from "app/icon-picker-iconify";
import {flagGlyphToCountryCode, flagImageUrl} from "app/utf-symbols";
import {columnKey} from "app/builder-columns";
import {closeColumnPicker, columnTriggerHtml, toggleColumnPicker} from "app/column-picker";
import {hasTrackColumn, normalizeStyleColumns, sharedOperatorOptions, sortStyleColumns} from "app/style-columns";
import {displayEntry, displaySampleHtml, followColumns, numberOf} from "app/style-display";
import {closeStyleDisplayPicker, openStyleDisplayPicker} from "app/style-display-picker";
import {createStyleWhen, filledWhen, normalizeWhen, whenButtonHtml, whenPanelHtml} from "app/style-when";
import {sourceGroupsForReferences, sourceIsAvailable, uniquePresetDraftName, updateBuilderSourceWarning} from "app/source-options";

/**
 * The Style Builder. It exports the builder's open, save, delete and row actions, and the
 * active-preset controls the toolbar dropdown drives.
 *
 * A style row names the columns it decorates, the track, the condition a cell meets, the Only
 * When conditions its file meets, and a decoration of an icon and three colors. A style on
 * track 2 decorates only the second value of a multi-track cell.
 *
 * A row's controls are built when the row is near the screen, and its icon picker and color
 * popover when they are first opened. An edit redraws its own row.
 */

/** The version of the style preset config, as `UiPreset::STYLE_VERSION`. */
const STYLE_CONFIG_VERSION = 2;

/** The comboboxes of each drawn row. @type {WeakMap<Element, import("app/combobox").ComboboxApi[]>} */
const rowComboboxes = new WeakMap();

/** The icon picker of the row whose icon was last opened. @type {{trigger: HTMLElement, destroy: () => void}|null} */
let iconPicker = null;

function destroyIconPicker() {
    iconPicker?.destroy();
    iconPicker = null;
}

/** The name the loaded preset had when the builder opened, which the dirty check compares against. */
let _styleBuilderOriginalName = "";

/** Records an edit, which also ends the footer's report of the last save. */
function sbMarkDirty() {
    appState.styleBuilderDirty = true;
    clearBuilderStatus("style");
}

const STYLE_ICON_EMPTY_PREVIEW = iconHtml("style-icon");

/** A color as a style holds it, or "" for text that is no color. @param {*} raw @returns {string} */
const storedStyleColor = (raw) => isCompleteColor(String(raw ?? "")) ? String(raw).trim() : "";

/**
 * A style of the builder's buffer. `source` and `field` read its first column, which the value
 * cell takes its suggestions from, and neither is part of what a save sends.
 *
 * @param {*} rule
 * @returns {{id:string,enabled:boolean,columns:Array<{source:string,field:string}>,track?:number|"last",operator:string,values:string[],when:Array<*>,decoration:{icon:string,iconColor:string,borderColor:string,fillColor:string,fillSoft:boolean,textColor:string,iconOnly:boolean,display?:import("app/style-display").StyleDisplay},readonly source:string,readonly field:string}}
 */
function sbNormalizeStyle(rule) {
    const base = normalizeRule({
        ...rule,
        id: /^[\w.:-]{1,80}$/.test(String(rule?.id ?? "")) ? String(rule.id) : "style_" + Math.random().toString(36).slice(2, 10),
        values: Array.isArray(rule?.values) ? rule.values : [],
    });
    const decoration = rule?.decoration || {};
    const icon = isDrawableIcon(decoration.icon) ? String(decoration.icon).trim() : "";
    const fillColor = storedStyleColor(decoration.fillColor);
    const style = {
        id: base.id,
        enabled: base.enabled,
        columns: normalizeStyleColumns(rule?.columns),
        // A style has no rules to share a track with, so it reads Same and No Track as any track.
        ...(base.track !== undefined && base.track !== "same" && base.track !== "none" ? {track: base.track} : {}),
        operator: base.operator,
        values: base.values,
        when: normalizeWhen(rule?.when),
        decoration: {
            icon,
            iconColor: storedStyleColor(decoration.iconColor),
            borderColor: storedStyleColor(decoration.borderColor),
            fillColor,
            // A style with no fill yet starts Soft when it gets one.
            fillSoft: fillColor === "" || decoration.fillSoft === true,
            textColor: storedStyleColor(decoration.textColor),
            iconOnly: icon !== "" && decoration.iconOnly === true,
            ...displayEntry(decoration),
        },
    };
    Object.defineProperty(style, "source", {get: () => style.columns[0]?.source || ""});
    Object.defineProperty(style, "field", {get: () => style.columns[0]?.field || ""});
    return /** @type {*} */ (style);
}

const sbCreateEmptyStyle = () => sbNormalizeStyle({operator: "eq", values: []});

/** @param {string} id @returns {*} */
const styleOf = (id) => appState.styleBuilderRules.find((style) => style.id === id);

/** The config a save or an export writes. */
const sbConfig = () => ({
    version: STYLE_CONFIG_VERSION,
    styles: appState.styleBuilderRules.map((style) => ({
        ...style,
        when: filledWhen(style),
        decoration: {...style.decoration, fillSoft: style.decoration.fillColor !== "" && style.decoration.fillSoft},
    })),
});

const styleSuggest = createMediaSuggest({
    getCatalog: () => appState.styleBuilderCatalog,
    getLookupData: () => appState.filterLookupData,
});
const styleConditionValues = createConditionValues({
    getRules: () => appState.styleBuilderRules,
    setRules: (rules) => {
        appState.styleBuilderRules = rules;
    },
    onChange: () => {
        sbMarkDirty();
    },
    render: (ruleId) => redrawStyleRow(ruleId),
    getFieldMeta: (source, field) => getFieldMeta(appState.styleBuilderCatalog, source, field),
    getLookupData: () => appState.filterLookupData,
    suggest: styleSuggest,
    boolClassName: "style-builder-bool-combobox",
});

const sbRenderValueCell = styleConditionValues.renderValueCell;
const sbOnBoolChange = styleConditionValues.setBooleanValue;

const styleWhen = createStyleWhen({
    getStyle: styleOf,
    getCatalog: () => appState.styleBuilderCatalog,
    getLookupData: () => appState.filterLookupData,
    isTrackSource: (style, source) => isMultiTrackSource(appState.styleBuilderCatalog, source)
        && Boolean(style?.columns.some((column) => column.source === source)),
    onChange: (id) => {
        sbMarkDirty();
        refreshWhenButton(id);
    },
});

// Rendering a row.

/** What the icon color button says while the style has no icon, which is why it is disabled. */
const ICON_COLOR_NEEDS_ICON = "The icon color colors the icon, so choose an icon first.";

/**
 * Renders an icon or text color trigger. The icon color is disabled while the style has no
 * icon, because a color with nothing to color shows nothing. It is disabled through
 * `aria-disabled`, which keeps it in the tab order so its tooltip says why, and it shows its
 * symbol without the saved color, which comes back once an icon is chosen.
 *
 * @param {string} ruleId
 * @param {string} target  "iconColor" or "textColor"
 * @param {string} currentColor A palette token, hex, named color, or empty string.
 * @param {boolean} filled Whether the style's pill has a fill.
 * @param {boolean} [hasIcon] Whether the style has an icon, which the icon color needs.
 * @returns {string}
 */
function sbRenderColorTrigger(ruleId, target, currentColor, filled, hasIcon = true) {
    const ruleIdSafe = escapeHtml(ruleId);

    // Build the symbol element for this trigger.
    let symbolHtml = "";
    if (target === "iconColor") {
        symbolHtml = iconHtml("style-color");
    } else {
        symbolHtml = '<span class="style-builder-text-icon">A</span>';
    }

    const waits = target === "iconColor" && !hasIcon;

    // A set color wraps the symbol in a span carrying that color.
    if (currentColor !== "" && !waits) {
        symbolHtml = '<span class="color-trigger-symbol" style="color:'
            + escapeHtml(sbInkCssValue(target, currentColor, filled)) + '">' + symbolHtml + "</span>";
    }

    const title = waits ? ICON_COLOR_NEEDS_ICON : sbColorTriggerTitle(target, currentColor, filled);

    return `<button class="btn btn--icon color-trigger" type="button"
        data-rule-id="${ruleIdSafe}" data-action="toggle-color-popover"
        data-color-target="${escapeHtml(target)}"
        data-tooltip="${escapeHtml(title)}"${waits ? ` aria-label="${escapeHtml(title)}" aria-disabled="true"` : ""}>${symbolHtml}</button>`;
}

/**
 * Disables the icon color while the style has no icon and enables it as soon as one is chosen.
 * The button is drawn again whenever it waits or stops waiting, so its tooltip, its state, and
 * its symbol, which shows the saved color only while there is an icon, all follow the icon.
 *
 * @param {HTMLElement} row
 * @param {*} style
 */
function syncIconColorTrigger(row, style) {
    const trigger = /** @type {HTMLButtonElement | null} */ (row.querySelector('.color-trigger[data-color-target="iconColor"]'));
    if (!trigger || !style) {
        return;
    }
    const waits = style.decoration.icon === "";
    if (waits || trigger.getAttribute("aria-disabled") === "true") {
        trigger.outerHTML = sbRenderColorTrigger(style.id, "iconColor", style.decoration.iconColor, style.decoration.fillColor !== "", !waits);
    }
}

/**
 * The CSS of an icon or text color. Text takes the colors of a row's text, and the color itself
 * on a filled pill, as `StyleDecoration::textColorVar()` draws it.
 *
 * @param {string} target  "iconColor" or "textColor"
 * @param {string} color
 * @param {boolean} filled Whether the style's pill has a fill.
 * @returns {string}
 */
const sbInkCssValue = (target, color, filled) => target === "textColor" && !filled ? textCssValue(color) : colorCssValue(color);

/** Names the color an icon or text color button shows. @param {string} target @param {string} color @param {boolean} filled */
function sbColorTriggerTitle(target, color, filled) {
    const name = target === "iconColor" ? "icon" : "text";
    return colorLabel(color) || (filled ? `Automatic ${name} color` : `Pick ${name} color`);
}

/** Renders the pill button with its independently chosen fill and border. */
function sbRenderPillTrigger(ruleId, decoration) {
    const {fillColor, fillSoft, borderColor} = decoration;
    const style = [
        fillColor === "" ? "" : `--style-builder-pill-fill:${fillCssValue(fillColor, fillSoft)}`,
        borderColor === "" ? "" : `--style-builder-pill-border:${colorCssValue(borderColor)}`,
    ].filter(Boolean).join(";");
    const title = sbPillTitle(decoration);
    return `<button class="btn btn--icon color-trigger style-builder-pill-trigger" type="button"
        data-rule-id="${escapeHtml(ruleId)}" data-action="toggle-color-popover"
        data-color-target="fillColor" data-tooltip="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">
        <span class="style-builder-pill-swatch${borderColor === "" ? "" : " has-border"}"
            style="${escapeHtml(style)}" aria-hidden="true"></span>
    </button>`;
}

/** Renders the Show As button, which holds a small bar and is on while the style shows a shape or a scale. */
function sbRenderDisplayTrigger(style) {
    const fits = numberOf(appState.styleBuilderCatalog, style.columns) !== null;
    const title = fits ? "Show as" : "Show As works only on columns that hold numbers";
    return `<button class="btn btn--icon style-builder-display-trigger${style.decoration.display ? " is-selected" : ""}" type="button"
        data-rule-id="${escapeHtml(style.id)}" data-action="open-display" aria-haspopup="dialog" aria-expanded="false"
        data-tooltip="${title}" aria-label="${title}"${fits ? "" : " disabled"}><span class="style-builder-display-glyph">${iconHtml("style-display")}</span></button>`;
}

/** Names the two independent colors shown by the pill button. */
function sbPillTitle({fillColor, fillSoft, borderColor}) {
    return "Pill colors: fill " + (fillColor === "" ? "none" : (fillSoft ? "soft " : "solid ") + colorLabel(fillColor))
        + ", border " + (colorLabel(borderColor) || "none");
}

/**
 * Renders the compact icon control beside the three color controls.
 *
 * The button previews the chosen icon and carries `is-selected` while one is set. An empty
 * rule draws a star, and the exact icon codes live inside the
 * picker's Advanced disclosure.
 *
 * @param {string} ruleId
 * @param {string} currentIcon
 * @param {string} currentIconColor
 * @returns {string}
 */
function sbRenderIconTrigger(ruleId, currentIcon, currentIconColor) {
    const selected = currentIcon === "" ? "" : " is-selected";
    const colorStyle = currentIconColor === "" ? ""
        : ` style="--style-deco-icon-color:${escapeHtml(colorCssValue(currentIconColor))}"`;
    const preview = currentIcon === ""
        ? STYLE_ICON_EMPTY_PREVIEW
        : sbRenderStyleDecorationIcon(currentIcon);
    return `<button class="btn btn--icon style-builder-icon-trigger${selected}" type="button"
        data-rule-id="${escapeHtml(ruleId)}" data-action="open-icon" data-tooltip="Choose icon" aria-label="${currentIcon === "" ? "Choose icon" : "Change icon"}" aria-haspopup="dialog" aria-expanded="false"${colorStyle}>
        <span class="icon-picker-trigger-preview${currentIcon === "" ? " is-empty" : ""}" data-icon-picker-preview><span class="style-builder-icon-glyph">${preview}</span></span>
    </button>`;
}

/** Whether a color is the text's or icon's of a filled pill, which takes fixed colors only. @param {*} style @param {string} target */
const isInkTarget = (style, target) => (target === "iconColor" || target === "textColor") && style.decoration.fillColor !== "";

/**
 * Renders what the popover offers for one color of a style.
 *
 * The options and their markup come from app/color-picker. The two data attributes carried
 * here name the row and the color the option edits.
 *
 * @param {*} style
 * @param {string} target  "iconColor", "fillColor", "borderColor" or "textColor"
 * @returns {string}
 */
function sbRenderColorOptions(style, target) {
    const color = style.decoration[target];
    const dataAttrs = {"rule-id": style.id, "color-target": target};
    if (isInkTarget(style, target)) {
        return renderColorChoices(color, dataAttrs);
    }
    const fillShade = style.decoration.fillSoft ? "soft" : "solid";
    const shade = target === "textColor" ? "text" : target === "fillColor" ? fillShade : "";
    return renderColorSwatches(color, dataAttrs, shade);
}

/**
 * The Columns cell: the first column by name, and a count of the rest.
 *
 * @param {*} style @returns {string}
 */
function sbColumnsButtonHtml(style) {
    return columnTriggerHtml(appState.styleBuilderCatalog, style.columns, {
        attributes: `data-rule-id="${escapeHtml(style.id)}" data-action="open-columns"`,
        empty: "Choose Columns",
        title: "Choose the columns this style decorates",
    });
}

/**
 * The options and the value of one of a row's comboboxes, by its role.
 *
 * @type {Record<string, (style: *) => Parameters<typeof restingComboboxHtml>[0]>}
 */
const styleComboboxes = {
    "track-combo": (style) => ({
        options: buildTrackOptions(style.track), value: String(style.track ?? ""), className: "style-builder-track-select", freeText: true, ariaLabel: "Track",
    }),
    "operator-combo": (style) => ({
        options: style.columns.length === 0
            ? buildOperatorOptions(appState.styleBuilderCatalog, "", "")
            : sharedOperatorOptions(appState.styleBuilderCatalog, style.columns),
        value: style.operator, className: "style-builder-operator-select", ariaLabel: "Operator", disabled: style.columns.length === 0,
    }),
    "bool-combo": (style) => ({
        options: [{value: "1", label: "Yes"}, {value: "0", label: "No"}], value: style.values[0] || "1", className: "style-builder-bool-select", ariaLabel: "Value",
    }),
};

/** What a pick in each combobox does. @type {Record<string, (id: string, value: string) => void>} */
const styleComboboxChanges = {
    "track-combo": (id, value) => {
        updateStyle(id, (style) => applyTrackChange(style, value));
        queueMicrotask(() => redrawStyleRow(id));
    },
    "operator-combo": (id, value) => {
        updateStyle(id, (style) => applyOperatorChange(style, value));
        queueMicrotask(() => redrawStyleRow(id));
    },
    "bool-combo": (id, value) => sbOnBoolChange(id, value),
};

/**
 * Builds one combobox of a style's row. The rows of an Only When panel build their own.
 *
 * @param {HTMLElement} cell
 * @returns {import("app/combobox").ComboboxApi|null}
 */
function buildStyleCombobox(cell) {
    const role = String(cell.dataset.role || "");
    const id = String(cell.dataset.ruleId || "");
    const style = styleOf(id);
    const row = cell.closest(".style-builder-row");
    if (!style || !row || !styleComboboxes[role]) {
        return null;
    }
    const {options, value, className, ariaLabel, freeText = false} = styleComboboxes[role](style);
    const combobox = createComboBox({
        container: cell,
        ariaLabel,
        options,
        selectedValue: value,
        placeholder: "",
        onChange: (next) => styleComboboxChanges[role](id, next),
        className,
        allowFreeText: freeText,
    });
    rowComboboxes.set(row, [...(rowComboboxes.get(row) || []), combobox]);
    return combobox;
}

/** @param {*} style @param {number} idx @param {import("app/builder-rows").RowList} list */
function sbRenderStyleRow(style, idx, list) {
    const ruleIdSafe = escapeHtml(style.id);
    const isWhenOpen = list.container.id === "style-builder-rows" && styleWhen.isOpen(style.id);
    const iconOnly = style.decoration.iconOnly === true && style.decoration.icon !== "";

    return `<div class="style-builder-row shared-builder-row" data-rule-id="${ruleIdSafe}">
        <div class="shared-builder-row-ctl">
            <label class="shared-builder-enabled-label" data-tooltip="Enable/disable style">
                <input class="shared-builder-enabled-check" type="checkbox" data-rule-id="${ruleIdSafe}" data-action="toggle-enabled"${style.enabled !== false ? " checked" : ""}>
            </label>
            <button class="shared-builder-drag-handle" type="button" data-tooltip="Drag to reorder" aria-label="Drag to reorder" tabindex="-1" draggable="true">⣿</button>
            <span class="shared-builder-row-num">${idx + 1}</span>
        </div>
        <div class="style-builder-columns" data-role="columns">${sbColumnsButtonHtml(style)}</div>
        ${hasTrackColumn(appState.styleBuilderCatalog, style.columns)
            ? `<div class="style-builder-track-combobox shared-builder-labeled" data-rule-id="${ruleIdSafe}" data-role="track-combo">${cellLabelHtml("Track")}${restingComboboxHtml(styleComboboxes["track-combo"](style))}</div>`
            : ""}
        <div class="style-builder-operator-combobox${hasTrackColumn(appState.styleBuilderCatalog, style.columns) ? "" : " style-builder-operator-combobox--wide"}" data-rule-id="${ruleIdSafe}" data-role="operator-combo">${restingComboboxHtml(styleComboboxes["operator-combo"](style))}</div>
        ${sbRenderValueCell(style)}
        <div class="style-builder-when-cell" data-role="when">${whenButtonHtml(style, isWhenOpen)}</div>
        <div class="style-builder-deco-group${style.decoration.fillColor === "" ? "" : " is-filled"}">
            <input class="style-builder-icon-input" type="hidden" data-rule-id="${ruleIdSafe}" value="${escapeHtml(style.decoration.icon)}">
            ${sbRenderIconTrigger(style.id, style.decoration.icon, style.decoration.iconColor)}
            ${sbRenderColorTrigger(style.id, "iconColor", style.decoration.iconColor, style.decoration.fillColor !== "", style.decoration.icon !== "")}
            ${sbRenderPillTrigger(style.id, style.decoration)}
            ${sbRenderDisplayTrigger(style)}
            ${sbRenderColorTrigger(style.id, "textColor", style.decoration.textColor, style.decoration.fillColor !== "")}
            <button class="btn btn--icon style-builder-icon-only-trigger${iconOnly ? " is-selected" : ""}" type="button"
                data-rule-id="${ruleIdSafe}" data-action="toggle-icon-only" data-tooltip="Icon only" aria-label="Icon only"
                aria-pressed="${iconOnly}"${style.decoration.icon === "" ? " disabled" : ""}>
                ${iconHtml("style-icon-only")}
            </button>
        </div>
        <div class="${previewClass(style)}" data-preview-rule="${ruleIdSafe}">${sbRenderStyleDecorationPreview(style)}</div>
        <div class="shared-builder-row-actions">
            <button class="shared-builder-row-action shared-builder-row-remove" type="button" data-tooltip="Remove style" data-action="remove-style" data-rule-id="${ruleIdSafe}">−</button>
            <button class="shared-builder-row-action shared-builder-row-duplicate" type="button" data-tooltip="Duplicate style" data-action="duplicate-style" data-rule-id="${ruleIdSafe}">◻</button>
            <button class="shared-builder-row-action shared-builder-row-add" type="button" data-tooltip="Add style" data-action="add-style-after" data-rule-id="${ruleIdSafe}">+</button>
        </div>
        ${isWhenOpen ? whenPanelHtml(style) : ""}
    </div>`;
}

/**
 * Builds an Iconify SVG URL for a prefixed icon spec such as "md-box-outline". It returns
 * null where the prefix is not recognized.
 *
 * The color is applied through CSS, with `mask-image` and `background-color`, rather than
 * through Iconify's `?color=` query parameter, so the selected CSS variable drives every
 * color.
 *
 * @param {string} iconSpec  a prefixed spec such as "md-box-outline"
 * @returns {string | null}
 */
function sbSvgIconUrl(iconSpec) {
    let found = null;
    for (const pfx of ICONIFY_PREFIXES) {
        if (iconSpec.startsWith(pfx)) {
            found = pfx;
            break;
        }
    }
    if (!found) {
        return null;
    }

    const iconifyPrefix = ICONIFY_PREFIX_MAP[found];
    const name = iconSpec.slice(found.length);
    if (!name) {
        return null;
    }

    return iconifySvgUrl(iconifyPrefix, name);
}

/** The number a shape's sample holds, which is short enough to fit beside the shape. */
const SAMPLE_NUMBER = "70";

/** @param {*} decoration @returns {boolean} whether a style draws a shape with a number in or beside it */
const isShape = (decoration) => Boolean(decoration?.display) && decoration.display.as !== "value";

/** The preview cell's class, which says that a shape stands in a pill or beside an icon. @param {*} style */
function previewClass({decoration}) {
    const framed = decoration.icon !== "" || decoration.borderColor !== "" || decoration.fillColor !== "";
    return "style-builder-deco-preview" + (isShape(decoration) && framed ? " style-builder-deco-preview--dense" : "");
}

/**
 * Renders the decoration preview here, from the style rule already loaded.
 *
 * Keeping it synchronous avoids one HTMX request per style row, which costs most on a large
 * template and can race with the row's combobox setup.
 *
 * @param {*} style
 * @param {string} [text] the value it draws, which a review gives as the style's own
 * @returns {string}
 */
function sbRenderStyleDecorationPreview(style, text = "Value") {
    const deco = style?.decoration || {};
    const value = escapeHtml(text);
    const icon = String(deco.icon || "");
    const iconColor = String(deco.iconColor || "");
    const borderColor = String(deco.borderColor || "");
    // A scale over a pill is the pill's fill, so the style's own fill gives way.
    const fillColor = deco.display?.on === "pill" ? "" : String(deco.fillColor || "");
    const fillSoft = deco.fillSoft === true;
    const textColor = String(deco.textColor || "");
    const renderedIcon = icon === "" ? "" : sbRenderStyleDecorationIcon(icon);
    const iconOnly = renderedIcon !== "" && deco.iconOnly === true;

    const sample = deco.display ? displaySampleHtml(deco.display, isShape(deco) ? SAMPLE_NUMBER : value) : value;
    const framed = icon !== "" || borderColor !== "" || fillColor !== "";

    if (deco.display && !framed && textColor === "") {
        return sample;
    }
    if (icon === "" && iconColor === "" && borderColor === "" && fillColor === "" && textColor === "") {
        return '<span class="style-deco-empty">&mdash;</span>';
    }

    const styleParts = [];
    if (iconColor !== "") {
        styleParts.push(`--style-deco-icon-color:${colorCssValue(iconColor)}`);
    }
    if (borderColor !== "") {
        styleParts.push(`--style-deco-border-color:${colorCssValue(borderColor)}`);
    }
    if (fillColor !== "") {
        styleParts.push(`--style-deco-fill-color:${fillCssValue(fillColor, fillSoft)}`);
        styleParts.push(`--style-deco-fill-ink:${fillInkCssValue(fillColor, fillSoft)}`);
    }
    if (textColor !== "") {
        styleParts.push(`--style-deco-text-color:${sbInkCssValue("textColor", textColor, fillColor !== "")}`);
    }

    const borderAttr = borderColor !== "" ? ' data-style-border="true"' : "";
    const fillAttr = fillColor !== "" ? ' data-style-fill="true"' : "";
    const iconHtml = renderedIcon === "" ? "" : `<span class="style-deco-icon-wrap">${renderedIcon}</span>`;
    const textHtml = iconOnly ? "" : iconHtml === "" ? sample : `<span class="style-deco-text">${sample}</span>`;
    const iconOnlyAttrs = iconOnly ? ` data-style-icon-only="true" data-tooltip="${value}" aria-label="${value}" role="img"` : "";
    return `<span class="style-deco" style="${escapeHtml(styleParts.join(";"))}"${borderAttr}${fillAttr}${iconOnlyAttrs}>`
        + iconHtml
        + textHtml
        + "</span>";
}

/**
 * Renders one style-builder decoration icon without a network request.
 *
 * @param {string} spec
 * @returns {string}
 */
function sbRenderStyleDecorationIcon(spec) {
    if (!isDrawableIcon(spec)) {
        return "";
    }
    // The row draws a sample, because the icon differs by cell.
    const automatic = automaticIcon(spec);
    if (automatic) {
        return automaticSampleHtml(automatic.samples[0]);
    }

    if (spec.startsWith("utf:")) {
        const glyph = spec.slice(4);
        if (flagGlyphToCountryCode(glyph).length === 2) {
            return `<img src="${escapeHtml(flagImageUrl(glyph))}" alt="${escapeHtml(glyph)}" class="utf-flag-img">`;
        }
        return `<span class="utf-icon">${escapeHtml(glyph)}</span>`;
    }

    if (spec.startsWith("sh-")) {
        const name = spec.slice(3);
        const src = `/ui/icons/selfhst/${encodeURIComponent(name)}`;
        return `<img src="${escapeHtml(src)}" alt="${escapeHtml(name)}" class="file-icon file-icon-sh" height="14" width="14" loading="lazy">`;
    }

    if (spec.startsWith("fa-")) {
        const [name, color = ""] = spec.split("-#");
        const style = colorCssValue("#" + color) === "" ? "" : ` style="color:#${escapeHtml(color)}"`;
        return `<i class="fa-solid ${escapeHtml(fontAwesomeClass(name))}"${style} aria-hidden="true"></i>`;
    }

    const svgUrl = sbSvgIconUrl(spec);
    if (!svgUrl) {
        return "";
    }

    const escapedUrl = escapeHtml(svgUrl);
    return `<span class="style-deco-icon-mask" style="mask-image:url(${escapedUrl})" aria-hidden="true"></span>`;
}

const styleRows = createBuilderRows({
    rowClass: "style-builder-row shared-builder-row",
    id: (style) => String(style.id),
    html: sbRenderStyleRow,
    mount: mountStyleRow,
    release: releaseStyleRow,
    renumber: (row, index) => {
        const number = row.querySelector(".shared-builder-row-num");
        if (number) {
            number.textContent = String(index + 1);
        }
    },
});

/** Whether an event came from the condition rows of a style's Only When panel. @param {Event} event */
const inWhenPanel = (event) => event.target instanceof Element && event.target.closest(".condition-row") !== null;

/** @returns {HTMLElement|null} the rows of the preset the builder edits */
const styleRowsContainer = () => document.getElementById("style-builder-rows");

/** Draws one row again after its style changed. @param {string} id */
function redrawStyleRow(id) {
    const container = styleRowsContainer();
    if (container) {
        updateBuilderSourceWarning("style", appState.styleBuilderCatalog, styleBuilderCurrentSources());
        styleRows.redraw(container, id);
    }
}

/** Brings the rows in step after a style was added, removed, or moved. */
function syncStyleRows() {
    const container = styleRowsContainer();
    if (container) {
        updateBuilderSourceWarning("style", appState.styleBuilderCatalog, styleBuilderCurrentSources());
        styleRows.sync(container, appState.styleBuilderRules);
    }
}

function renderStyleBuilderRows(targetId = "style-builder-rows") {
    const container = document.getElementById(targetId);
    if (!container) {
        return;
    }
    if (appState.styleBuilderRules.length === 0) {
        appState.styleBuilderRules = [sbCreateEmptyStyle()];
    }
    updateBuilderSourceWarning("style", appState.styleBuilderCatalog, styleBuilderCurrentSources());
    styleRows.render(container, appState.styleBuilderRules);
    bindStyleRowEvents(container);
}

/**
 * Builds one row's value field, and draws its Yes or No at rest.
 *
 * @param {HTMLElement} row @param {*} style @param {import("app/builder-rows").RowList} list
 */
function mountStyleRow(row, style, list) {
    const id = String(style.id);
    const catalog = appState.styleBuilderCatalog;
    row.classList.toggle("is-disabled", style.enabled === false);
    row.classList.toggle("is-source-unavailable", style.columns.length > 0
        && style.columns.every((column) => !sourceIsAvailable(catalog, column.source)));
    const boolean = row.querySelector('[data-role="bool-combo"]');
    if (boolean) {
        boolean.innerHTML = restingComboboxHtml(styleComboboxes["bool-combo"](style));
    }
    styleConditionValues.mountValueFields(row);
    if (list.container.id === "style-builder-rows") {
        styleWhen.mount(id);
    }
}

/** @param {HTMLElement} row */
function releaseStyleRow(row) {
    rowComboboxes.get(row)?.forEach((combobox) => combobox.destroy());
    styleConditionValues.destroyValueFields(row);
    if (row.querySelector(".style-when")) {
        styleWhen.release(String(row.dataset.ruleId || ""));
    }
    if (iconPicker && row.contains(iconPicker.trigger)) {
        destroyIconPicker();
    }
    if (row.querySelector(".style-builder-color-popover:not([hidden])")) {
        closeColorPopovers();
    }
    if (row.querySelector('.columns-picker-trigger[aria-expanded="true"]')) {
        closeColumnPicker();
    }
    if (row.querySelector('.style-builder-display-trigger[aria-expanded="true"]')) {
        closeStyleDisplayPicker();
    }
}

/** What each of a row's buttons does. @type {Record<string, (id: string, button: HTMLElement, row: HTMLElement) => void>} */
const styleRowActions = {
    "remove-style": (id) => sbRemoveStyle(id),
    "add-style-after": (id) => sbAddStyleAfter(id),
    "duplicate-style": (id) => sbDuplicateStyle(id),
    "open-columns": (id, button) => openColumns(id, button),
    "toggle-when": (id) => {
        styleWhen.toggle(id);
        redrawStyleRow(id);
    },
    "clear-when": (id) => {
        styleWhen.clear(id);
        sbMarkDirty();
        redrawStyleRow(id);
        /** @type {HTMLElement|null} */ (styleRowElement(id)?.querySelector('[data-action="toggle-when"]'))?.focus();
    },
    "open-icon": (id, button, row) => openIconPicker(id, button, row),
    "open-display": (id, button, row) => openDisplay(id, button, row),
    "toggle-icon-only": (id, button, row) => {
        const style = styleOf(id);
        style.decoration.iconOnly = !style.decoration.iconOnly && style.decoration.icon !== "";
        sbMarkDirty();
        button.classList.toggle("is-selected", style.decoration.iconOnly);
        button.setAttribute("aria-pressed", String(style.decoration.iconOnly));
        updatePerRowPreview(row, id);
    },
    "toggle-color-popover": (id, button, row) => toggleColorPopover(id, button, row),
    "apply-datetime-now": (id) => styleConditionValues.applyDateTimeValue(id, "now"),
    "apply-datetime-today": (id) => styleConditionValues.applyDateTimeValue(id, "today"),
    "apply-datetime-picked": (id) => styleConditionValues.applyDateTimeValue(id, "picked"),
};

/** @param {string} id @returns {HTMLElement|null} */
function styleRowElement(id) {
    const container = styleRowsContainer();
    return container ? styleRows.rowOf(container, id) : null;
}

/**
 * Binds the rows' events once, on the container that outlives them.
 *
 * @param {HTMLElement} container
 */
function bindStyleRowEvents(container) {
    // Reordering by drag and drop is delegated on the stable container and bound once, so a
    // re-render, which rebuilds the rows, wires no drag to a stale element. Only the drag
    // handle carries draggable="true", so a drag starts there and nowhere else, which needs
    // no arming flag on mousedown and leaves text selection in an input, and a click
    // elsewhere, alone. It mirrors track-editor-ordering.js.
    if (container.dataset.dragBound !== "1") {
        container.dataset.dragBound = "1";

        // The row index comes from the row class rather than from container.children. It has
        // to line up with appState.styleBuilderRules, and a non-row child the container
        // gains, such as an empty-state note or a drop placeholder, shifts a children-based
        // index off the rule it names.
        /** @param {Element} row @returns {number} */
        const indexOfRow = (row) => Array.from(container.querySelectorAll(".style-builder-row")).indexOf(row);

        container.addEventListener("dragstart", (e) => {
            const de = /** @type {DragEvent} */ (e);
            if (inWhenPanel(e)) {
                return;
            }
            const handle = e.target instanceof Element ? e.target.closest(".shared-builder-drag-handle") : null;
            const row = handle instanceof Element ? handle.closest(".style-builder-row") : null;
            if (!(row instanceof HTMLElement)) {
                e.preventDefault();
                return;
            }
            appState.styleBuilderDragIndex = indexOfRow(row);
            row.classList.add("is-dragging");
            if (de.dataTransfer) {
                de.dataTransfer.effectAllowed = "move";
                // Firefox starts no drag unless dragstart sets transfer data, so without this
                // the handle drag does nothing there. track-editor-ordering.js, which this
                // mirrors, sets it too.
                if (typeof de.dataTransfer.setData === "function") {
                    de.dataTransfer.setData("text/plain", String(appState.styleBuilderDragIndex));
                }
            }
        });

        container.addEventListener("dragover", (e) => {
            const de = /** @type {DragEvent} */ (e);
            const row = e.target instanceof Element ? e.target.closest(".style-builder-row") : null;
            if (!(row instanceof HTMLElement) || appState.styleBuilderDragIndex === null) {
                return;
            }
            de.preventDefault();
            container.querySelectorAll(".style-builder-row").forEach((r) => r.classList.remove("is-drag-over-before", "is-drag-over-after"));
            const targetIdx = indexOfRow(row);
            const fromIdx = appState.styleBuilderDragIndex;
            if (fromIdx !== targetIdx) {
                markDropLine(row, fromIdx < targetIdx);
            }
            if (de.dataTransfer) {
                de.dataTransfer.dropEffect = "move";
            }
        });

        container.addEventListener("drop", (e) => {
            const de = /** @type {DragEvent} */ (e);
            const row = e.target instanceof Element ? e.target.closest(".style-builder-row") : null;
            if (!(row instanceof HTMLElement) || appState.styleBuilderDragIndex === null) {
                appState.styleBuilderDragIndex = null;
                return;
            }
            de.preventDefault();
            const toIdx = indexOfRow(row);
            const fromIdx = appState.styleBuilderDragIndex;
            if (fromIdx !== toIdx) {
                const rules = appState.styleBuilderRules;
                const [moved] = rules.splice(fromIdx, 1);
                rules.splice(toIdx, 0, moved);
                sbMarkDirty();
                syncStyleRows();
                container.querySelectorAll(".style-builder-row").forEach((r) => r.classList.remove("is-dragging", "is-drag-over-before", "is-drag-over-after"));
            }
            appState.styleBuilderDragIndex = null;
        });

        container.addEventListener("dragend", () => {
            appState.styleBuilderDragIndex = null;
            container.querySelectorAll(".style-builder-row").forEach((r) => r.classList.remove("is-dragging", "is-drag-over-before", "is-drag-over-after"));
        });
    }

    bindRestingComboboxes(container, buildStyleCombobox);
    if (container.dataset.styleEventsBound === "1") {
        return;
    }
    container.dataset.styleEventsBound = "1";
    container.addEventListener("click", (event) => {
        const button = event.target instanceof Element && !inWhenPanel(event) ? event.target.closest("button[data-action][data-rule-id]") : null;
        const row = button?.closest(".style-builder-row");
        const id = String(button?.getAttribute("data-rule-id") || "");
        if (button instanceof HTMLElement && row instanceof HTMLElement && styleOf(id)) {
            styleRowActions[String(button.dataset.action)]?.(id, button, row);
        }
    });
    container.addEventListener("change", (event) => {
        const checkbox = event.target instanceof Element && !inWhenPanel(event) ? event.target.closest('[data-action="toggle-enabled"]') : null;
        const style = checkbox instanceof HTMLInputElement ? styleOf(String(checkbox.dataset.ruleId || "")) : null;
        if (checkbox instanceof HTMLInputElement && style) {
            style.enabled = checkbox.checked;
            sbMarkDirty();
            checkbox.closest(".style-builder-row")?.classList.toggle("is-disabled", !checkbox.checked);
        }
    });
}

const NO_SHARED_CONDITION = "This column has no condition in common with the selected columns.";

/** Opens the column picker under a row's Columns cell. @param {string} id @param {HTMLElement} button */
function openColumns(id, button) {
    const before = JSON.stringify(styleOf(id).columns);
    const groups = sourceGroupsForReferences(appState.styleBuilderCatalog, styleOf(id).columns.map((column) => column.source));
    toggleColumnPicker(button, {
        groups,
        columns: styleOf(id).columns,
        multiple: true,
        order: (columns) => sortStyleColumns(groups, columns),
        refusal: (column, columns) => columns.length === 0 || sharedOperatorOptions(groups, [...columns, column]).length > 0
            ? "" : NO_SHARED_CONDITION,
        onChange: (columns) => {
            updateStyle(id, (style) => applyColumnsChange(style, columns));
            // The row is drawn again when the picker closes, because the picker hangs off
            // this button.
            const fresh = document.createElement("template");
            fresh.innerHTML = sbColumnsButtonHtml(styleOf(id));
            button.replaceChildren(.../** @type {Element} */ (fresh.content.firstElementChild).childNodes);
        },
        onClose: (restoreFocus) => {
            if (styleOf(id) && JSON.stringify(styleOf(id).columns) !== before) {
                redrawStyleRow(id);
            }
            if (restoreFocus) {
                /** @type {HTMLElement|null} */ (styleRowElement(id)?.querySelector('[data-action="open-columns"]'))?.focus();
            }
        },
    });
}

/** Opens the Show As popover at a row's button. @param {string} id @param {HTMLElement} button @param {HTMLElement} row */
function openDisplay(id, button, row) {
    if (button.getAttribute("aria-expanded") === "true") {
        closeStyleDisplayPicker();
        return;
    }
    const style = styleOf(id);
    const number = numberOf(appState.styleBuilderCatalog, style.columns);
    if (number === null) {
        return;
    }
    button.setAttribute("aria-expanded", "true");
    openStyleDisplayPicker({
        anchor: button,
        display: style.decoration.display || null,
        columns: style.columns.map(columnKey),
        number,
        onChange: (display) => {
            updateStyle(id, (edited) => {
                delete edited.decoration.display;
                Object.assign(edited.decoration, display === null ? {} : {display});
            });
            button.classList.toggle("is-selected", display !== null);
            updatePerRowPreview(row, id);
        },
        onClose: (restoreFocus) => {
            button.setAttribute("aria-expanded", "false");
            if (restoreFocus) {
                button.focus();
            }
        },
    });
}

/**
 * Gives a style its columns. A style moved to other columns starts over with a condition that
 * fits them, and one that gains or loses a column keeps its condition while every column takes
 * it.
 *
 * @param {*} style @param {Array<{source: string, field: string}>} columns
 */
function applyColumnsChange(style, columns) {
    const catalog = appState.styleBuilderCatalog;
    const kept = columns.some((column) => style.columns.some((current) => columnKey(current) === columnKey(column)));
    const before = style.columns;
    style.columns = columns;
    followColumns(style, catalog, before);
    if (!hasTrackColumn(catalog, columns)) {
        delete style.track;
    }
    if (!kept) {
        style.operator = defaultOperatorForField(catalog, style.source, style.field);
        style.values = [];
    }
    const shared = sharedOperatorOptions(catalog, columns);
    if (columns.length > 0 && !shared.some((option) => option.value === style.operator)) {
        style.operator = shared[0]?.value || "eq";
        style.values = [];
    }
}

/** Opens a row's icon picker, building it on the first use. @param {string} id @param {HTMLElement} trigger @param {HTMLElement} row */
function openIconPicker(id, trigger, row) {
    if (iconPicker?.trigger === trigger) {
        return;
    }
    destroyIconPicker();
    const input = /** @type {HTMLInputElement | null} */ (row.querySelector(".style-builder-icon-input"));
    if (!input) {
        return;
    }
    // The picker takes over the trigger's press from the next one on.
    iconPicker = {
        trigger,
        destroy: initIconPicker({
            trigger,
            valueInput: input,
            profile: "style",
            groupResults: false,
            allowEmpty: true,
            renderTrigger: (spec) => spec === "" ? STYLE_ICON_EMPTY_PREVIEW : sbRenderStyleDecorationIcon(spec),
            onCommit: (spec) => sbOnIconChange(id, spec),
            openAtOnce: true,
        }),
    };
    input.addEventListener("input", () => {
        const typed = input.value.trim();
        sbOnIconChange(id, typed);
        const iconOnly = /** @type {HTMLButtonElement | null} */ (row.querySelector(".style-builder-icon-only-trigger"));
        if (iconOnly) {
            const selected = styleOf(id)?.decoration.iconOnly === true;
            iconOnly.disabled = typed === "";
            iconOnly.classList.toggle("is-selected", selected);
            iconOnly.setAttribute("aria-pressed", String(selected));
        }
        syncIconColorTrigger(row, styleOf(id));
        updatePerRowPreview(row, id);
    });
}

/**
 * The one color popover of a rows container, moved to the row that opens it. It is made on
 * first use.
 *
 * @param {HTMLElement} row @returns {HTMLElement}
 */
function colorPopoverFor(row) {
    const container = /** @type {HTMLElement} */ (row.parentElement);
    const group = /** @type {HTMLElement} */ (row.querySelector(".style-builder-deco-group"));
    let popover = /** @type {HTMLElement|null} */ (container.querySelector(".style-builder-color-popover"));
    if (!popover) {
        popover = document.createElement("div");
        popover.className = "popover popover--sm color-popover color-popover--inline style-builder-color-popover";
        popover.hidden = true;
        popover.innerHTML = `<div class="tabs style-builder-pill-targets" role="tablist" aria-label="Pill colors" hidden>
                <button type="button" class="tabs__tab" data-pill-target="fillColor" role="tab" aria-selected="false">Fill</button>
                <button type="button" class="tabs__tab" data-pill-target="borderColor" role="tab" aria-selected="false">Border</button>
            </div>
            <div class="segmented-control segmented-control--sm segmented-control--fill style-builder-fill-shades" role="group" aria-label="Fill" hidden>
                <button type="button" class="segmented-control__item" data-fill-shade="soft" aria-pressed="false">Soft</button>
                <button type="button" class="segmented-control__item" data-fill-shade="solid" aria-pressed="false">Solid</button>
            </div>
            <div class="color-options"></div>
            <div class="color-hex-row">
                <input class="color-hex-input" type="text" placeholder="Color" aria-label="Color name or hex value" autocomplete="off" spellcheck="false">
                <button class="btn color-reset" type="button" data-action="reset-color" data-tooltip="Reset to default color">&times;</button>
            </div>`;
        bindColorPopover(popover);
    }
    if (popover.parentElement !== group) {
        group.appendChild(popover);
    }
    return popover;
}

/** The row and style a popover edits. @param {HTMLElement} popover */
function colorPopoverTarget(popover) {
    const row = /** @type {HTMLElement} */ (popover.closest(".style-builder-row"));
    const id = String(row?.dataset.ruleId || "");
    return {row, id, style: styleOf(id), target: String(popover.dataset.activeTarget || "")};
}

/** @param {HTMLElement} popover @param {string} color */
function applyPopoverColor(popover, color) {
    const {row, id, target} = colorPopoverTarget(popover);
    sbOnColorChange(id, target, color);
    updateColorTrigger(row, id, target, color);
    if (target === "fillColor") {
        // A fill turned on sets an adaptive text or icon color to Automatic. A fill that was on
        // when the popover showed it, edited letter by letter, leaves a saved color alone.
        if (popover.dataset.fillOff === "true" && isCompleteColor(color)) {
            clearAdaptiveInk(styleOf(id).decoration);
            popover.dataset.fillOff = "false";
        } else if (color === "") {
            popover.dataset.fillOff = "true";
        }
        const {iconColor, textColor} = styleOf(id).decoration;
        updateColorTrigger(row, id, "iconColor", iconColor);
        updateColorTrigger(row, id, "textColor", textColor);
    }
    updatePerRowPreview(row, id);
}

/** Draws a style's fill Soft or Solid. @param {HTMLElement} popover @param {boolean} soft */
function applyPopoverShade(popover, soft) {
    const {row, id, style, target} = colorPopoverTarget(popover);
    if (!style || style.decoration.fillSoft === soft) {
        return;
    }
    style.decoration.fillSoft = soft;
    if (style.decoration.fillColor !== "") {
        sbMarkDirty();
        updateColorTrigger(row, id, "fillColor", style.decoration.fillColor);
        updatePerRowPreview(row, id);
    }
    showColorTarget(popover, target);
    repositionColorPopover(popover);
}

/** @param {HTMLElement} popover */
function bindColorPopover(popover) {
    popover.addEventListener("click", (event) => {
        const element = event.target instanceof Element ? event.target : null;
        const swatch = element?.closest(".color-swatch, .color-choice");
        const shade = element?.closest("[data-fill-shade]");
        const tab = element?.closest("[data-pill-target]");
        if (tab instanceof HTMLElement) {
            showColorTarget(popover, String(tab.dataset.pillTarget || ""));
            repositionColorPopover(popover);
        } else if (shade instanceof HTMLElement) {
            applyPopoverShade(popover, shade.dataset.fillShade === "soft");
        } else if (swatch instanceof HTMLElement) {
            applyPopoverColor(popover, String(swatch.dataset.color || ""));
            popover.hidden = true;
        } else if (element?.closest('[data-action="reset-color"]')) {
            // A pill that gets a fill again is a new pill, which starts Soft.
            const {style, target} = colorPopoverTarget(popover);
            if (target === "fillColor") {
                style.decoration.fillSoft = true;
            }
            applyPopoverColor(popover, "");
            markSelectedColor(popover, "");
            /** @type {HTMLInputElement} */ (popover.querySelector(".color-hex-input")).value = "";
            popover.hidden = true;
        }
    });
    popover.querySelector(".color-hex-input")?.addEventListener("input", (event) => {
        // It accepts a bare palette name such as "red", a full token, or a hex value. On a filled
        // pill a name is its CSS color, and anything that is not a whole fixed color is Automatic.
        const {style, target} = colorPopoverTarget(popover);
        const ink = isInkTarget(style, target);
        const typed = normalizeColor(/** @type {HTMLInputElement} */ (event.target).value, !ink);
        const color = ink && (!isCompleteColor(typed) || isAdaptiveColor(typed)) ? "" : typed;
        applyPopoverColor(popover, color);
        markSelectedColor(popover, color);
    });
}

/** Shows the palette of one color. @param {HTMLElement} popover @param {string} target */
function showColorTarget(popover, target) {
    popover.dataset.activeTarget = target;
    const {id, style} = colorPopoverTarget(popover);
    const isPill = target === "fillColor" || target === "borderColor";
    if (isPill) {
        popover.dataset.lastPillTarget = id + " " + target;
    }
    const tabs = /** @type {HTMLElement} */ (popover.querySelector(".style-builder-pill-targets"));
    tabs.hidden = !isPill;
    tabs.querySelectorAll("[data-pill-target]").forEach((tab) => {
        const active = tab.getAttribute("data-pill-target") === target;
        tab.classList.toggle("is-active", active);
        tab.setAttribute("aria-selected", String(active));
    });
    const shades = /** @type {HTMLElement} */ (popover.querySelector(".style-builder-fill-shades"));
    shades.hidden = target !== "fillColor";
    if (target === "fillColor") {
        popover.dataset.fillOff = String(!isCompleteColor(style.decoration.fillColor));
    }
    shades.querySelectorAll("[data-fill-shade]").forEach((button) => {
        button.setAttribute("aria-pressed", String((button.getAttribute("data-fill-shade") === "soft") === style.decoration.fillSoft));
    });
    const color = style.decoration[target] || "";
    /** @type {HTMLElement} */ (popover.querySelector(".color-options")).innerHTML = sbRenderColorOptions(style, target);
    // A saved token keeps its full name on a filled pill, where its bare name is a CSS color.
    /** @type {HTMLInputElement} */ (popover.querySelector(".color-hex-input")).value = isInkTarget(style, target) ? color : colorLabel(color);
}

/** @param {string} id @param {HTMLElement} trigger @param {HTMLElement} row */
function toggleColorPopover(id, trigger, row) {
    // An icon color that waits for an icon is disabled through `aria-disabled`, which leaves its
    // press to this handler.
    if (trigger.getAttribute("aria-disabled") === "true") {
        return;
    }
    const container = /** @type {HTMLElement} */ (row.parentElement);
    const open = /** @type {HTMLElement|null} */ (container.querySelector(".style-builder-color-popover:not([hidden])"));
    const wasOpenHere = open !== null && row.contains(open);
    // Close every other popover on the page first, including one another picker opened.
    closeColorPopovers();
    if (wasOpenHere) {
        return;
    }
    const popover = colorPopoverFor(row);
    const target = String(trigger.dataset.colorTarget || "");
    const style = styleOf(id);
    const lastPill = popover.dataset.lastPillTarget?.startsWith(id + " ")
        ? popover.dataset.lastPillTarget.slice(id.length + 1)
        : (style.decoration.borderColor !== "" && style.decoration.fillColor === "" ? "borderColor" : "fillColor");
    showColorTarget(popover, target === "fillColor" ? lastPill : target);
    // The shared handler that repositions on a modal drag finds the trigger through this
    // selector, so it is stamped on every open.
    popover.dataset.colorTrigger = '.color-trigger[data-action="toggle-color-popover"]'
        + `[data-rule-id="${CSS.escape(id)}"][data-color-target="${CSS.escape(target)}"]`;
    openColorPopover(trigger, popover);
}

/** Redraws the When cell of a style whose panel's conditions changed. @param {string} id */
function refreshWhenButton(id) {
    const cell = styleRowElement(id)?.querySelector(".style-builder-when-cell");
    const style = styleOf(id);
    if (cell && style) {
        cell.innerHTML = whenButtonHtml(style, styleWhen.isOpen(id));
    }
}

/** @returns {Set<string>} the sources of the styles no connected source draws */
function styleBuilderCurrentSources() {
    const catalog = appState.styleBuilderCatalog;
    return new Set(appState.styleBuilderRules
        .filter((style) => style.columns.every((column) => !sourceIsAvailable(catalog, column.source)))
        .flatMap((style) => style.columns.map((column) => column.source)));
}

// The change handlers.

/** @param {string} id @param {(style: *) => void} mutation */
function updateStyle(id, mutation) {
    const style = styleOf(id);
    if (style) {
        mutation(style);
        sbMarkDirty();
    }
}

/** @param {string} ruleId @param {string} icon */
function sbOnIconChange(ruleId, icon) {
    const s = appState.styleBuilderRules.find(r => r.id === ruleId);
    if (!s) {
        return;
    }
    s.decoration.icon = icon.trim();
    if (s.decoration.icon === "") {
        s.decoration.iconOnly = false;
    }
    sbMarkDirty();
}

/** Sets a text or icon color that adapts to the theme to Automatic. @param {*} decoration */
function clearAdaptiveInk(decoration) {
    ["iconColor", "textColor"].filter((target) => isAdaptiveColor(decoration[target])).forEach((target) => {
        decoration[target] = "";
    });
}

/**
 * @param {string} ruleId
 * @param {string} target  "iconColor", "fillColor", "borderColor" or "textColor"
 * @param {string} color
 */
function sbOnColorChange(ruleId, target, color) {
    const s = appState.styleBuilderRules.find(r => r.id === ruleId);
    if (!s) {
        return;
    }
    color = color.trim();
    if (target === "iconColor") {
        s.decoration.iconColor = color;
    } else if (target === "borderColor") {
        s.decoration.borderColor = color;
    } else if (target === "fillColor") {
        s.decoration.fillColor = color;
    } else if (target === "textColor") {
        s.decoration.textColor = color;
    }
    sbMarkDirty();
}

/**
 * Updates one color trigger button's appearance without a full re-render.
 * @param {HTMLElement} row
 * @param {string} ruleId
 * @param {string} target  "iconColor", "fillColor", "borderColor" or "textColor"
 * @param {string} color
 */
function updateColorTrigger(row, ruleId, target, color) {
    if (target === "fillColor" || target === "borderColor") {
        updatePillTrigger(row, ruleId);
        return;
    }
    if (target === "iconColor") {
        const iconTrigger = /** @type {HTMLElement | null} */ (row.querySelector(".style-builder-icon-trigger"));
        if (color === "") {
            iconTrigger?.style.removeProperty("--style-deco-icon-color");
        } else {
            iconTrigger?.style.setProperty("--style-deco-icon-color", colorCssValue(color));
        }
    }
    const trigger = /** @type {HTMLElement | null} */ (row.querySelector(`.color-trigger[data-color-target="${target}"]`));
    if (!trigger) {
        return;
    }

    if (color === "") {
        // Removing the symbol wrapper returns the icon to muted.
        trigger.innerHTML = "";
        if (target === "iconColor") {
            // This mirrors sbRenderColorTrigger()'s uncolored style-color icon. A
            // different glyph here makes a reset icon-color trigger look unlike a freshly
            // rendered one.
            trigger.innerHTML = iconHtml("style-color");
        } else {
            trigger.innerHTML = '<span class="style-builder-text-icon">A</span>';
        }
    } else {
        const colorVal = sbInkCssValue(target, color, (styleOf(ruleId)?.decoration.fillColor || "") !== "");

        // A symbol span that is already there takes the new color.
        const existingSymbol = trigger.querySelector(".color-trigger-symbol");
        if (existingSymbol) {
            /** @type {HTMLElement} */ (existingSymbol).style.color = colorVal;
        } else {
            // The first color set wraps the existing icon in the symbol span. The icon's
            // own nodes move into it rather than being re-parsed from markup, which is also
            // what keeps the color out of a style attribute: it is set on the node.
            const symbol = document.createElement("span");
            symbol.className = "color-trigger-symbol";
            symbol.style.color = colorVal;
            symbol.replaceChildren(...trigger.childNodes);
            trigger.replaceChildren(symbol);
        }
    }

    trigger.dataset.tooltip = sbColorTriggerTitle(target, color, (styleOf(ruleId)?.decoration.fillColor || "") !== "");
    if (target === "iconColor") {
        syncIconColorTrigger(row, styleOf(ruleId));
    }
}

/** Updates the pill button after either of its colors changes. */
function updatePillTrigger(row, ruleId) {
    const style = appState.styleBuilderRules.find(rule => rule.id === ruleId);
    const trigger = /** @type {HTMLElement | null} */ (row.querySelector(".style-builder-pill-trigger"));
    const swatch = /** @type {HTMLElement | null} */ (trigger?.querySelector(".style-builder-pill-swatch"));
    if (!style || !trigger || !swatch) {
        return;
    }

    const {fillColor, fillSoft, borderColor} = style.decoration;
    if (fillColor === "") {
        swatch.style.removeProperty("--style-builder-pill-fill");
    } else {
        swatch.style.setProperty("--style-builder-pill-fill", fillCssValue(fillColor, fillSoft));
    }
    if (borderColor === "") {
        swatch.style.removeProperty("--style-builder-pill-border");
    } else {
        swatch.style.setProperty("--style-builder-pill-border", colorCssValue(borderColor));
    }
    swatch.classList.toggle("has-border", borderColor !== "");
    trigger.closest(".style-builder-deco-group")?.classList.toggle("is-filled", fillColor !== "");
    const title = sbPillTitle(style.decoration);
    trigger.dataset.tooltip = title;
    trigger.setAttribute("aria-label", title);
}

/** @param {string} ruleId */
function sbRemoveStyle(ruleId) {
    appState.styleBuilderRules = appState.styleBuilderRules.filter(r => r.id !== ruleId);
    if (appState.styleBuilderRules.length === 0) {
        appState.styleBuilderRules = [sbCreateEmptyStyle()];
    }
    sbMarkDirty();
    syncStyleRows();
}

/**
 * Flashes the style builder row with this rule id after it is inserted.
 * @param {string} ruleId
 */
function flashStyleBuilderRowById(ruleId) {
    const row = document.querySelector(`.style-builder-row[data-rule-id="${CSS.escape(ruleId)}"]`);
    if (row instanceof HTMLElement) {
        flashBuilderRow(row);
    }
}

/** @param {string} ruleId */
function sbAddStyleAfter(ruleId) {
    const idx = appState.styleBuilderRules.findIndex(r => r.id === ruleId);
    const newStyle = sbCreateEmptyStyle();
    if (idx >= 0) {
        appState.styleBuilderRules.splice(idx + 1, 0, newStyle);
    } else {
        appState.styleBuilderRules.push(newStyle);
    }
    sbMarkDirty();
    syncStyleRows();
    flashStyleBuilderRowById(newStyle.id);
}

/**
 * Duplicates an existing style rule and inserts the copy after it.
 * @param {string} ruleId
 */
function sbDuplicateStyle(ruleId) {
    const idx = appState.styleBuilderRules.findIndex(r => r.id === ruleId);
    if (idx === -1) {
        return;
    }
    const sourceStyle = appState.styleBuilderRules[idx];
    const clone = sbNormalizeStyle({
        columns: sourceStyle.columns,
        track: sourceStyle.track,
        operator: sourceStyle.operator,
        values: [...sourceStyle.values],
        when: filledWhen(sourceStyle).map((rule) => ({...rule, id: undefined})),
        enabled: sourceStyle.enabled,
        decoration: structuredClone(sourceStyle.decoration),
    });
    appState.styleBuilderRules.splice(idx + 1, 0, clone);
    sbMarkDirty();
    syncStyleRows();
    flashStyleBuilderRowById(clone.id);
}

/**
 * Updates one row's preview cell, leaving the rest of the row as it is.
 * @param {HTMLElement} row
 * @param {string} ruleId
 */
function updatePerRowPreview(row, ruleId) {
    const style = appState.styleBuilderRules.find(r => r.id === ruleId);
    if (!style) {
        return;
    }
    const previewCell = /** @type {HTMLElement | null} */ (row.querySelector(".style-builder-deco-preview"));
    if (!previewCell) {
        return;
    }

    previewCell.className = previewClass(style);
    previewCell.innerHTML = sbRenderStyleDecorationPreview(style);
}

// Preset management.
/**
 * Resolves which editable style preset to load. It picks the first active preset, falls back
 * to the first available one, and otherwise returns empty, which opens a new preset.
 *
 * @param {string} presetId
 * @returns {string}
 */
function resolveEditableStylePresetId(presetId) {
    const availableIds = shownPresetsFirst(appState.stylePresets)
        .map((preset) => String(preset?.id || ""))
        .filter((id) => id !== "");

    if (availableIds.length === 0) {
        return "";
    }

    const requestedId = String(presetId || "").trim();
    if (requestedId !== "" && availableIds.includes(requestedId)) {
        return requestedId;
    }

    // Pick the first active preset.
    for (const activeId of appState.activeStylePresetIds) {
        if (availableIds.includes(activeId)) {
            return activeId;
        }
    }

    // Fall back to the first available one.
    return availableIds[0];
}

/**
 * The open builder's place on the Escape stack. Escape does what Close does, so an unsaved
 * edit is asked about first.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let builderEscapeLayer = null;

/** @param {string} presetId */
async function openStyleBuilder(presetId) {
    const modal = document.getElementById("style-builder-modal");
    if (!modal) {
        return;
    }

    // Always reset to the default builder view.
    setBuilderView("style", "default");

    appState.styleBuilderDirty = false;

    if (modal.hidden) {
        builderEscapeLayer = pushLayer({element: modal, dismiss: () => void closeStyleBuilder(), returnFocus: focusedOpener()});
    }
    modal.hidden = false;
    document.body.classList.add("style-builder-open");
    if (!await prepareBuilderCatalog("style", loadConditionCatalog)) {
        return;
    }

    sbPopulatePresetCombo();

    // With no preset named, resolve to the first active or available one.
    const resolvedId = resolveEditableStylePresetId(presetId || "");

    sbLoadPresetIntoBuilder(resolvedId);
}

/** Fills the builder's preset combobox with the saved presets. */
function sbPopulatePresetCombo() {
    const sbCombo = getCombobox("style-builder-preset-combo");
    if (sbCombo) {
        const opts = presetOptions(appState.stylePresets);
        // The list keeps naming the preset the builder edits, or none for a draft.
        const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
        sbCombo.setOptions(opts, String(presetIdInput?.value || ""));
        syncBuilderPresetList("style");
    }
}

function openStyleBuilderFromSelect() {
    void openStyleBuilder(resolveEditableStylePresetId(""));
}

/** @param {string} presetId */
function sbLoadPresetIntoBuilder(presetId) {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    const preset = appState.stylePresets.find(p => String(p?.id) === presetId);
    styleWhen.reset();

    if (preset) {
        appState.styleBuilderRules = Array.isArray(preset.styles)
            ? preset.styles.map(sbNormalizeStyle)
            : [];
        _styleBuilderOriginalName = String(preset.name || "");
        if (nameInput) {
            nameInput.value = _styleBuilderOriginalName;
        }
        showBuilderDescription("style", presetDescription(preset));
        if (presetIdInput) {
            presetIdInput.value = String(preset.id || "");
        }
    } else {
        appState.styleBuilderRules = [sbCreateEmptyStyle()];
        _styleBuilderOriginalName = "";
        if (nameInput) {
            nameInput.value = "";
        }
        showBuilderDescription("style", "");
        if (presetIdInput) {
            presetIdInput.value = "";
        }
    }

    if (appState.styleBuilderRules.length === 0) {
        appState.styleBuilderRules = [sbCreateEmptyStyle()];
    }
    appState.styleBuilderDirty = false;

    // Bring the modal's preset combo into step. Loading a preset, or the empty builder of a
    // page with none, holds no draft the person started, so the list takes a choice once it
    // lists a preset.
    getCombobox("style-builder-preset-combo")?.setValue(presetId || "", true);
    holdBuilderDraft("style", false);

    syncBuilderDeleteButton("style", preset ? "edit" : "create");
    clearBuilderStatus("style");
    renderStyleBuilderRows();
    showPresetNotes("style", Array.isArray(preset?.notes) ? preset.notes.map(String) : []);
}

/** @returns {boolean} */
function sbNameIsDirty() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-name"));
    if (!nameInput) {
        return false;
    }
    return nameInput.value.trim() !== _styleBuilderOriginalName.trim();
}

/**
 * Whether the style builder holds an edit its last load or save does not. Close, the
 * preset picker, New Preset and Duplicate ask before discarding one.
 * @returns {boolean}
 */
function styleBuilderHasUnsavedEdit() {
    return appState.styleBuilderDirty || sbNameIsDirty() || builderDescriptionIsDirty("style");
}

/** @param {boolean} [force] */
async function closeStyleBuilder(force) {
    if (!force && styleBuilderHasUnsavedEdit()) {
        if (!await confirmDialog({
            title: "Discard changes?",
            message: "Closing discards your unsaved style preset changes.",
            variant: "warning",
            okLabel: "Discard",
        })) {
            return;
        }
    }
    builderEscapeLayer?.release();
    builderEscapeLayer = null;
    const modal = document.getElementById("style-builder-modal");
    if (modal) {
        modal.hidden = true;
    }
    closeColumnPicker();
    closeStyleDisplayPicker();
    destroyIconPicker();
    document.body.classList.remove("style-builder-open");
}

/** @param {string} value */
async function onStyleBuilderPresetSelectChange(value) {
    // Picking a different preset in the combobox must not discard unsaved edits without a
    // word.
    if (styleBuilderHasUnsavedEdit()) {
        const discard = await confirmDialog({
            title: "Discard changes?",
            message: "Switching presets discards your unsaved style preset changes.",
            variant: "warning",
            okLabel: "Discard",
        });
        if (!discard) {
            // Snap the combobox back to the preset the builder still holds.
            const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
            const sbCombo = getCombobox("style-builder-preset-combo");
            if (sbCombo && presetIdInput) {
                sbCombo.setValue(presetIdInput.value, true);
            }
            return;
        }
    }
    sbLoadPresetIntoBuilder(value);
}

function startNewStylePreset() {
    // Remember the selection, so Cancel restores it.
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    appState.styleBuilderPreCreatePresetId = presetIdInput?.value || null;

    styleWhen.reset();
    appState.styleBuilderRules = [sbCreateEmptyStyle()];
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-name"));
    _styleBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = "";
    }
    showBuilderDescription("style", "");
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    getCombobox("style-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("style", true);
    appState.styleBuilderDirty = false;
    syncBuilderDeleteButton("style", "create");
    clearBuilderStatus("style");
    renderStyleBuilderRows();
    if (nameInput) {
        nameInput.focus();
    }
}

/**
 * Loads portable style rules as a new draft.
 *
 * @param {string} name
 * @param {Array<*>} styles
 * @param {string[]} [notes] what an import left out
 * @param {string} [description] what the template or the file says the preset does
 */
function loadStylePresetDraft(name, styles, notes = [], description = "") {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    appState.styleBuilderPreCreatePresetId = presetIdInput?.value || null;
    styleWhen.reset();
    appState.styleBuilderRules = styles.map((style) => sbNormalizeStyle(style));
    if (appState.styleBuilderRules.length === 0) {
        appState.styleBuilderRules = [sbCreateEmptyStyle()];
    }

    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-name"));
    _styleBuilderOriginalName = "";
    if (nameInput) {
        nameInput.value = uniquePresetDraftName(name, appState.stylePresets);
    }
    showBuilderDescription("style", description, {saved: false});
    if (presetIdInput) {
        presetIdInput.value = "";
    }
    getCombobox("style-builder-preset-combo")?.setValue("", true);
    holdBuilderDraft("style", true);

    sbMarkDirty();
    syncBuilderDeleteButton("style", "create");
    setBuilderView("style", "default");
    renderStyleBuilderRows();
    showPresetNotes("style", notes);
}

/**
 * Cancels the new-preset mode and restores the preset selected before it.
 */
function cancelNewStylePreset() {
    // Releasing the draft is sbLoadPresetIntoBuilder()'s work, and every branch below either
    // routes through it or closes the modal.
    const prevId = appState.styleBuilderPreCreatePresetId;
    appState.styleBuilderPreCreatePresetId = null;

    if (prevId) {
        void openStyleBuilder(prevId);
        return;
    }
    const availableIds = shownPresetsFirst(appState.stylePresets)
        .map(p => String(/** @type {Record<string,unknown>} */ (p).id || ""))
        .filter(id => id !== "");
    if (availableIds.length > 0) {
        void openStyleBuilder(availableIds[0]);
        return;
    }
    void closeStyleBuilder();
}

/**
 * Commits text typed into a value field as a token before a save.
 *
 * A save can run while focus is still in the field, so without this a value typed and saved
 * straight away is lost.
 *
 * @returns {boolean} whether every text was committed
 */
function sbFlushPendingTokens() {
    const container = document.getElementById("style-builder-rows");
    // The panels' fields sit inside the rows, so they are committed first.
    return !container || (styleWhen.flush() && styleConditionValues.flushPendingText(container));
}

/**
 * Saves the style preset, with the Save button spinning for the whole round trip, which is
 * the server save, the preset list refresh and the table fetch.
 * @returns {Promise<void>}
 */
async function saveStylePreset() {
    return withBuilderSaveBusy("style", saveStylePresetNow);
}

async function saveStylePresetNow() {
    const nameInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-name"));
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    const name = nameInput ? nameInput.value.trim() : "";
    if (!name) {
        toast.warning("A preset name is required.");
        nameInput?.focus();
        return;
    }

    // Commit any uncommitted token-input text before it is serialized.
    if (!sbFlushPendingTokens()) {
        return;
    }

    const config = sbConfig();
    const payload = {
        name,
        config_json: JSON.stringify(config),
        preset_id: presetIdInput?.value || "",
        ...presetSourceFields("style"),
        ...descriptionFields("style"),
    };

    // The builder stays open through the save, so an edit made while it is in flight marks
    // the builder dirty again and is not reported as saved.
    const wasDirty = appState.styleBuilderDirty;
    appState.styleBuilderDirty = false;
    const result = await postForm("/ui/media/style-presets/save", payload);
    if (!result.ok) {
        appState.styleBuilderDirty = appState.styleBuilderDirty || wasDirty;
        toast.error(extractErrorMessage(result, "Failed to save style preset."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    markBuilderDescriptionSaved("style", payload.description ?? "");
    if (Array.isArray(data.presets)) {
        appState.stylePresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }

    const savedId = String(data.saved_preset_id || presetIdInput?.value || "");
    // The saved preset is not selected on top of "All Styles". Where the filter already shows
    // everything, saving a preset does not narrow it to that one preset.
    const isShowingAllStyles = appState.activeStylePresetIds.includes("__all__");
    if (savedId && !isShowingAllStyles && !appState.activeStylePresetIds.includes(savedId)) {
        appState.activeStylePresetIds.push(savedId);
    }
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-preset-ids"));
    if (hiddenInput) {
        hiddenInput.value = appState.activeStylePresetIds.join(",");
    }

    // The bootstrap is brought into step after the active ids are updated, so parseBootstrap()
    // reads the right value on the next htmx table swap.
    syncStylePresetsBootstrap(data);

    sbAdoptSavedPreset(savedId, name);
    renderStylePresetSelect();
    fetchTable({nocache: true});
}

/**
 * Makes the preset just saved the one the open builder edits, and says it was saved.
 *
 * The builder stays open after a save. A new preset takes its id here, so the next save
 * updates it rather than creating a second one, and the draft's controls become a saved
 * preset's. The rows are not redrawn, so focus and scroll stay where they were.
 *
 * @param {string} savedId
 * @param {string} name the name the save sent
 */
function sbAdoptSavedPreset(savedId, name) {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    _styleBuilderOriginalName = name;
    if (presetIdInput) {
        presetIdInput.value = savedId;
    }
    appState.styleBuilderPreCreatePresetId = null;

    holdBuilderDraft("style", false);
    sbPopulatePresetCombo();
    getCombobox("style-builder-preset-combo")?.setValue(savedId, true);
    syncBuilderDeleteButton("style", "edit");
    if (!appState.styleBuilderDirty && !sbNameIsDirty() && !builderDescriptionIsDirty("style")) {
        showBuilderSaved("style");
    }
}

async function duplicateSelectedStylePreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    const presetId = presetIdInput?.value || "";
    if (!presetId) {
        toast.warning("Save the current preset before duplicating.");
        return;
    }

    const result = await postForm("/ui/media/style-presets/duplicate", {preset_id: presetId});
    if (!result.ok) {
        toast.error(extractErrorMessage(result, "Failed to duplicate."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    if (Array.isArray(data.presets)) {
        appState.stylePresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    if (data.saved_preset_id) {
        syncStylePresetsBootstrap(data);
        sbLoadPresetIntoBuilder(String(data.saved_preset_id));
    }
    renderStylePresetSelect();
}

async function deleteSelectedStylePreset() {
    const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
    const presetId = presetIdInput?.value || "";

    // Create mode has nothing to delete, so it cancels.
    if (!presetId) {
        cancelNewStylePreset();
        return;
    }

    const preset = appState.stylePresets.find(p => String(p.id) === presetId);
    if (!await confirmDialog({
        title: "Delete Preset",
        message: `Delete style preset "${preset?.name || presetId}"?`,
        variant: "danger",
        okLabel: "Delete",
        detail: "A table that uses it loses this preset's styles. This cannot be undone.",
    })) {
        return;
    }

    const result = await postForm("/ui/media/style-presets/delete", {preset_id: presetId});
    if (!result.ok) {
        toast.error(extractErrorMessage(result, "Failed to delete."));
        return;
    }

    const data = /** @type {Record<string, unknown>} */ (result.data || {});
    if (Array.isArray(data.presets)) {
        appState.stylePresets = /** @type {Record<string, unknown>[]} */ (data.presets);
    }
    // A deleted preset draws nothing, so the table stops naming it and is drawn again.
    const wasActive = appState.activeStylePresetIds.includes(presetId);
    if (wasActive) {
        appState.activeStylePresetIds = appState.activeStylePresetIds.filter((id) => id !== presetId);
        const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-preset-ids"));
        if (hiddenInput) {
            hiddenInput.value = appState.activeStylePresetIds.join(",");
        }
    }
    syncStylePresetsBootstrap(data);
    // Load the next available preset before the select is rendered.
    const nextId = String(data.saved_preset_id || (Array.isArray(data.presets) && data.presets.length > 0 ? (shownPresetsFirst(data.presets)[0]?.id ?? "") : ""));
    if (nextId) {
        sbLoadPresetIntoBuilder(nextId);
    } else {
        startNewStylePreset();
    }
    renderStylePresetSelect();
    if (wasActive || appState.activeStylePresetIds.includes("__all__")) {
        fetchTable({nocache: true});
    }
}

// The multi-select active presets.

function renderStylePresetSelect() {
    renderActiveStylePresetSelect();
    renderBuilderStylePresetSelect();
}

/** Fills the toolbar's multi-select of active style presets. */
function renderActiveStylePresetSelect() {
    const combo = getCombobox("style-preset-combo");
    if (!combo) {
        return;
    }

    const sorted = toolbarPresets(appState.stylePresets, appState.activeStylePresetIds);

    // Build the options: the "All Styles" and "None" sentinels, then the saved presets.
    /** @type {import("app/combobox").ComboboxOption[]} */
    const opts = [];
    opts.push({value: "__all__", label: "All Styles", optClass: "combobox-option--system"});
    opts.push({value: "__none__", label: "None"});

    sorted.forEach(function (p) {
        const id = String(p.id || "");
        if (!id) {
            return;
        }
        // The default badge.
        const gates = window.mediaUiBootstrap?.controlGates || {};
        const defaultStyleVal = gates["ui.default_style_presets"] || "";
        const isDefaultStyle = defaultStyleVal !== "last_used" && defaultStyleVal !== "__all__" && defaultStyleVal !== "__none__" && defaultStyleVal !== ""
            && defaultStyleVal.split(",").indexOf(id) !== -1;
        opts.push(withPresetDescription({
            value: id,
            label: String(p.name || id),
            badge: isDefaultStyle ? "Default" : isHiddenPreset(p) ? "Hidden" : undefined,
            ...(isHiddenPreset(p) ? {outsideAll: true} : {}),
        }, p, {toolbar: true}));
    });

    // Update the combobox without firing onChange again.
    const activeIds = appState.activeStylePresetIds.slice();
    if (JSON.stringify(combo.getValue()) !== JSON.stringify(activeIds)
        || JSON.stringify(combo.getOptions()) !== JSON.stringify(opts)) {
        combo.setOptions(opts, activeIds);
    }
}

/** Brings the builder's preset list into step, on a page with the toolbar or without it. */
function renderBuilderStylePresetSelect() {
    const sbCombo = getCombobox("style-builder-preset-combo");
    if (sbCombo) {
        const sbOpts = presetOptions(appState.stylePresets);
        // Keep the loaded preset id rather than blanking it.
        const sbPresetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-builder-preset-id"));
        const sbPresetId = String(sbPresetInput?.value || "");
        const sbValue = sbPresetId !== "" ? sbPresetId : "";
        if (sbCombo.getValue() !== sbValue || JSON.stringify(sbCombo.getOptions()) !== JSON.stringify(sbOpts)) {
            sbCombo.setOptions(sbOpts, sbValue);
        }
        syncBuilderPresetList("style");
    }
}

/** @param {string} presetId */
function toggleActiveStylePreset(presetId) {
    if (appState.activeStylePresetIds.includes(presetId)) {
        appState.activeStylePresetIds = appState.activeStylePresetIds.filter(id => id !== presetId);
    } else {
        appState.activeStylePresetIds.push(presetId);
    }
    // Persist it to the hidden form input.
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-preset-ids"));
    if (hiddenInput) {
        hiddenInput.value = appState.activeStylePresetIds.join(",");
    }
    // Bring the bootstrap into step, so parseBootstrap() reads the right active ids after an
    // htmx table swap.
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.activeStylePresetIds = appState.activeStylePresetIds.slice();
    }
    renderStylePresetSelect();
    fetchTable({nocache: true});
}

function clearActiveStylePresets() {
    appState.activeStylePresetIds = [];
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-preset-ids"));
    if (hiddenInput) {
        hiddenInput.value = "";
    }
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.activeStylePresetIds = [];
    }
    renderStylePresetSelect();
    fetchTable({nocache: true});
}

function toggleStylePresetPopover() {
    const combo = getCombobox("style-preset-combo");
    if (!combo) {
        return;
    }
    // Close the sibling comboboxes.
    ["column", "filter", "library"].forEach((t) => {
        const sibling = getCombobox(t + "-preset-combo");
        if (sibling) {
            sibling.close();
        }
    });
    combo.toggle();
}

function closeStylePresetPopover() {
    const combo = getCombobox("style-preset-combo");
    if (combo) {
        combo.close();
    }
}

/**
 * Initializes once, subscribing the style preset combobox so its multi-select value reaches
 * appState and is persisted.
 */
function initStylePresetCombo() {
    const combo = getCombobox("style-preset-combo");
    if (!combo) {
        return;
    }
    combo.subscribe(function (value) {
        const ids = /** @type {string[]} */ (Array.isArray(value) ? value : []);
        const prev = appState.activeStylePresetIds.slice();
        // Detect that nothing changed, which is what keeps renderStylePresetSelect() and
        // setOptions() from looping.
        if (ids.length === prev.length && ids.every(function (id) {
            return prev.includes(id);
        })) {
            return;
        }
        appState.activeStylePresetIds = ids.slice();
        // Persist it to the hidden form input.
        const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("style-preset-ids"));
        if (hiddenInput) {
            hiddenInput.value = ids.join(",");
        }
        // Bring the bootstrap into step.
        if (window.mediaUiBootstrap) {
            window.mediaUiBootstrap.activeStylePresetIds = ids.slice();
        }
        fetchTable({nocache: true});
    });
}

// Export and import.

/** Switches to the export view and fetches the file of the styles the builder holds, saved or not. */
async function openStyleExport() {
    setBuilderView("style", "export");
    await loadBuilderExport("style", () => postForm("/ui/media/style-presets/export", styleExportFields()));
}

/**
 * What Export and Share… post of the styles the builder holds, which need not be saved.
 * @returns {Record<string, string>}
 */
function styleExportFields() {
    const name = (/** @type {HTMLInputElement} */ (document.getElementById("style-builder-name"))).value;
    return {name, config_json: JSON.stringify(sbConfig()), ...descriptionFields("style"), ...exportSourceFields("style")};
}

function openStyleImport() {
    setBuilderView("style", "import");
    resetBuilderImportFile("style");
    resetImportView("style");
}

/** Review…: opens the preset file or the linked preset of the import view in the review. */
async function importStylePreset() {
    await reviewImportedPreset("style");
}

// Keeping the bootstrap in step.

/** @param {*} data */
function syncStylePresetsBootstrap(data) {
    // parseBootstrap() in bootstrap.js overwrites appState from mediaUiBootstrap on every
    // htmx table swap, so the active preset ids are written back into mediaUiBootstrap after
    // every mutation and before fetchTable() runs. saveStylePreset() and
    // toggleActiveStylePreset() are the callers, each after it has updated
    // activeStylePresetIds.
    //
    // Another multi-select preset follows the same three steps: mutate appState, write the
    // ids into window.mediaUiBootstrap, then call fetchTable().
    if (!window.mediaUiBootstrap || !data) {
        return;
    }
    if (Array.isArray(data.presets)) {
        window.mediaUiBootstrap.stylePresets = data.presets;
    }
    // Keep the active ids in step, so parseBootstrap() after an htmx table swap does not
    // overwrite the browser's state with a stale value.
    window.mediaUiBootstrap.activeStylePresetIds = appState.activeStylePresetIds.slice();
}

/**
 * The column header row above a template preview, matching the builder's own headers.
 *
 * @returns {string}
 */
function styleBuilderHeaderHtml() {
    return '<div class="style-builder-col-headers shared-builder-col-headers">'
        + '<span class="sbh-ctl"></span>'
        + '<span class="sbh-columns">Columns</span>'
        + '<span class="sbh-track">Track</span>'
        + '<span class="sbh-operator">Operator</span>'
        + '<span class="sbh-value">Value</span>'
        + '<span class="sbh-when">When</span>'
        + '<span class="sbh-style">Style</span>'
        + '<span class="sbh-preview"></span>'
        + '<span class="sbh-actions"></span>'
        + "</div>";
}

export {
    syncStylePresetsBootstrap,
    styleBuilderHasUnsavedEdit,
    closeStyleBuilder,
    closeStylePresetPopover,
    deleteSelectedStylePreset,
    duplicateSelectedStylePreset,
    importStylePreset,
    loadStylePresetDraft,
    initStylePresetCombo,
    onStyleBuilderPresetSelectChange,
    openStyleBuilder,
    openStyleBuilderFromSelect,
    renderStyleBuilderRows,
    renderStylePresetSelect,
    sbRenderStyleDecorationPreview,
    sbLoadPresetIntoBuilder,
    styleExportFields,
    resolveEditableStylePresetId,
    saveStylePreset,
    sbNormalizeStyle,
    startNewStylePreset,
    toggleActiveStylePreset,
    clearActiveStylePresets,
    openStyleExport,
    openStyleImport,
    toggleStylePresetPopover,
    updateColorTrigger,
    styleBuilderHeaderHtml,
};
