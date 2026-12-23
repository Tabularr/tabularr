/**
 * Reusable styled combobox that replaces a native `<select>` with a dropdown matching the
 * look of the width combobox in the Column Preset Builder.
 *
 * `createComboBox(config)` builds one inside a container and returns its API.
 * `getCombobox(registryId)` and `getComboboxFromElement(el)` find an existing instance, and
 * `upsertComboboxOption` and `initComboboxAuto` maintain and auto-build them.
 *
 * The modes are pure select, which is the default, free text through `allowFreeText`, and
 * multi-select through `multiSelect`, which toggles items and keeps the menu open. A
 * checkmark, separators between groups, a footer button or a footer toggle, an icon and
 * title prefix in the trigger, nested options through an option's `children`, and a search
 * box over a long list through `searchable` are configured on the same config object. Type-to-select, the arrow, Enter and Escape keys, and viewport-aware
 * positioning that opens upward when space is tight come with every instance.
 *
 * `searchAbove` gives a searchable list its search box only while it holds more options than
 * that, for a list whose length is the user's, such as their presets.
 *
 * `setMark()` puts a badge after the value and `is-active` on the wrapper, for a state of the
 * value that no option names, such as a preset with unsaved changes.
 *
 * `registryId` enables `getCombobox()` and ids the text input `<registryId>-input`, which is
 * what a `<label for>` has to point at, because the container `<div>` is not a labelable
 * element. `ariaLabel` names the text input where no `<label>` can, which an icon-only menu
 * with an empty placeholder needs, or a screen reader announces an unnamed field. An icon
 * menu's tooltip leads with the same name.
 * `name` gives the instance a hidden `<input>` for form submission.
 * `setValue(value, true)` updates that hidden input without firing an event, and
 * `subscribe()` reports a committed change.
 *
 * `neutralValue` names the value that leaves a list whole, such as `__all__`. Any other
 * value puts `is-active` on the wrapper, which `combobox--flat` draws as the highlight, and
 * `data-combo-narrowing` on the container, which the container's siblings can read.
 *
 * An option's `description` is a second line under its label, and a preset's, which
 * `presetDescription` marks, follows the preset descriptions setting through
 * `app/preset-description`, which may make it the option's hover text instead. Its `group` names the run of
 * options it belongs to: a heading opens each group, and a separator closes one before an
 * option with no group, as the built-in task presets above the saved ones. `outsideAll` marks
 * an option `allValue` does not stand for, so a selection that holds one is never consolidated.
 * An option's `hint` says the same choice another way, such as `@video` beside the Video
 * extension group, in faded text at the end of the row. A screen reader reads it after the
 * label, and the search box and a typed filter match it as they match the label. An option's
 * `keywords` are words the search box matches too and nobody sees, such as a task's search terms.
 *
 * An `aria-describedby` or an `autofocus` on the container moves to the text input, which a
 * screen reader and the keyboard reach. `form` names the form the hidden input belongs to,
 * for a list that stands outside its form, as a `<select form>` does.
 *
 * Each time its menu opens from closed, the combobox fires a bubbling `combobox-open` on the
 * container, so a page whose options carry counts can read them again while the menu is open,
 * because they may have changed since the menu was drawn.
 *
 * `changeEvent` fires a bubbling `change` on the container when a pick changes the value of a
 * combobox with no `name`, so a `data-action-change` on the container answers it as it answered
 * the `<select>` the combobox stands in for. A combobox with a `name` needs none, because its
 * hidden input's own `change` bubbles through the container.
 *
 * `defaultValues` names the default of the setting a Settings dropdown stands for, as SettingsRegistry
 * holds it, and each option it names shows a Default badge in place of its own, because an option
 * shows one badge. It also marks the dropdown as a setting's, whose described options draw their
 * badge on the line of their name, so the description keeps the menu's whole width.
 *
 * `openAt` names the option a list with no value opens at, such as the episode a file is on now in
 * Reorder Files. The menu opens scrolled so that option stands near its middle, and the first press
 * of an arrow key lands on it. Until then no option is highlighted and Enter does nothing, because
 * the option is only the place to start from and nobody chose it. A search highlights its first
 * match as always, and clearing the search goes back to that option.
 *
 * `emptyMessageHtml` is what the menu says while the list holds no options at all, such as
 * where to add the first one, because an empty strip reads as a list that failed to load. The
 * caller escapes it and may mark a name in it. A filter that matches nothing says No matches.
 *
 * `clippedTooltip` shows the value whole in the app's own tooltip while the field cuts it, in place
 * of the native title every other field has, as the Audio menu below a video does. An option whose
 * label is itself short of the whole text gives that text as its `title`, which the field shows then.
 */

import {badgeClass, badgeHtml} from "app/badge";
import {escapeHtml, nameHtml} from "app/core";
import {logoHtml} from "app/logo";
import {openMenu} from "app/menu-controller";
import {presetDescriptionShown} from "app/preset-description";
import {iconClasses} from "app/icons";
import {fixedContainingBlockRect, opensTowardStart} from "app/popover-anchor";
import {setValueTitle, valueTitleHtml} from "app/value-title";
import {bindRestingComboboxes, restingComboboxHtml, setRestingValue} from "app/resting-combobox";

/**
 * Chooses the direction and height within the visible space beside a combobox.
 *
 * @param {number} contentHeight the height the open list's content needs
 * @param {number} cssHeight the most its stylesheet lets it be
 * @param {number} top @param {number} bottom the field's edges in the viewport
 * @param {number} viewportHeight
 * @param {number} [headerBottom] the bottom of the fixed or sticky surfaces above the field
 * @returns {{up: boolean, height: number}}
 */
export function comboboxPlacement(contentHeight, cssHeight, top, bottom, viewportHeight, headerBottom = 0) {
    const height = Math.min(contentHeight, cssHeight);
    const below = Math.max(0, viewportHeight - bottom - 8);
    const above = Math.max(0, top - headerBottom - 8);
    const up = below < height && above > below;
    // A menu squeezed by the viewport keeps room for three options.
    return {up, height: Math.min(height, Math.max(96, up ? above : below))};
}

/**
 * Measures fixed and sticky surfaces above the trigger in its viewport column.
 *
 * @param {HTMLElement} wrapper
 * @returns {number}
 */
function headerBoundary(wrapper) {
    const rect = wrapper.getBoundingClientRect();
    const x = Math.max(0, Math.min(window.innerWidth - 1, rect.left + rect.width / 2));
    const candidates = new Set();
    for (let y = 0; y < rect.top; y += 8) {
        for (const element of document.elementsFromPoint(x, y)) {
            candidates.add(element);
        }
    }
    let bottom = 0;
    for (const element of candidates) {
        if (element.contains(wrapper) || wrapper.contains(element)) {
            continue;
        }
        const position = getComputedStyle(element).position;
        if (position !== "fixed" && position !== "sticky") {
            continue;
        }
        const box = element.getBoundingClientRect();
        if (box.bottom <= rect.top && box.bottom > bottom) {
            bottom = box.bottom;
        }
    }
    return bottom;
}

/**
 * @typedef {{logo: string, title?: string}} ComboboxImageIcon a logo by its key in app/logo, which an option draws in place of an icon class
 *
 * @typedef {{value: string, label: string, optClass?: string, badge?: string, badgeTone?: import("app/badge").BadgeToneName, mark?: string, hint?: string, keywords?: string, separator?: boolean, disabled?: boolean, icon?: string | ComboboxImageIcon, iconTitle?: string, title?: string, description?: string, presetDescription?: "toolbar" | "builder" | "menu", group?: string, outsideAll?: boolean, children?: ComboboxOption[]}} ComboboxOption
 *
 * @typedef {{
 *   container: HTMLElement,
 *   options: ComboboxOption[],
 *   selectedValue: string | string[],
 *   placeholder?: string,
 *   ariaLabel?: string,
 *   onChange?: ((value: string) => void) | null,
 *   allowFreeText?: boolean,
 *   className?: string,
 *   name?: string,
 *   disabled?: boolean,
 *   registryId?: string,
 *   multiSelect?: boolean,
 *   checkmark?: boolean,
 *   closeOnSelect?: boolean,
 *   separators?: string[],
 *   footerButton?: {label: string, icon?: string, action?: string, href?: string} | null,
 *   footerToggle?: {label: string, checked: boolean, action: string, title?: string} | null,
 *   icon?: string,
 *   title?: string,
 *   clearValue?: string,
 *   allValue?: string,
 *   neutralValue?: string,
 *   buttonLabel?: {primary: string, secondary: string, tooltip?: string} | null,
 *   searchable?: boolean,
 *   searchAbove?: number,
 *   searchPlaceholder?: string,
 *   emptyMessageHtml?: string,
 *   defaultValues?: string[] | null,
 *   note?: ComboboxNote | null,
 *   changeEvent?: boolean,
 *   form?: string,
 *   openAt?: string,
 *   clippedTooltip?: boolean,
 * }} ComboboxConfig
 *
 * A note ends the list after a line, a sentence about the options rather than one of them, in the
 * tone of a menu note: muted with the info icon, or with the warning icon where the options cannot
 * do what a person may look for in them, such as an order list in which no order has every file at its own number.
 * @typedef {{text: string, tone?: "info" | "warning"}} ComboboxNote
 *
 * @typedef {{
 *   getValue: () => string | string[],
 *   setValue: (value: string | string[], silent?: boolean) => void,
 *   getOptions: () => ComboboxOption[],
 *   getSeparators: () => string[],
 *   setOptions: (options: ComboboxOption[], newSelectedValue?: string | string[]) => void,
 *   setButtonLabel: (label: {primary: string, secondary: string, tooltip?: string} | null) => void,
 *   setMark: (mark: {label: string, title?: string} | null) => void,
 *   setDisabled: (disabled: boolean) => void,
 *   destroy: () => void,
 *   focus: () => void,
 *   subscribe: (fn: (value: string) => void) => (() => void),
 *   getElement: () => HTMLElement,
 *   open: () => void,
 *   close: () => void,
 *   toggle: () => void,
 *   setFooterToggle: (checked: boolean) => void,
 * }} ComboboxApi
 */

// Instance registry.

/** @type {Map<string, ComboboxApi>} */
const _registryById = new Map();

/** @type {WeakMap<HTMLElement, ComboboxApi>} */
const _registryByElement = new WeakMap();

/**
 * The note that ends a list, with the icon of its tone before its sentence. It is no option, so a
 * screen reader reads it as text of the list and the keyboard passes it by.
 *
 * @param {ComboboxNote} note
 * @returns {string}
 */
export function noteHtml(note) {
    const warning = note.tone === "warning";
    return `<div class="menu-note${warning ? " menu-note--warning" : ""}" role="note" data-combobox-note>`
        + `<i class="${iconClasses(warning ? "status-warning" : "status-info")}" aria-hidden="true"></i>`
        + `<span>${escapeHtml(note.text)}</span></div>`;
}

/**
 * Looks up a combobox instance by its registry id.
 * @param {string} id
 * @returns {ComboboxApi | null}
 */
export function getCombobox(id) {
    return _registryById.get(id) ?? null;
}

/**
 * Walks up the DOM tree from an element to find its owning combobox instance.
 * @param {Element | null} el
 * @returns {ComboboxApi | null}
 */
export function getComboboxFromElement(el) {
    let node = el;
    while (node) {
        const api = _registryByElement.get(/** @type {HTMLElement} */ (node));
        if (api) {
            return api;
        }
        node = node.parentElement;
    }
    return null;
}

// Swap guard: only the swap that replaces a menu may close it.
//
// An HTMX lifecycle event bubbles, so a `htmx:beforeSwap` from any live region reaches
// document.body. Hiding every open `.combobox-menu` in answer turns an unrelated island
// refresh into a dropdown dismissal: during a library scan the sidebar task widget refetches
// itself every few seconds, so a menu inside an open modal cannot stay open long enough to
// click an option. The swap target is the authority on what is being replaced, so a combobox
// outside it is left alone. The rule lives here once, so a page that adds a live region
// cannot break it again. The contract test is
// tests/js/combobox-close-ownership-contract.test.js.
//
// Closing goes through the instance's own close() rather than `menu.hidden = true`. Hiding
// the element behind the instance's back leaves it believing it is open, holding `is-open`,
// `aria-expanded="true"` and its resize and scroll listeners, so the next click toggles it
// closed and the menu takes two clicks to come back.

/**
 * Currently-open comboboxes. An entry is added when a menu opens and dropped
 * when it closes or is destroyed, so this holds a handful of elements at most.
 * @type {Set<{wrapper: HTMLElement, close: () => void}>}
 */
const _openComboboxes = new Set();

let _swapGuardInstalled = false;

/** @param {Event} event */
function onHtmxBeforeSwap(event) {
    const target = event.target;
    if (!(target instanceof Element)) {
        return;
    }
    // app/live-morph has already patched a region it marks, so a combobox still in the
    // document survived the swap and keeps its menu open.
    const patched = /** @type {{liveMorphed?: boolean}} */ (/** @type {CustomEvent} */ (event).detail || {}).liveMorphed === true;
    for (const entry of Array.from(_openComboboxes)) {
        if (!entry.wrapper.isConnected) {
            // A patch that removed a combobox closes its menu. A wrapper torn out any
            // other way without a close() is out of reach of any later swap, so drop it.
            if (patched) {
                entry.close();
            }
            _openComboboxes.delete(entry);
            continue;
        }
        if (!patched && target.contains(entry.wrapper)) {
            entry.close();
        }
    }
}

/** Installs the one global swap guard, on the first combobox this page builds. */
function installSwapGuard() {
    if (_swapGuardInstalled || typeof document === "undefined" || !document.body) {
        return;
    }
    _swapGuardInstalled = true;
    document.body.addEventListener("htmx:beforeSwap", onHtmxBeforeSwap);
}

// Type-to-select buffer, shared across every combobox instance, so rapid keystrokes
// accumulate into a search string the way a native <select> does.

/** @type {string} */
let _typeAheadBuffer = "";
/** @type {ReturnType<typeof setTimeout> | null} */
let _typeAheadTimer = null;
const TYPE_AHEAD_TIMEOUT_MS = 600;

/**
 * Starts the type-ahead timeout, restarting one that is already running.
 */
function scheduleTypeAheadReset() {
    if (_typeAheadTimer !== null) {
        clearTimeout(_typeAheadTimer);
    }
    _typeAheadTimer = setTimeout(() => {
        _typeAheadBuffer = "";
        _typeAheadTimer = null;
    }, TYPE_AHEAD_TIMEOUT_MS);
}

// Helpers.

/** @param {string | string[]} value */
function normalizeValue(value) {
    if (Array.isArray(value)) {
        return value.map((v) => String(v));
    }
    return String(value);
}

/**
 * Coerces a value into the array form multi-select mode keeps internally.
 *
 * A comma-joined string is the second representation of a multi-select value. The hidden
 * input carries it, so a caller holding a raw field value hands one back, which the settings
 * reset-to-defaults pass does. `normalizeValue` leaves such a string alone, which lands a
 * string where a later `currentValue.join(",")` expects a list and the instance throws on
 * the next commit. Splitting here accepts both representations at the boundary and keeps the
 * array form inside.
 *
 * @param {string | string[]} value
 * @returns {string[]}
 */
function multiValueOf(value) {
    if (Array.isArray(value)) {
        return value.map((v) => String(v));
    }
    const raw = String(value);
    return raw === "" ? [] : raw.split(",").filter((v) => v !== "");
}

/** @param {string | string[]} a @param {string | string[]} b */
function valuesEqual(a, b) {
    if (Array.isArray(a) && Array.isArray(b)) {
        if (a.length !== b.length) {
            return false;
        }
        for (let i = 0; i < a.length; i++) {
            if (a[i] !== b[i]) {
                return false;
            }
        }
        return true;
    }
    return String(a) === String(b);
}

/**
 * Reexported from app/popover-anchor, which owns the fixed-containing-block math every
 * popover that escapes a scrolling ancestor shares.
 *
 * It stays here so an `import {fixedContainingBlockRect} from "app/combobox"` resolves.
 */
export {fixedContainingBlockRect};

// The width of a content-sized combo box.
//
// A closed content-sized box in a form or a dialog, such as Set Episode Order's Media Server, is as
// wide as its longest option, plus the arrow's cell and the clear gap before it, as a native list
// is. So no option's text reaches the arrow, and none is cut with an ellipsis while the row has
// room, and the box keeps its width while the person picks another option. The script measures
// every option's text in the field's own font and writes the width on the input. A box that cannot
// grow is capped by its row, where the input gives way and cuts a long value before the gutter.
//
// A toolbar's box, such as the media toolbar's Styles or Columns, is as wide as the name it shows
// instead, plus the same gap and arrow, and takes the new name's width when another is picked,
// because boxes in a row each show one chosen name and a box as wide as its longest option left a
// wide blank after a short one. Its CSS marks it with `--combobox-sized-to-value: 1`. Its open list
// is still as wide as its longest option, because the list sizes itself to its options.
//
// Which comboboxes are content sized stays declared in CSS. The rule that sets
// `field-sizing: content` sets `--combobox-content-sized: 1` beside it, and this reads that
// marker rather than a variant's class name. `field-sizing` sizes the field to the value it shows
// until the script has measured, and on a browser without it, such as the Firefox 140 ESR that
// Debian 13 ships, an input with no width of its own would otherwise fall back to the
// 20-character default of its `size` attribute. A box whose CSS does not carry the marker, such
// as a settings field that is as wide as its column, is never given a width here.

/**
 * Offscreen ruler shared by every instance, one node per document rather than one per
 * combobox. Only the fallback path reaches it.
 * @type {HTMLSpanElement | null}
 */
let _textRuler = null;

/**
 * Returns a computed length as a number of px, or 0 for anything that is not one.
 *
 * A computed border width or padding is usually px, but a keyword such as `medium` and a
 * percentage that resolves only against a real layout both reach this as a non-number.
 * Dropping that one term costs a few px of the field's own chrome, where letting NaN through
 * would poison the sum and discard the whole measured width.
 *
 * @param {string} value
 * @returns {number}
 */
function pxOrZero(value) {
    const n = parseFloat(value);
    return Number.isFinite(n) ? n : 0;
}

/**
 * Returns the width `text` occupies in the font the given computed style describes.
 *
 * Text of several lines measures as wide as its widest line, so every option of a list is
 * measured in one layout.
 *
 * @param {string} text
 * @param {CSSStyleDeclaration} cs computed style of the input being sized
 * @returns {number} px
 */
function measureTextWidth(text, cs) {
    if (!_textRuler) {
        _textRuler = document.createElement("span");
        _textRuler.setAttribute("aria-hidden", "true");
        // `pre` is required, because the default `normal` collapses a leading and a
        // trailing space, so a value carrying them measures short and is ellipsized at a
        // width meant to fit it, and because it breaks a line at each newline.
        _textRuler.style.cssText = "position:absolute;top:0;left:-9999px;"
            + "visibility:hidden;white-space:pre;pointer-events:none;";
        document.body.appendChild(_textRuler);
    }
    // Every property that changes an advance width is copied from the real input, because
    // the ruler is not a descendant of it and inherits none of them.
    _textRuler.style.fontStyle = cs.fontStyle;
    _textRuler.style.fontWeight = cs.fontWeight;
    _textRuler.style.fontSize = cs.fontSize;
    _textRuler.style.fontFamily = cs.fontFamily;
    _textRuler.style.letterSpacing = cs.letterSpacing;
    _textRuler.style.wordSpacing = cs.wordSpacing;
    _textRuler.style.textTransform = cs.textTransform;
    _textRuler.textContent = text;
    return _textRuler.getBoundingClientRect().width;
}

// Factory.

/**
 * Creates a styled combobox inside the given container.
 *
 * @param {ComboboxConfig} config
 * @returns {ComboboxApi}
 */
export function createComboBox(config) {
    const {
        container,
        options,
        selectedValue,
        placeholder = "",
        ariaLabel = "",
        onChange = null,
        allowFreeText = false,
        className = "",
        name = "",
        disabled = false,
        registryId = undefined,
        multiSelect = false,
        checkmark = false,
        closeOnSelect = undefined,
        separators = [],
        footerButton = null,
        footerToggle = null,
        icon = "",
        title = "",
        clearValue = "",
        allValue = "",
        neutralValue = "",
        buttonLabel = null,
        searchable = false,
        searchAbove = 0,
        searchPlaceholder = "Search",
        emptyMessageHtml = "",
        defaultValues = null,
        note = null,
        changeEvent = false,
        form = "",
        openAt = "",
        clippedTooltip = false,
    } = config;

    const isMulti = Boolean(multiSelect);
    // The values the setting's default names, or null for a dropdown that stands for no setting.
    const settingDefaults = Array.isArray(defaultValues) ? defaultValues.map(String) : null;
    const hasCheckmark = Boolean(checkmark) || isMulti;
    const separatorValues = Array.isArray(separators) ? separators.slice() : [];
    const sentinelClearValue = String(clearValue || "");
    // The "select everything" sentinel auto-consolidation upgrades to. A list carrying more
    // than one non-clear sentinel has to name it, because the fallback below takes the first
    // such separator, so a list ordered [last_used, __all__, __none__] consolidates a full
    // selection to "Last Used", which is a different setting.
    const sentinelAllValue = String(allValue || "");
    // By default a single select closes on select and a multi-select stays open, and
    // closeOnSelect overrides that.
    const closeOnSelectValue = closeOnSelect !== undefined ? Boolean(closeOnSelect) : !isMulti;

    // Live disabled flag. The `disabled` config value is the initial state alone, and every
    // runtime open and toggle guard reads this copy, which setDisabled() keeps in step with
    // the DOM. Reading the config value instead leaves a combobox created disabled unable to
    // open after setDisabled(false) re-enabled it, and the reverse.
    let disabledState = Boolean(disabled);
    let currentButtonLabel = buttonLabel;

    let currentValue = isMulti
        ? multiValueOf(selectedValue)
        : String(selectedValue);

    // --- Build DOM ---

    const wrapper = document.createElement("div");
    wrapper.className = "combobox" + (className ? " " + className : "");
    if (disabled) {
        wrapper.classList.add("combobox--disabled");
    }
    wrapper.setAttribute("data-combobox", "");
    if (isMulti) {
        wrapper.setAttribute("data-multiselect", "");
    }
    if (hasCheckmark) {
        wrapper.setAttribute("data-checkmark", "");
    }

    // The icon is appended after the input, so the stylesheets light it from the input's
    // hover and focus through `~`. Its CSS order draws it first.
    /** @type {HTMLElement | null} */
    let iconEl = null;
    if (icon) {
        iconEl = document.createElement("i");
        iconEl.className = "combobox-icon " + icon;
        iconEl.setAttribute("aria-hidden", "true");
        wrapper.classList.add("has-prefix");
    }

    if (title) {
        const titleEl = document.createElement("span");
        titleEl.className = "combobox-title";
        titleEl.textContent = title;
        wrapper.appendChild(titleEl);
        wrapper.classList.add("has-prefix");
    }

    const input = document.createElement("input");
    input.className = "combobox-input";
    // The markup carries the id on the container <div>, which is not a labelable element,
    // so a `<label for="<container-id>">` resolves to nothing and the label is decorative.
    // This input is the only labelable element here and owns the association as
    // `<label for="<id>-input">`.
    if (registryId) {
        input.id = registryId + "-input";
    }
    input.type = "text";
    // The text is often a name, such as a library's, and a field cannot hold isolate marks,
    // so it takes its direction from its own first letter.
    input.dir = "auto";
    input.setAttribute("autocomplete", "off");
    input.setAttribute("spellcheck", "false");
    input.setAttribute("aria-haspopup", "listbox");
    input.setAttribute("aria-expanded", "false");
    if (isMulti) {
        input.setAttribute("aria-multiselectable", "true");
    }
    if (!allowFreeText) {
        input.readOnly = true;
    }
    if (placeholder) {
        input.placeholder = placeholder;
    }
    if (ariaLabel) {
        input.setAttribute("aria-label", ariaLabel);
    }
    // The description a view gives the host belongs to the field a screen reader reaches, and
    // so does the host's `autofocus`, which htmx reads when the swap settles.
    const describedBy = container.getAttribute("aria-describedby");
    if (describedBy) {
        input.setAttribute("aria-describedby", describedBy);
        container.removeAttribute("aria-describedby");
    }
    if (container.hasAttribute("autofocus")) {
        input.autofocus = true;
        container.removeAttribute("autofocus");
    }
    if (disabled) {
        input.disabled = true;
    }

    const toggleBtn = document.createElement("button");
    toggleBtn.className = "combobox-toggle";
    toggleBtn.type = "button";
    toggleBtn.setAttribute("aria-label", "Show options");
    toggleBtn.innerHTML = '<i class="fa-solid fa-chevron-down"></i>';
    if (disabled) {
        toggleBtn.disabled = true;
    }

    const menu = document.createElement("div");
    menu.className = "menu combobox-menu";
    menu.setAttribute("popover", "manual");
    menu.setAttribute("role", "listbox");
    // An empty tooltip stops the menu inheriting the tooltip of the element that holds the
    // combobox, which app/tooltip would otherwise show over every option.
    menu.setAttribute("data-tooltip", "");
    menu.hidden = true;

    const hasFooter = Boolean(footerButton || footerToggle);
    const optionList = hasFooter || searchable ? document.createElement("div") : menu;
    if (hasFooter || searchable) {
        menu.classList.add("combobox-menu--with-footer");
        optionList.className = "menu-scroll combobox-menu__options";
        menu.appendChild(optionList);
    }

    // The search box sits above the options and takes the focus while the menu is open.
    // What it holds filters the options by label, and closing the menu clears it.
    /** @type {HTMLInputElement | null} */
    let searchInput = null;
    if (searchable) {
        searchInput = document.createElement("input");
        searchInput.type = "search";
        searchInput.className = "control combobox-search";
        searchInput.placeholder = searchPlaceholder;
        searchInput.setAttribute("aria-label", searchPlaceholder);
        searchInput.setAttribute("autocomplete", "off");
        searchInput.setAttribute("spellcheck", "false");
        // The search text is not a value, so its own change stays in the menu. A form that
        // saves on change then hears only the hidden input's, once per pick.
        searchInput.addEventListener("change", (event) => event.stopPropagation());
        menu.prepend(searchInput);
    }
    if (footerButton) {
        const fbIcon = footerButton.icon
            ? `<i class="${escapeHtml(footerButton.icon)}" aria-hidden="true"></i>`
            : "";
        const footerHtml = footerButton.href
            ? `<a class="menu-item combobox-menu__footer-btn" href="${escapeHtml(footerButton.href)}">${fbIcon}${escapeHtml(footerButton.label)}</a>`
            : `<button class="menu-item combobox-menu__footer-btn" type="button" data-action="${escapeHtml(footerButton.action || "")}">${fbIcon}${escapeHtml(footerButton.label)}</button>`;
        menu.insertAdjacentHTML("beforeend", '<div class="menu-sep" role="presentation" aria-hidden="true"></div>' + footerHtml);
    }
    // A footer toggle is a setting rather than a value, so it is a checkbox, as the table
    // options' settings are. It stays out of the option list, so it is never part of
    // getValue() or the hidden input. The browser flips the box on a click, and the menu
    // stays open because the click never reaches an option.
    if (footerToggle) {
        const titleAttr = footerToggle.title ? ` data-tooltip="${escapeHtml(footerToggle.title)}"` : "";
        menu.insertAdjacentHTML(
            "beforeend",
            '<div class="menu-sep" role="presentation" aria-hidden="true"></div>'
            + `<label class="menu-item combobox-menu__footer-toggle"${titleAttr}>`
            + `<input type="checkbox" data-action-change="${escapeHtml(footerToggle.action)}"${footerToggle.checked ? " checked" : ""}>`
            + `<span class="menu-item-label">${escapeHtml(footerToggle.label)}</span></label>`,
        );
    }
    const footerToggleInput = /** @type {HTMLInputElement | null} */ (menu.querySelector(".combobox-menu__footer-toggle > input"));

    /** @param {boolean} checked */
    function setFooterToggle(checked) {
        if (footerToggleInput) {
            footerToggleInput.checked = checked;
        }
    }

    // Nested-option flyout, reused for whichever parent option is expanded. It stays a DOM
    // child of the wrapper, so focusout containment and teardown keep working, and it is
    // positioned fixed to escape modal clipping.
    const submenu = document.createElement("div");
    submenu.className = "menu combobox-menu combobox-submenu";
    submenu.setAttribute("role", "listbox");
    submenu.setAttribute("data-tooltip", "");
    submenu.hidden = true;
    submenu.setAttribute("popover", "manual");

    const summary = document.createElement("span");
    summary.className = "combobox-summary";
    summary.hidden = true;
    summary.setAttribute("aria-hidden", "true");

    wrapper.appendChild(input);
    if (iconEl) {
        wrapper.appendChild(iconEl);
    }
    // The mark of a state no option names, which setMark() shows.
    const mark = document.createElement("span");
    mark.className = badgeClass({tone: "accent-highlight", small: true, extra: "combobox-mark"});
    mark.hidden = true;

    /** The width of the longest option's text, and the font it was measured in, which syncContentWidth() keeps. */
    let longestOption = {font: "", width: 0};

    wrapper.appendChild(summary);
    wrapper.appendChild(mark);
    wrapper.appendChild(toggleBtn);
    wrapper.appendChild(menu);
    wrapper.appendChild(submenu);

    // Hidden input for form submission
    /** @type {HTMLInputElement | null} */
    let hiddenInput = null;
    if (name) {
        hiddenInput = document.createElement("input");
        hiddenInput.type = "hidden";
        hiddenInput.name = name;
        if (form) {
            hiddenInput.setAttribute("form", form);
        }
        wrapper.appendChild(hiddenInput);
    }

    // --- State ---

    let isOpen = false;
    /** @type {ComboboxOption[]} */
    let currentOptions = options.slice();
    syncSearchBox();
    let highlightedIndex = -1;
    // The option the arrow keys start from while no option is highlighted, or -1, see `openAt`.
    let startIndex = -1;
    // The search box's text, lower-cased, or "" when nothing filters the options.
    let filterText = "";

    // --- Submenu (nested options) state ---
    // Value of the top-level parent whose flyout is open, or "" when none is.
    let openParentValue = "";
    // Highlighted child index within the open flyout.
    let submenuHighlightedIndex = -1;
    // Keyboard focus context, true when an arrow key or Enter acts on the flyout.
    let inSubmenu = false;

    // Membership token for the open-combobox set the swap guard walks.
    const openEntry = {wrapper, close: () => setOpen(false)};

    // The open menu's handle in the menu controller, which closes any other open menu when this
    // one opens. A press of Escape inside a keyboard-entered flyout backs out of the flyout and
    // leaves the menu open, and the next one closes the menu.
    /** @type {import("app/menu-controller").MenuHandle|null} */
    let menuHandle = null;
    function dismissOnEscape() {
        if (inSubmenu) {
            closeSubmenu();
            return;
        }
        updateInputDisplay();
        setOpen(false);
    }

    // Repositioning cleanup.
    /** @type {(() => void) | null} */
    let removePositionHandlers = null;
    /** @type {boolean} */
    let destroyed = false;

    /** @type {Array<(value: string) => void>} */
    const subscribers = [];

    // --- Internal helpers ---

    /** Shows the search box while the list is longer than `searchAbove`. */
    function syncSearchBox() {
        if (searchInput) {
            searchInput.hidden = currentOptions.length <= searchAbove;
        }
    }

    /** @returns {HTMLInputElement | null} the search box, while the list has one */
    function shownSearchBox() {
        return searchInput && !searchInput.hidden ? searchInput : null;
    }

    /** @param {string} value */
    function isSelected(value) {
        if (isMulti) {
            const vals = /** @type {string[]} */ (currentValue);
            // With the clear-value sentinel set and nothing selected, the sentinel reads as
            // selected.
            if (sentinelClearValue !== "" && vals.length === 0 && value === sentinelClearValue) {
                return true;
            }
            return vals.includes(value);
        }
        return currentValue === value;
    }

    /** @param {ComboboxOption} opt @returns {boolean} */
    function hasChildren(opt) {
        return Array.isArray(opt.children) && opt.children.length > 0;
    }

    /** @returns {ComboboxOption | undefined} Searches the top-level options and one level of children. */
    function findOption(/** @type {string} */ value) {
        for (const opt of currentOptions) {
            if (opt.value === value) {
                return opt;
            }
            if (hasChildren(opt)) {
                const child = (/** @type {ComboboxOption[]} */ (opt.children)).find((c) => c.value === value);
                if (child) {
                    return child;
                }
            }
        }
        return undefined;
    }

    /** Whether the search box leaves this option, or one of its children, in the menu. */
    function matchesFilter(/** @type {ComboboxOption} */ opt) {
        if (filterText === "") {
            return true;
        }
        const matches = (/** @type {ComboboxOption} */ o) => o.label.toLowerCase().includes(filterText)
            || (o.hint !== undefined && o.hint.toLowerCase().includes(filterText))
            || (o.keywords !== undefined && o.keywords.toLowerCase().includes(filterText));
        return matches(opt)
            || (hasChildren(opt) && (/** @type {ComboboxOption[]} */ (opt.children)).some(matches));
    }

    /** @returns {ComboboxOption | undefined} Matches a top-level option and never a child. */
    function findTopLevel(/** @type {string} */ value) {
        return currentOptions.find((opt) => opt.value === value);
    }

    /** @returns {ComboboxOption | null} Returns the parent option whose children include `value`. */
    function findParentOf(/** @type {string} */ value) {
        return currentOptions.find(
            (opt) => hasChildren(opt) && (/** @type {ComboboxOption[]} */ (opt.children)).some((c) => c.value === value),
        ) || null;
    }

    /** @returns {string} */
    function displayLabel() {
        if (isMulti) {
            const vals = /** @type {string[]} */ (currentValue);
            if (vals.length === 0) {
                // The clear-value sentinel's label is shown when one is set.
                if (sentinelClearValue !== "") {
                    const opt = findOption(sentinelClearValue);
                    return opt ? opt.label : "";
                }
                return "";
            }
            if (vals.length === 1) {
                const opt = findOption(vals[0]);
                return opt ? opt.label : vals[0];
            }
            return vals.length + " selected";
        }
        const opt = findOption(/** @type {string} */ (currentValue));
        return opt ? opt.label : "";
    }

    /**
     * Builds the HTML for one option button.
     *
     * The main menu and the nested flyout share it, so a leaf option renders the same at
     * either level.
     * @param {ComboboxOption} opt
     * @param {{highlighted: boolean}} state
     * @returns {string}
     */
    function optionButtonHtml(opt, state) {
        const isParent = hasChildren(opt);
        const sel = isSelected(opt.value) ? " is-selected" : "";
        const hl = state.highlighted ? " is-highlighted" : "";
        const optClass = opt.optClass ? " " + opt.optClass : "";
        // A parent is active, drawn with the accent rather than as selected, when the
        // committed value lives inside its flyout, so the current path stays visible.
        const parentActive = isParent && findParentOf(/** @type {string} */ (currentValue) || "") === opt
            ? " is-parent-active"
            : "";

        let checkHtml = "";
        if (hasCheckmark) {
            checkHtml = `<i class="${iconClasses("selected-check")} menu-item-check" aria-hidden="true"></i>`;
        }

        // The mark names a state of the moment, as setMark() does for the value, and the badge
        // says what the option is.
        const optionMarkHtml = opt.mark
            ? badgeHtml(opt.mark, {small: true, tone: "accent-highlight", extra: "combobox-option__badge"})
            : "";
        // A hint says the same choice another way, such as an extension group's @video token, in
        // faded text at the end of the row, and a screen reader reads it after the label. A long
        // hint gives way to the label and ends in an ellipsis, so its tooltip holds all of it.
        const optionHintHtml = opt.hint
            ? `<span class="menu-item-meta menu-item-meta--value"${valueTitleHtml(opt.hint)} data-option-hint>${escapeHtml(opt.hint)}</span>`
            : "";
        // The setting's default shows Default in place of the option's own badge, because an
        // option shows one badge.
        const isSettingDefault = settingDefaults !== null && settingDefaults.includes(opt.value);
        const optionBadgeHtml = isSettingDefault
            ? badgeHtml("Default", {small: true, extra: "combobox-option__badge"})
            : opt.badge
                ? badgeHtml(opt.badge, {small: true, tone: opt.badgeTone, extra: "combobox-option__badge"})
                : "";

        const iconHtml = typeof opt.icon === "string"
            ? `<i class="${escapeHtml(opt.icon)} menu-item-icon"${opt.iconTitle ? ` data-tooltip="${escapeHtml(opt.iconTitle)}"` : ""} aria-hidden="true"></i>`
            : opt.icon
                ? logoHtml(opt.icon.logo, {className: "menu-item-icon", title: opt.icon.title || opt.iconTitle || ""})
                : "";

        // The native title tooltip on the real <button>. The empty-field hints use it to
        // say why an option is dimmed.

        const arrowHtml = isParent
            ? '<i class="' + iconClasses("submenu-arrow") + ' menu-item-arrow" aria-hidden="true"></i>'
            : "";
        const parentAttrs = isParent
            ? ` data-parent="1" aria-haspopup="true" aria-expanded="${openParentValue === opt.value ? "true" : "false"}"`
            : "";
        const parentClass = isParent ? " combobox-option--parent" : "";
        // A preset's description follows the preset descriptions setting, and where the setting
        // hides it, it is the option's hover text, so a person can still read it.
        const descriptionShown = Boolean(opt.description) && presetDescriptionShown(opt.presetDescription);
        // An option has one tooltip, which says why it is dimmed and then the description the
        // setting hides.
        const optionTooltip = [opt.title, descriptionShown ? "" : opt.description].filter(Boolean).join("\n");
        const tooltipAttr = optionTooltip === "" ? "" : ` data-tooltip="${escapeHtml(optionTooltip)}"`;
        const described = descriptionShown ? " menu-item--described" : "";
        // The spaces between the parts draw nothing in these flex and block boxes, and a screen reader
        // that joins an option's text reads the name, the badge, and the description as separate words.
        const descriptionHtml = descriptionShown
            ? ` <span class="menu-item-description">${escapeHtml(String(opt.description))}</span>`
            : "";
        // A setting's described option draws its badge on its name's line, so the badge takes no
        // column the height of the option and the description keeps the menu's whole width.
        const badgeOnNameLine = descriptionShown && settingDefaults !== null && optionBadgeHtml !== "";
        const labelHtml = badgeOnNameLine
            ? `<span class="combobox-option__name-line">${nameHtml(opt.label)} ${optionBadgeHtml}</span>${descriptionHtml}`
            : `${nameHtml(opt.label)}${descriptionHtml}`;

        // An unavailable choice. `disabled` on the real <button> does the work, because a
        // disabled button dispatches no click, and the attribute and aria-disabled carry it
        // to CSS and to assistive technology. Keyboard navigation skips these separately,
        // because the attribute alone lets the highlight land on a row Enter then refuses
        // to commit.
        const isDisabled = Boolean(opt.disabled) && !isParent;
        const disabledAttrs = isDisabled ? ' disabled aria-disabled="true"' : "";

        return `<button class="menu-item combobox-option${parentClass}${described}${sel}${hl}${parentActive}${optClass}" type="button" data-value="${escapeHtml(opt.value)}"${tooltipAttr}${parentAttrs}${disabledAttrs} role="option"${sel ? ' aria-selected="true"' : ' aria-selected="false"'}>${checkHtml}${iconHtml}<span class="menu-item-label">${labelHtml}</span>${optionHintHtml && " "}${optionHintHtml}${optionMarkHtml && " "}${optionMarkHtml}${badgeOnNameLine || optionBadgeHtml === "" ? "" : " " + optionBadgeHtml}${arrowHtml}</button>`;
    }

    /**
     * Refreshes the open menu's HTML from currentOptions, highlightedIndex and currentValue.
     * A closed menu holds no current options, because most menus are never opened.
     */
    function renderMenu() {
        if (!isOpen) {
            return;
        }
        /** @type {string[]} */
        const parts = [];
        let group = "";
        for (let i = 0; i < currentOptions.length; i++) {
            const opt = currentOptions[i];
            if (!matchesFilter(opt)) {
                continue;
            }
            // Groups, like separators, divide the whole list, so a filtered list draws neither.
            const optGroup = opt.group || "";
            if (filterText === "" && optGroup !== group) {
                if (optGroup !== "") {
                    // A heading after other options, such as Hidden after the shown presets, has a line
                    // above it, so its group reads as a section of its own.
                    if (parts.length > 0 && !parts.at(-1)?.startsWith('<div class="menu-sep"')) {
                        parts.push('<div class="menu-sep" role="presentation" aria-hidden="true"></div>');
                    }
                    parts.push(`<div class="menu-heading" role="presentation">${escapeHtml(optGroup)}</div>`);
                } else if (!parts.at(-1)?.startsWith('<div class="menu-sep"')) {
                    parts.push('<div class="menu-sep" role="presentation" aria-hidden="true"></div>');
                }
            }
            group = optGroup;
            parts.push(optionButtonHtml(opt, {highlighted: !inSubmenu && i === highlightedIndex}));

            // A separator divides the whole list, so a filtered list draws none.
            if (filterText === "" && (opt.separator || separatorValues.includes(opt.value))) {
                parts.push('<div class="menu-sep" role="presentation" aria-hidden="true"></div>');
            }
        }
        // Nothing follows a separator that ends the list, and a footer draws its own.
        if (parts.at(-1)?.startsWith('<div class="menu-sep"')) {
            parts.pop();
        }
        // The note ends the whole list, so a filtered list, which shows a part of it, draws none.
        if (note && note.text && filterText === "") {
            if (parts.length > 0) {
                parts.push('<div class="menu-sep" role="presentation" aria-hidden="true"></div>');
            }
            parts.push(noteHtml(note));
        }
        if (parts.length === 0 && filterText !== "") {
            parts.push('<div class="combobox-menu__empty">No matches</div>');
        } else if (currentOptions.length === 0 && emptyMessageHtml !== "") {
            // A list with no options at all says why and where to add one, because an empty
            // strip reads as a list that failed to load.
            parts.push(`<div class="combobox-menu__empty" role="status">${emptyMessageHtml}</div>`);
        }

        optionList.innerHTML = parts.join("");
    }

    /** Renders the children of the currently open parent into the flyout element. */
    function renderSubmenu() {
        const parent = openParentValue !== "" ? findTopLevel(openParentValue) : null;
        if (!parent || !hasChildren(parent)) {
            submenu.innerHTML = "";
            return;
        }
        const kids = /** @type {ComboboxOption[]} */ (parent.children);
        /** @type {string[]} */
        const parts = [];
        for (let i = 0; i < kids.length; i++) {
            parts.push(optionButtonHtml(kids[i], {highlighted: inSubmenu && i === submenuHighlightedIndex}));
            if (kids[i].separator) {
                parts.push('<div class="menu-sep" role="presentation" aria-hidden="true"></div>');
            }
        }
        submenu.innerHTML = parts.join("");
    }

    /** @returns {HTMLElement | null} Returns the rendered parent button for `value`. */
    function parentButtonEl(/** @type {string} */ value) {
        const buttons = menu.querySelectorAll(".combobox-option--parent");
        for (const btn of buttons) {
            if (btn.getAttribute("data-value") === value) {
                return /** @type {HTMLElement} */ (btn);
            }
        }
        return null;
    }

    /**
     * Returns the text of every option the field can show, its children's included.
     *
     * @returns {string[]}
     */
    function optionTexts() {
        /** @type {string[]} */
        const texts = [];
        const walk = (/** @type {ComboboxOption[]} */ list) => {
            for (const opt of list) {
                texts.push(opt.label);
                if (hasChildren(opt)) {
                    walk(/** @type {ComboboxOption[]} */ (opt.children));
                }
            }
        };
        walk(currentOptions);
        return texts;
    }

    /**
     * Gives a content-sized trigger the width of its longest option, or of the text it shows
     * when that is longer, such as a value no option names. The note above the factory has the
     * reasoning.
     */
    function syncContentWidth() {
        if (!wrapper.isConnected) {
            return;
        }
        const cs = getComputedStyle(input);
        if (cs.getPropertyValue("--combobox-content-sized").trim() !== "1") {
            return;
        }
        const shown = input.value !== "" ? input.value : input.placeholder;
        const shownWidth = measureTextWidth(shown, cs);
        // A toolbar's box is as wide as the name it shows, which its CSS marks. Every other box
        // is as wide as its longest option. The options are measured once for each list and
        // font, because a long list measured on every change of value would lay the page out
        // again each time.
        let textWidth = shownWidth;
        if (cs.getPropertyValue("--combobox-sized-to-value").trim() !== "1") {
            const font = [cs.fontStyle, cs.fontWeight, cs.fontSize, cs.fontFamily, cs.letterSpacing, cs.wordSpacing, cs.textTransform].join(" ");
            if (longestOption.font !== font) {
                longestOption = {font, width: measureTextWidth(optionTexts().join("\n"), cs)};
            }
            textWidth = Math.max(longestOption.width, shownWidth);
        }
        // .combobox-input is border-box, so the field's own chrome is added back on top of
        // the text. The padding-right gutter is what stops a long value before the chevron
        // rather than under it.
        const width = textWidth
            + pxOrZero(cs.paddingLeft)
            + pxOrZero(cs.paddingRight)
            + pxOrZero(cs.borderLeftWidth)
            + pxOrZero(cs.borderRightWidth);
        // The extra pixel covers the sub-pixel Math.ceil cannot see. `text-overflow:
        // ellipsis` is on for this input, so a width one pixel short truncates a value that
        // fits.
        input.style.width = (Math.ceil(width) + 1) + "px";
    }

    /** Updates the input's displayed text. */
    function updateInputDisplay() {
        const primary = currentButtonLabel?.primary || "";
        const secondary = currentButtonLabel?.secondary || "";
        input.value = currentButtonLabel ? (primary || secondary) : displayLabel();
        summary.textContent = primary && secondary ? secondary : "";
        summary.hidden = summary.textContent === "";
        wrapper.classList.toggle("combobox--summary", !summary.hidden);
        wrapper.classList.toggle("combobox--muted-label", primary === "" && secondary !== "");
        const fullLabel = [primary, secondary].filter(Boolean).join(", ");
        // The tooltip stays on the trigger's own text, because the menu inside the wrapper
        // would inherit a title set on the wrapper and show it over every option.
        const tooltip = currentButtonLabel?.tooltip || fullLabel;
        setValueTitle(summary, tooltip);
        if (currentButtonLabel) {
            input.setAttribute("aria-label", [title || ariaLabel, fullLabel].filter(Boolean).join(": "));
        } else if (ariaLabel) {
            input.setAttribute("aria-label", ariaLabel);
        } else {
            input.removeAttribute("aria-label");
        }
        // In free-text mode the raw value is shown when no label matches.
        if (allowFreeText && input.value === "" && !isMulti && currentValue !== "") {
            input.value = /** @type {string} */ (currentValue);
        }
        // WebKit resets an autocomplete="off" input to its default value when it restores the
        // page from the back-forward cache, so the default value holds the displayed text.
        input.defaultValue = input.value;
        // A selected label can be longer than the responsive track that contains it.
        // Keep the compact field, and expose the complete selection without making the
        // reader reopen the menu merely to identify what is already selected.
        // An icon menu shows no text, so its tooltip names the menu before its selection, and
        // a text menu shows its selection whole in a title when its field clips it.
        if (wrapper.classList.contains("combobox--icon-menu") && ariaLabel) {
            setValueTitle(input, "");
            input.dataset.tooltip = [ariaLabel, tooltip || input.value].filter(Boolean).join(": ");
        } else if (clippedTooltip) {
            setValueTitle(input, "");
        } else {
            setValueTitle(input, allowFreeText ? "" : (tooltip || input.value));
        }
        syncNarrowingMark();
        syncContentWidth();
    }

    /**
     * Gives the field the chosen option's whole text as a tooltip, or its value while it cuts the value,
     * and none while the value fits and is the whole text. The field is measured as the pointer or the
     * focus reaches it, because its width changes with the place it stands in, and before app/tooltip
     * hears the same event on the document.
     */
    function syncClippedTooltip() {
        const whole = (isMulti ? undefined : findOption(String(currentValue))?.title) ?? "";
        if (whole !== "" || input.scrollWidth > input.clientWidth) {
            input.dataset.tooltip = whole || input.value;
        } else {
            delete input.dataset.tooltip;
        }
    }

    if (clippedTooltip) {
        input.addEventListener("mouseover", syncClippedTooltip);
        input.addEventListener("focusin", syncClippedTooltip);
    }

    /**
     * Marks the wrapper `is-active`, and the host `data-combo-narrowing` for its siblings,
     * while the value is anything but `neutralValue`.
     */
    function syncNarrowingMark() {
        if (neutralValue === "") {
            return;
        }
        const values = isMulti ? /** @type {string[]} */ (currentValue) : [/** @type {string} */ (currentValue)];
        const neutral = values.every((v) => v === "" || v === neutralValue);
        wrapper.classList.toggle("is-active", !neutral);
        container.toggleAttribute("data-combo-narrowing", !neutral);
    }

    /** @param {string | string[]} value */
    function commitValue(value) {
        const prev = currentValue;
        currentValue = isMulti ? normalizeValue(value) : String(value);
        updateInputDisplay();
        renderMenu();
        if (hiddenInput) {
            hiddenInput.value = isMulti
                ? (/** @type {string[]} */ (currentValue)).join(",")
                : String(currentValue);
            hiddenInput.dispatchEvent(new Event("change", {bubbles: true}));
        }
        if (!valuesEqual(value, prev)) {
            if (!hiddenInput && changeEvent) {
                container.dispatchEvent(new Event("change", {bubbles: true}));
            }
            if (onChange) {
                onChange(/** @type {string} */ (currentValue));
            }
            for (let i = 0; i < subscribers.length; i++) {
                subscribers[i](/** @type {string} */ (currentValue));
            }
        }
    }

    // --- Menu positioning ---

    /**
     * Returns the viewport rect the fixed-positioned menus resolve against.
     *
     * The menus sit in the top layer, so a transformed ancestor never becomes their
     * containing block and the math is plain viewport coordinates.
     * @returns {{left: number, top: number, right: number, bottom: number}}
     */
    function fixedOrigin() {
        return {
            left: 0,
            top: 0,
            right: window.innerWidth,
            bottom: window.innerHeight,
        };
    }

    /** Positions the menu relative to the wrapper, opening upward when space is tight. */
    function positionMenu() {
        if (!isOpen) {
            return;
        }

        wrapper.classList.remove("is-menu-above");
        menu.style.removeProperty("max-height");

        const rect = wrapper.getBoundingClientRect();
        const origin = fixedOrigin();
        const optionsOverflow = optionList !== menu ? optionList.scrollHeight - optionList.clientHeight : 0;
        const style = getComputedStyle(menu);
        const borders = pxOrZero(style.borderTopWidth) + pxOrZero(style.borderBottomWidth);
        const padding = pxOrZero(style.paddingTop) + pxOrZero(style.paddingBottom);
        const chrome = style.boxSizing === "border-box" ? 0 : padding + borders;
        const cssHeight = Number.parseFloat(style.maxHeight) + chrome;
        const placement = comboboxPlacement(
            (menu.scrollHeight + optionsOverflow + borders) || 200,
            Number.isFinite(cssHeight) ? cssHeight : Infinity,
            rect.top, rect.bottom, window.innerHeight, headerBoundary(wrapper),
        );
        const shouldOpenUp = placement.up;
        wrapper.classList.toggle("is-menu-above", shouldOpenUp);

        // Keep the resolved CSS cap when the viewport has room for the menu.
        // Content-box menus subtract padding and borders from the available height.
        menu.style.maxHeight = `${Math.floor(Math.max(0, placement.height - chrome))}px`;

        // Top layer menus escape modal overflow clipping. The menu expands into the
        // larger of the space to its left and its right, so option text is not ellipsized
        // when the combobox sits near a viewport edge.
        const spaceLeft = rect.right - 8;
        const rightAlign = opensTowardStart(wrapper);
        const matchTriggerWidth = wrapper.classList.contains("condition-reference-select");

        wrapper.classList.toggle("is-right-align", rightAlign);

        if (rightAlign) {
            menu.style.left = "auto";
            menu.style.right = `${Math.floor(origin.right - rect.right)}px`;
            menu.style.width = "auto";
            menu.style.minWidth = `${Math.floor(rect.width)}px`;
            menu.style.maxWidth = `${Math.floor(Math.min(matchTriggerWidth ? rect.width : 480, spaceLeft))}px`;
        } else {
            const clampedLeft = Math.max(8, Math.min(rect.left, window.innerWidth - rect.width - 8));
            menu.style.left = `${Math.floor(clampedLeft - origin.left)}px`;
            menu.style.right = "auto";
            menu.style.width = "auto";
            menu.style.minWidth = `${Math.floor(rect.width)}px`;
            menu.style.maxWidth = `${Math.floor(Math.min(matchTriggerWidth ? rect.width : 480, window.innerWidth - clampedLeft - 16))}px`;
        }
        menu.style.position = "fixed";

        if (shouldOpenUp) {
            menu.style.top = "auto";
            menu.style.bottom = `${Math.floor(origin.bottom - rect.top + 4)}px`;
        } else {
            menu.style.top = `${Math.floor(rect.bottom + 4 - origin.top)}px`;
            menu.style.bottom = "auto";
        }

        // Keep an open flyout pinned to its parent through a scroll, a resize and a drag.
        if (!submenu.hidden) {
            positionSubmenu();
        }
    }

    /** Positions the open flyout beside its parent, flipping left and clamping vertically. */
    function positionSubmenu() {
        if (submenu.hidden || openParentValue === "") {
            return;
        }
        const parentEl = parentButtonEl(openParentValue);
        if (!parentEl) {
            return;
        }

        submenu.style.removeProperty("max-height");
        const pRect = parentEl.getBoundingClientRect();
        const origin = fixedOrigin();
        const subHeight = Math.min(submenu.scrollHeight || 200, Number.parseFloat(getComputedStyle(submenu).maxHeight) || Infinity);
        const subWidth = submenu.scrollWidth || 200;

        // Horizontally the flyout prefers the parent's right and flips left when it does
        // not fit.
        const spaceRight = window.innerWidth - pRect.right - 8;
        const spaceLeft = pRect.left - 8;
        const openLeft = spaceRight < subWidth && spaceLeft > spaceRight;
        if (openLeft) {
            submenu.style.right = `${Math.floor(origin.right - pRect.left)}px`;
            submenu.style.left = "auto";
        } else {
            submenu.style.left = `${Math.floor(pRect.right - origin.left)}px`;
            submenu.style.right = "auto";
        }

        // Vertically the flyout's top aligns with the parent and clamps inside the viewport.
        const avail = Math.max(96, window.innerHeight - 16);
        if (subHeight > avail) {
            submenu.style.maxHeight = `${Math.floor(avail)}px`;
        }
        const shownHeight = Math.min(subHeight, avail);
        let top = pRect.top - 6;
        top = Math.min(top, window.innerHeight - 8 - shownHeight);
        top = Math.max(8, top);
        submenu.style.top = `${Math.floor(top - origin.top)}px`;
        submenu.style.bottom = "auto";
        submenu.style.position = "fixed";
        submenu.style.minWidth = `${Math.floor(Math.min(Math.max(pRect.width, 160), 360))}px`;
        submenu.style.maxWidth = "360px";
    }

    /** Clears the flyout's inline positioning styles. */
    function clearSubmenuStyles() {
        submenu.style.removeProperty("max-height");
        submenu.style.removeProperty("position");
        submenu.style.removeProperty("left");
        submenu.style.removeProperty("right");
        submenu.style.removeProperty("top");
        submenu.style.removeProperty("bottom");
        submenu.style.removeProperty("min-width");
        submenu.style.removeProperty("max-width");
        submenu.style.removeProperty("z-index");
    }

    /**
     * Opens the flyout for a parent option.
     * @param {ComboboxOption} parentOpt
     * @param {boolean} viaKeyboard  true moves keyboard focus into the flyout
     */
    function openSubmenu(parentOpt, viaKeyboard) {
        if (!hasChildren(parentOpt)) {
            return;
        }
        openParentValue = parentOpt.value;
        inSubmenu = Boolean(viaKeyboard);
        if (viaKeyboard) {
            const kids = /** @type {ComboboxOption[]} */ (parentOpt.children);
            const selIdx = kids.findIndex((c) => c.value === currentValue);
            const firstSelectable = kids.findIndex((child) => !child.disabled);
            submenuHighlightedIndex = selIdx >= 0 && !kids[selIdx].disabled ? selIdx : firstSelectable;
        } else {
            submenuHighlightedIndex = -1;
        }
        renderMenu();
        renderSubmenu();
        submenu.hidden = false;
        submenu.showPopover();
        requestAnimationFrame(() => {
            positionSubmenu();
            scrollSubmenuToHighlighted();
        });
    }

    /** Closes the flyout, returning keyboard focus to the main menu. */
    function closeSubmenu() {
        if (openParentValue === "" && submenu.hidden) {
            return;
        }
        openParentValue = "";
        submenuHighlightedIndex = -1;
        inSubmenu = false;
        submenu.hidden = true;
        submenu.hidePopover();
        submenu.innerHTML = "";
        clearSubmenuStyles();
        renderMenu();
    }

    /** Attaches the resize and scroll listeners that keep the menu positioned. */
    function bindPositionHandlers() {
        if (removePositionHandlers) {
            return;
        }

        const scrollHost = wrapper.closest(".app-layout, .shared-builder-body, .modal-body, [data-scroll-host]");
        const onRelayout = () => positionMenu();
        // Reposition on every modal drag step, so the menu tracks its trigger during a drag
        // rather than only on a scroll or a resize.
        const onModalOffsetChange = (/** @type {Event} */ e) => {
            const detail = /** @type {{modal?: Element} | null} */ (/** @type {CustomEvent} */ (e).detail);
            if (!detail || !detail.modal || !wrapper.isConnected) {
                positionMenu();
                return;
            }
            // Follow the drag only when this combobox lives inside the modal being moved,
            // because another modal's drag cannot shift this trigger.
            if (wrapper.closest(".modal-content") === detail.modal.closest(".modal-content")) {
                positionMenu();
            }
        };

        window.addEventListener("resize", onRelayout);
        window.addEventListener("scroll", onRelayout, {passive: true});
        window.addEventListener("modaloffsetchange", onModalOffsetChange);
        if (scrollHost) {
            scrollHost.addEventListener("scroll", onRelayout, {passive: true});
        }

        removePositionHandlers = () => {
            window.removeEventListener("resize", onRelayout);
            window.removeEventListener("scroll", onRelayout);
            window.removeEventListener("modaloffsetchange", onModalOffsetChange);
            if (scrollHost) {
                scrollHost.removeEventListener("scroll", onRelayout);
            }
            removePositionHandlers = null;
        };
    }

    function unbindPositionHandlers() {
        if (removePositionHandlers) {
            removePositionHandlers();
        }
        wrapper.classList.remove("is-menu-above");
        wrapper.classList.remove("is-right-align");
        menu.style.removeProperty("max-height");
        menu.style.removeProperty("position");
        menu.style.removeProperty("left");
        menu.style.removeProperty("right");
        menu.style.removeProperty("top");
        menu.style.removeProperty("bottom");
        menu.style.removeProperty("width");
        menu.style.removeProperty("min-width");
        menu.style.removeProperty("max-width");
        menu.style.removeProperty("z-index");
        clearSubmenuStyles();
    }

    // --- Open / Close ---

    /** @param {boolean} open */
    function setOpen(open) {
        if (destroyed) {
            return;
        }
        if (disabledState && open) {
            return;
        }
        const opening = open && !isOpen;

        isOpen = open;
        wrapper.classList.toggle("is-open", open);
        menu.hidden = !open;
        if (open) {
            menu.showPopover();
        } else {
            menu.hidePopover();
        }
        input.setAttribute("aria-expanded", open ? "true" : "false");

        if (open) {
            _openComboboxes.add(openEntry);
            if (!menuHandle?.isOpen()) {
                menuHandle = openMenu({
                    element: menu,
                    anchor: wrapper,
                    dismiss: dismissOnEscape,
                    close: () => {
                        updateInputDisplay();
                        setOpen(false);
                    },
                    returnFocus: input,
                });
            }

            // A combobox built into a detached container cannot be measured at
            // construction, because a detached element has no computed style to read a font
            // from. Opening is the first moment it is in the document and about to be
            // looked at, so the width is taken here too.
            syncContentWidth();

            // Find first selected option to highlight, or clearValue sentinel, or first option
            let idx = -1;
            if (isMulti) {
                const vals = /** @type {string[]} */ (currentValue);
                if (vals.length > 0) {
                    idx = currentOptions.findIndex((opt) => opt.value === vals[0]);
                } else if (sentinelClearValue !== "") {
                    idx = currentOptions.findIndex((opt) => opt.value === sentinelClearValue);
                }
            } else {
                idx = currentOptions.findIndex((opt) => opt.value === currentValue);
            }

            // When the committed value lives inside a flyout, highlight its parent
            // and reveal the flyout so the current selection is visible on open.
            const parentOfCurrent = !isMulti ? findParentOf(String(currentValue)) : null;
            if (idx < 0 && parentOfCurrent) {
                idx = currentOptions.indexOf(parentOfCurrent);
            }
            startIndex = idx < 0 ? startOption() : -1;
            highlightedIndex = idx >= 0 ? idx : (startIndex < 0 && currentOptions.length > 0 ? 0 : -1);
            inSubmenu = false;

            renderMenu();
            if (parentOfCurrent) {
                openSubmenu(parentOfCurrent, false);
            }
            bindPositionHandlers();
            // Position synchronously, so the menu takes its fixed, viewport-aware placement
            // in the frame it becomes visible. Otherwise the top layer draws it for one
            // frame at the popover's default place, away from its trigger.
            // The requestAnimationFrame pass then refines the placement once
            // the scrollbars and the highlight scrolling have settled.
            positionMenu();
            shownSearchBox()?.focus({preventScroll: true});
            scrollToStart();
            requestAnimationFrame(() => {
                positionMenu();
                scrollToHighlighted();
                scrollToStart();
            });
        } else {
            _openComboboxes.delete(openEntry);
            if (searchInput) {
                // The field takes the focus back from the search box, which the menu hides.
                if (document.activeElement === searchInput) {
                    input.focus({preventScroll: true});
                }
                searchInput.value = "";
                filterText = "";
            }
            menuHandle?.release();
            menuHandle = null;
            closeSubmenu();
            unbindPositionHandlers();
        }
        if (opening) {
            container.dispatchEvent(new CustomEvent("combobox-open", {bubbles: true}));
        }
    }

    /** @returns {number} the option `openAt` names while the list has no value, or -1 */
    function startOption() {
        return openAt === "" || isMulti || currentValue !== "" ? -1 : currentOptions.findIndex((opt) => opt.value === openAt && !opt.disabled);
    }

    /** Puts the option the arrow keys start from near the middle of the menu, while none is highlighted. */
    function scrollToStart() {
        const start = startIndex < 0 ? undefined : currentOptions[startIndex];
        const row = start && Array.from(optionList.querySelectorAll(".combobox-option")).find((option) => option.getAttribute("data-value") === start.value);
        if (row) {
            const at = row.getBoundingClientRect();
            const view = optionList.getBoundingClientRect();
            optionList.scrollTop += at.top + at.height / 2 - (view.top + view.height / 2);
        }
    }

    /** Scrolls the highlighted option into view within the menu. */
    function scrollToHighlighted() {
        const highlighted = menu.querySelector(".combobox-option.is-highlighted");
        if (highlighted instanceof HTMLElement && typeof highlighted.scrollIntoView === "function") {
            highlighted.scrollIntoView({block: "nearest"});
        }
    }

    /** Scrolls the highlighted flyout child into view. */
    function scrollSubmenuToHighlighted() {
        const highlighted = submenu.querySelector(".combobox-option.is-highlighted");
        if (highlighted instanceof HTMLElement && typeof highlighted.scrollIntoView === "function") {
            highlighted.scrollIntoView({block: "nearest"});
        }
    }

    /** @param {number} index */
    function setHighlighted(index) {
        startIndex = -1;
        highlightedIndex = Math.max(0, Math.min(currentOptions.length - 1, index));
        renderMenu();
        scrollToHighlighted();
    }

    /** @param {number} index @returns {boolean} Is that option shown and selectable? */
    function isSelectableIndex(index) {
        const opt = currentOptions[index];
        return Boolean(opt) && !opt.disabled && matchesFilter(opt);
    }

    /** Moves the highlight by delta, stepping over an unavailable option and wrapping. */
    function moveHighlight(/** @type {number} */ delta) {
        const count = currentOptions.length;
        if (count === 0) {
            return;
        }
        if (startIndex >= 0) {
            setHighlighted(startIndex);
            return;
        }
        // Walk at most one lap, because a list where every option is disabled has nowhere
        // to land.
        let next = highlightedIndex;
        for (let step = 0; step < count; step++) {
            next += delta;
            if (next < 0) {
                next = count - 1;
            }
            if (next >= count) {
                next = 0;
            }
            if (isSelectableIndex(next)) {
                setHighlighted(next);
                return;
            }
        }
    }

    /** Moves the flyout highlight by delta, wrapping within the open parent's children. */
    function moveSubmenuHighlight(/** @type {number} */ delta) {
        const parent = openParentValue !== "" ? findTopLevel(openParentValue) : null;
        if (!parent || !hasChildren(parent)) {
            return;
        }
        const count = (/** @type {ComboboxOption[]} */ (parent.children)).length;
        let next = submenuHighlightedIndex;
        for (let step = 0; step < count; step++) {
            next += delta;
            if (next < 0) {
                next = count - 1;
            }
            if (next >= count) {
                next = 0;
            }
            const option = (/** @type {ComboboxOption[]} */ (parent.children))[next];
            if (!option.disabled) {
                submenuHighlightedIndex = next;
                renderSubmenu();
                scrollSubmenuToHighlighted();
                return;
            }
        }
    }

    /** Returns the child option highlighted in the open flyout, or null. */
    function highlightedSubmenuOption() {
        const parent = openParentValue !== "" ? findTopLevel(openParentValue) : null;
        if (!parent || !hasChildren(parent) || submenuHighlightedIndex < 0) {
            return null;
        }
        return (/** @type {ComboboxOption[]} */ (parent.children))[submenuHighlightedIndex] || null;
    }

    /** Finds the first option whose label starts with the prefix, ignoring case. */
    function findMatchByPrefix(/** @type {string} */ prefix) {
        const lower = prefix.toLowerCase();
        const startsWith = currentOptions.findIndex((opt) =>
            !opt.disabled && opt.label.toLowerCase().startsWith(lower),
        );
        if (startsWith >= 0) {
            return startsWith;
        }
        return currentOptions.findIndex((opt) =>
            !opt.disabled && opt.label.toLowerCase().includes(lower),
        );
    }

    // --- Event handlers ---

    /** @param {KeyboardEvent} event */
    function onInputKeydown(event) {
        if (event.key === "ArrowDown") {
            event.preventDefault();
            if (!isOpen) {
                setOpen(true);
                return;
            }
            if (inSubmenu) {
                moveSubmenuHighlight(1);
            } else {
                moveHighlight(1);
            }
            return;
        }

        if (event.key === "ArrowUp") {
            event.preventDefault();
            if (!isOpen) {
                setOpen(true);
                if (startIndex < 0) {
                    setHighlighted(currentOptions.length - 1);
                }
                return;
            }
            if (inSubmenu) {
                moveSubmenuHighlight(-1);
            } else {
                moveHighlight(-1);
            }
            return;
        }

        // ArrowRight enters the flyout of a highlighted parent option.
        if (event.key === "ArrowRight") {
            if (isOpen && !inSubmenu && highlightedIndex >= 0) {
                const opt = currentOptions[highlightedIndex];
                if (opt && hasChildren(opt)) {
                    event.preventDefault();
                    openSubmenu(opt, true);
                    return;
                }
            }
            return;
        }

        // ArrowLeft leaves the flyout, back to its parent in the main menu.
        if (event.key === "ArrowLeft") {
            if (isOpen && inSubmenu) {
                event.preventDefault();
                closeSubmenu();
            }
            return;
        }

        if (event.key === "Enter") {
            event.preventDefault();
            if (isOpen && startIndex >= 0) {
                return;
            }
            if (isOpen && inSubmenu) {
                const child = highlightedSubmenuOption();
                if (child && !child.disabled) {
                    if (isMulti) {
                        toggleOption(child.value);
                    } else {
                        commitValue(child.value);
                    }
                    if (closeOnSelectValue) {
                        setOpen(false);
                    }
                }
                return;
            }
            if (isOpen && highlightedIndex >= 0) {
                const opt = currentOptions[highlightedIndex];
                if (opt && !opt.disabled) {
                    // Enter on a parent opens its flyout rather than committing.
                    if (hasChildren(opt)) {
                        openSubmenu(opt, true);
                        return;
                    }
                    if (isMulti) {
                        toggleOption(opt.value);
                    } else {
                        commitValue(opt.value);
                    }
                    if (closeOnSelectValue) {
                        setOpen(false);
                    }
                    // Taking the highlighted option is the whole of this keypress. Falling
                    // through recommits `input.value`, which commitValue has just rewritten
                    // to the option's label, so an option whose value differs from its
                    // label would be stored under its label.
                    if (!isMulti) {
                        setOpen(false);
                    }
                    return;
                }
            }
            // In free-text mode the box holds the value, so Enter commits it. This is
            // reached only when the branch above took no highlighted option. Making the
            // commit conditional on a shut menu discards the one kind of value free text
            // exists for, because typing keeps the menu open and such a value matches no
            // option.
            if (allowFreeText && !isMulti) {
                commitValue(input.value.trim() || /** @type {string} */ (currentValue));
            }
            if (!isMulti) {
                setOpen(false);
            }
            return;
        }

        if (event.key === "Tab") {
            setOpen(false);
            return;
        }

        // Type-to-select on a printable single character.
        //
        // A free-text field is excluded, which is the point of the branch. Its input is a
        // text box the person is writing in, and type-to-select would commit the first
        // prefix match on every keystroke, rewriting the box with that option's label and
        // leaving the caret at its end, so the second character lands inside a word nobody
        // typed and no match but the first can be reached. Free text uses `onInputTyped`
        // below, which highlights and never writes.
        if (!allowFreeText && event.key.length === 1 && !event.ctrlKey && !event.altKey && !event.metaKey) {
            // A searchable list starts a search with the key instead.
            const searchBox = shownSearchBox();
            if (searchBox) {
                event.preventDefault();
                if (!isOpen) {
                    setOpen(true);
                }
                searchBox.value += event.key;
                onSearchTyped();
                return;
            }
            scheduleTypeAheadReset();
            _typeAheadBuffer += event.key.toLowerCase();

            const matchIndex = findMatchByPrefix(_typeAheadBuffer);
            if (matchIndex >= 0) {
                if (!isOpen) {
                    setOpen(true);
                }
                setHighlighted(matchIndex);
                // Pure-select mode commits at once, the way a native <select> does.
                if (!isMulti) {
                    const opt = currentOptions[matchIndex];
                    if (opt) {
                        commitValue(opt.value);
                    }
                }
            }
        }
    }

    /**
     * Keeps the menu open on what has been typed and highlights the closest option, without
     * touching the input.
     *
     * The highlight is an offer that Enter accepts, because the Enter handler commits
     * whatever is highlighted. Blur and Escape keep the typed text, which a field that
     * accepts a value outside the list has to allow. A Sonarr tag id this install has not
     * indexed yet is a valid answer and is not in the menu.
     */
    function onInputTyped() {
        if (!allowFreeText) {
            return;
        }

        // Open on any keystroke rather than on a match alone. `onWrapperFocusout` commits
        // typed text while the menu is open and otherwise reverts the field to the stored
        // value, so a field left closed because nothing matched discards the typed value on
        // blur, which is the value that needed free text.
        if (!isOpen && currentOptions.length > 0) {
            setOpen(true);
        }

        const typed = input.value.trim();
        const matchIndex = typed === "" ? -1 : findMatchByPrefix(typed);

        // Assigned rather than passed to setHighlighted(), which clamps a negative index up
        // to 0. No match has to mean no highlight, because clamped to the first option Enter
        // would take a value nobody chose.
        if (matchIndex < 0) {
            highlightedIndex = -1;
            renderMenu();
            return;
        }

        setHighlighted(matchIndex);
    }

    /** Filters the options by the search box and highlights the first one left. */
    function onSearchTyped() {
        if (!searchInput) {
            return;
        }
        filterText = searchInput.value.trim().toLowerCase();
        closeSubmenu();
        startIndex = filterText === "" ? startOption() : -1;
        highlightedIndex = startIndex >= 0 ? -1 : currentOptions.findIndex((_opt, index) => isSelectableIndex(index));
        renderMenu();
        positionMenu();
        scrollToHighlighted();
        scrollToStart();
    }

    /**
     * The search box hands the list keys to the field's own handler, so the arrows, Enter
     * and Tab act on the options while the letters stay in the box.
     * @param {KeyboardEvent} event
     */
    function onSearchKeydown(event) {
        if (["ArrowDown", "ArrowUp", "Enter", "Tab"].includes(event.key)) {
            onInputKeydown(event);
        }
    }

    function onInputFocus() {
        // Focus does not open the menu, because it races the click event when moving
        // between comboboxes: focus opens and the click then toggles it closed. A click,
        // the toggle button and ArrowDown open it.
        // A field that only shows its choice puts its caret at the start, because a browser can
        // put it at the end, which scrolls a long choice sideways and leaves it scrolled after
        // the focus leaves.
        if (input.readOnly) {
            input.setSelectionRange(0, 0);
            input.scrollLeft = 0;
        }
    }

    function onInputClick() {
        setOpen(!isOpen);
    }

    function onWrapperFocusout(/** @type {FocusEvent} */ event) {
        // A long choice the focus scrolled sideways shows its start again.
        input.scrollLeft = 0;
        const relatedTarget = event.relatedTarget;
        if (relatedTarget instanceof Node && wrapper.contains(relatedTarget)) {
            return;
        }
        // In free-text mode the box holds the value, so leaving the field commits it
        // whether the menu is open or not. Testing the open state instead tests something
        // unrelated to whether anything was typed: a field whose option list is empty, which
        // is a provider with nothing indexed yet, never opens a menu, and that is the one
        // case the mapping modal tells people to type by hand.
        if (allowFreeText) {
            const typed = input.value.trim();
            // Compared against the display rather than against `currentValue`. An option
            // whose label differs from its value, such as a remote tag reading
            // "Anime (#208)" that stores "208", leaves the box showing the label, which
            // never equals the value, so a value test reads an untouched field as edited
            // and recommits the label over the key just picked.
            if (typed === "") {
                updateInputDisplay();
            } else if (typed !== displayLabel() && typed !== currentValue) {
                commitValue(typed);
            }
        }
        setOpen(false);
    }

    function onToggleMousedown(/** @type {MouseEvent} */ event) {
        event.preventDefault();
    }

    function onToggleClick() {
        if (disabledState) {
            return;
        }
        setOpen(!isOpen);
        if (isOpen && !shownSearchBox()) {
            input.focus();
        }
    }

    function onMenuMousedown(/** @type {MouseEvent} */ event) {
        // A press on the search box places its caret, and anywhere else keeps the focus.
        if (searchInput && event.target === searchInput) {
            return;
        }
        event.preventDefault();
    }

    function onMenuClick(/** @type {MouseEvent} */ event) {
        const target = /** @type {Element | null} */ (event.target);
        const footerBtn = target ? target.closest("button.combobox-menu__footer-btn") : null;
        if (footerBtn instanceof HTMLButtonElement) {
            // The menu closes and the field takes the focus back, and the click then carries
            // on to `document`, where the action dispatcher runs the footer's action. The
            // propagation is not stopped for that reason: the dispatcher is the one listener
            // that has to see this click, and an action nobody registered is reported by it
            // rather than swallowed here.
            setOpen(false);
            input.focus();
            return;
        }

        const button = target ? target.closest("button.combobox-option") : null;
        if (!(button instanceof HTMLButtonElement) || button.disabled) {
            return;
        }
        const value = String(button.getAttribute("data-value") || "");

        // A parent option is a container rather than a value, so clicking it toggles its
        // flyout rather than committing.
        if (button.getAttribute("data-parent") === "1") {
            const parentOpt = findTopLevel(value);
            if (parentOpt) {
                if (openParentValue === value) {
                    closeSubmenu();
                } else {
                    openSubmenu(parentOpt, true);
                }
            }
            input.focus();
            event.stopPropagation();
            return;
        }

        if (isMulti) {
            toggleOption(value);
        } else {
            commitValue(value);
        }
        if (closeOnSelectValue) {
            setOpen(false);
            input.focus();
        }
        // commitValue and toggleOption call renderMenu(), which detaches the clicked
        // element. Stop propagation, so the wrapper handler never sees a stale target whose
        // closest(".combobox-menu") returns null.
        event.stopPropagation();
    }

    /**
     * Routes hover over the main menu. Entering a parent opens its flyout, and entering any
     * other option closes an open one.
     *
     * Moving the cursor onto the flyout does not fire this, because the flyout is a sibling
     * of `menu` rather than a descendant, so it stays open while the pointer is over it.
     * @param {MouseEvent} event
     */
    function onMenuMouseover(event) {
        const target = /** @type {Element | null} */ (event.target);
        const button = target ? target.closest("button.combobox-option") : null;
        if (!(button instanceof HTMLElement)) {
            return;
        }
        if (button.getAttribute("data-parent") === "1") {
            const value = String(button.getAttribute("data-value") || "");
            if (openParentValue !== value) {
                const parentOpt = findTopLevel(value);
                if (parentOpt) {
                    openSubmenu(parentOpt, false);
                }
            }
        } else if (openParentValue !== "") {
            closeSubmenu();
        }
    }

    /**
     * Toggles an option in multi-select mode.
     * @param {string} value
     */
    function toggleOption(value) {
        // Clicking the clear-value sentinel clears every selection and closes the menu.
        if (sentinelClearValue !== "" && value === sentinelClearValue) {
            commitValue([]);
            highlightedIndex = currentOptions.findIndex((opt) => opt.value === value);
            renderMenu();
            setOpen(false);
            input.focus();
            return;
        }

        // Another separator or sentinel, such as __all__ in styles, is selected on its own
        // and closes the menu.
        if (separatorValues.includes(value) && value !== sentinelClearValue) {
            commitValue([value]);
            highlightedIndex = currentOptions.findIndex((opt) => opt.value === value);
            renderMenu();
            setOpen(false);
            input.focus();
            return;
        }

        // Remove the sentinel value if present when selecting a normal option.
        if (sentinelClearValue !== "" && Array.isArray(currentValue) && currentValue.length === 1 && currentValue[0] === sentinelClearValue) {
            currentValue = [];
        }
        // Remove any separator-exclusive values when selecting normal options.
        if (Array.isArray(currentValue) && currentValue.length === 1 && separatorValues.includes(currentValue[0])) {
            currentValue = [];
        }

        const vals = /** @type {string[]} */ (normalizeValue(currentValue));
        const idx = vals.indexOf(value);
        if (idx >= 0) {
            vals.splice(idx, 1);
        } else {
            vals.push(value);
        }
        commitValue(vals);
        // The menu stays open in multi-select mode.
        highlightedIndex = currentOptions.findIndex((opt) => opt.value === value);
        renderMenu();
        if (isOpen) {
            positionMenu();
        }

        // With every non-sentinel option now selected, consolidate to the "all" sentinel,
        // such as __all__, without closing the menu.
        if (separatorValues.length > 0) {
            const allSentinel = sentinelAllValue !== ""
                ? sentinelAllValue
                : (separatorValues.find((s) => s !== sentinelClearValue) || sentinelClearValue);
            const selectableOptions = currentOptions.filter(
                (opt) => !separatorValues.includes(opt.value) && opt.value !== sentinelClearValue && !opt.outsideAll,
            );
            const holdsOutsider = currentOptions.some((opt) => opt.outsideAll && vals.includes(opt.value));
            if (!holdsOutsider && selectableOptions.length > 0 && selectableOptions.every((opt) => vals.includes(opt.value))) {
                const targetValue = allSentinel === sentinelClearValue ? [] : [allSentinel];
                commitValue(targetValue);
                highlightedIndex = currentOptions.findIndex((opt) => opt.value === allSentinel) || 0;
                renderMenu();
                if (isOpen) {
                    positionMenu();
                }
            }
        }
    }

    // --- Attach listeners ---

    input.addEventListener("keydown", onInputKeydown);
    input.addEventListener("input", onInputTyped);
    input.addEventListener("focus", onInputFocus);
    input.addEventListener("click", onInputClick);
    toggleBtn.addEventListener("mousedown", onToggleMousedown);
    toggleBtn.addEventListener("click", onToggleClick);
    menu.addEventListener("mousedown", onMenuMousedown);
    menu.addEventListener("click", onMenuClick);
    menu.addEventListener("mouseover", onMenuMouseover);
    // The flyout reuses the menu's mousedown handler, which keeps focus, and its click
    // handler, which commits or toggles a parent, so a child click commits like a leaf.
    submenu.addEventListener("mousedown", onMenuMousedown);
    submenu.addEventListener("click", onMenuClick);
    wrapper.addEventListener("focusout", onWrapperFocusout);
    searchInput?.addEventListener("input", onSearchTyped);
    searchInput?.addEventListener("keydown", onSearchKeydown);

    // In the flat variant, clicking the icon, the title or the padding toggles the menu. It
    // uses mousedown with preventDefault, as the toggle button does, so focus never leaves
    // the input and there is no focusout, close, click and reopen loop.
    if (className.includes("combobox--flat")) {
        wrapper.addEventListener("mousedown", function (e) {
            if (disabledState) {
                return;
            }
            const t = /** @type {Element | null} */ (e.target);
            if (t && (t.closest(".combobox-input") || t.closest(".combobox-toggle") || t.closest(".combobox-menu"))) {
                return;
            }
            e.preventDefault();
            setOpen(!isOpen);
            if (isOpen && !shownSearchBox()) {
                input.focus();
            }
        });
    }

    // --- Initialize ---

    installSwapGuard();
    // The first value is written before the wrapper joins the page, so a builder of hundreds
    // of rows restyles nothing in the document while it fills them.
    updateInputDisplay();
    if (hiddenInput) {
        hiddenInput.value = isMulti
            ? (/** @type {string[]} */ (currentValue)).join(",")
            : String(currentValue);
    }
    container.appendChild(wrapper);
    // The width reads computed style, which a detached input does not have.
    syncContentWidth();
    // A font still loading measures in its stand-in, so the options are measured again once the
    // page's fonts are in.
    if (document.fonts && document.fonts.status !== "loaded") {
        void document.fonts.ready.then(() => {
            longestOption = {font: "", width: 0};
            syncContentWidth();
        });
    }

    // --- Public API ---

    const api = {
        /**
         * Returns the currently selected value or values.
         * @returns {string | string[]}
         */
        getValue() {
            return currentValue;
        },

        /**
         * Sets the selected value.
         * @param {string | string[]} value
         * @param {boolean} [silent=false] true skips onChange and the subscribers
         */
        setValue(value, silent = false) {
            const normalized = isMulti ? multiValueOf(value) : String(value);
            if (valuesEqual(normalized, currentValue)) {
                return;
            }
            if (silent) {
                currentValue = normalized;
                updateInputDisplay();
                renderMenu();
                if (hiddenInput) {
                    hiddenInput.value = isMulti
                        ? (/** @type {string[]} */ (currentValue)).join(",")
                        : String(currentValue);
                }
            } else {
                commitValue(normalized);
            }
        },

        /**
         * Returns the current options as a copy, so a caller cannot mutate the live list.
         *
         * A caller amends the options it already has, adding or relabeling one, without
         * rebuilding them.
         * @returns {ComboboxOption[]}
         */
        getOptions() {
            return currentOptions.slice();
        },

        /**
         * Returns the values a separator follows, as the config named them, so a copy of the
         * menu elsewhere, such as a row's right-click menu, draws the same groups.
         * @returns {string[]}
         */
        getSeparators() {
            return separatorValues.slice();
        },

        /**
         * Replaces the available options.
         * @param {ComboboxOption[]} newOptions
         * @param {string | string[]} [newSelectedValue] a new selected value
         */
        setOptions(newOptions, newSelectedValue) {
            currentOptions = newOptions.slice();
            longestOption = {font: "", width: 0};
            if (newSelectedValue !== undefined) {
                currentValue = isMulti
                    ? multiValueOf(newSelectedValue)
                    : String(newSelectedValue);
            } else if (isMulti) {
                // Drop the values that no longer exist.
                const vals = /** @type {string[]} */ (currentValue);
                const validValues = new Set(currentOptions.map((o) => o.value));
                currentValue = vals.filter((v) => validValues.has(v));
            } else if (!findOption(/** @type {string} */ (currentValue))) {
                currentValue = currentOptions.length > 0 ? currentOptions[0].value : "";
            }
            highlightedIndex = isMulti
                ? (Array.isArray(currentValue) && currentValue.length > 0
                    ? currentOptions.findIndex((opt) => opt.value === currentValue[0])
                    : (currentOptions.length > 0 ? 0 : -1))
                : currentOptions.findIndex((opt) => opt.value === currentValue);
            // A replaced option list can invalidate the open flyout's parent.
            if (openParentValue !== "" && !findTopLevel(openParentValue)) {
                closeSubmenu();
            }
            syncSearchBox();
            updateInputDisplay();
            renderMenu();
            if (openParentValue !== "") {
                renderSubmenu();
            }
            if (hiddenInput) {
                hiddenInput.value = isMulti
                    ? (/** @type {string[]} */ (currentValue)).join(",")
                    : String(currentValue);
            }
            if (isOpen) {
                positionMenu();
            }
        },

        /**
         * Sets the trigger's text without changing its selection or menu labels.
         * @param {{primary: string, secondary: string, tooltip?: string} | null} label
         */
        setButtonLabel(label) {
            currentButtonLabel = label;
            updateInputDisplay();
        },

        /**
         * Shows a badge after the value and lights the wrapper, or takes both off.
         * @param {{label: string, title?: string} | null} next
         */
        setMark(next) {
            mark.textContent = next?.label ?? "";
            mark.dataset.tooltip = next?.title ?? "";
            mark.hidden = next === null;
            wrapper.classList.toggle("has-mark", next !== null);
            wrapper.classList.toggle("is-active", next !== null);
            // The mark widens the gutter, so a content-sized field is measured again.
            syncContentWidth();
        },

        /**
         * Enables or disables the combobox.
         * @param {boolean} isDisabled
         */
        setDisabled(isDisabled) {
            const d = Boolean(isDisabled);
            disabledState = d;
            wrapper.classList.toggle("combobox--disabled", d);
            input.disabled = d;
            toggleBtn.disabled = d;
            if (d) {
                setOpen(false);
            }
        },

        /**
         * Destroys the combobox, removing every listener and its DOM.
         */
        destroy() {
            if (destroyed) {
                return;
            }
            // Close before setting `destroyed`, because setOpen() returns early on a
            // destroyed instance and closing after the flag leaves the window resize and
            // scroll listeners bound to a wrapper about to leave the document.
            setOpen(false);
            destroyed = true;
            _openComboboxes.delete(openEntry);
            input.removeEventListener("keydown", onInputKeydown);
            input.removeEventListener("focus", onInputFocus);
            input.removeEventListener("click", onInputClick);
            toggleBtn.removeEventListener("mousedown", onToggleMousedown);
            toggleBtn.removeEventListener("click", onToggleClick);
            menu.removeEventListener("mousedown", onMenuMousedown);
            menu.removeEventListener("click", onMenuClick);
            menu.removeEventListener("mouseover", onMenuMouseover);
            submenu.removeEventListener("mousedown", onMenuMousedown);
            submenu.removeEventListener("click", onMenuClick);
            wrapper.removeEventListener("focusout", onWrapperFocusout);
            wrapper.remove();
            _registryByElement.delete(container);
            _registryByElement.delete(wrapper);
            if (registryId) {
                _registryById.delete(registryId);
            }
        },

        /**
         * Focuses the input element.
         */
        focus() {
            input.focus();
        },

        /**
         * Subscribes to value changes and returns the function that unsubscribes.
         * @param {(value: string) => void} fn
         * @returns {() => void}
         */
        subscribe(fn) {
            subscribers.push(fn);
            return () => {
                const idx = subscribers.indexOf(fn);
                if (idx >= 0) {
                    subscribers.splice(idx, 1);
                }
            };
        },

        /**
         * Returns the combobox wrapper element.
         * @returns {HTMLElement}
         */
        getElement() {
            return wrapper;
        },

        /**
         * Opens the dropdown menu.
         */
        open() {
            setOpen(true);
        },

        /**
         * Closes the dropdown menu.
         */
        close() {
            setOpen(false);
        },

        /**
         * Toggles the dropdown menu.
         */
        toggle() {
            setOpen(!isOpen);
        },

        /**
         * Sets the footer toggle's checked state without running its action.
         *
         * @param {boolean} checked
         */
        setFooterToggle(checked) {
            setFooterToggle(checked);
        },
    };

    _registryByElement.set(container, api);
    _registryByElement.set(wrapper, api);
    if (registryId) {
        _registryById.set(registryId, api);
    }

    return api;
}

// Option maintenance.

/**
 * Adds one option, or relabels it when its value is already listed.
 *
 * It serves a combobox whose options the server rendered before something was created or
 * renamed. The list keeps the shape the server gave it: the first `pinnedLeading` options
 * stay where they are, such as a leading "New preset" or "None", and the rest stay sorted by
 * label, so the entry does not move the next time the page is fetched.
 *
 * @param {ComboboxApi | null} combo  does nothing when the combobox is not on screen
 * @param {ComboboxOption} option
 * @param {{select?: boolean, pinnedLeading?: number}} [opts]  `select` makes the option the
 *   value, and leaving it off keeps the current selection, which a multi-select list needs.
 */
export function upsertComboboxOption(combo, option, opts = {}) {
    if (!combo) {
        return;
    }
    const options = combo.getOptions();
    const at = options.findIndex((existing) => existing.value === option.value);
    if (at >= 0) {
        options[at] = {...options[at], ...option};
    } else {
        options.push(option);
    }
    const pinnedLeading = opts.pinnedLeading ?? 0;
    const sorted = [
        ...options.slice(0, pinnedLeading),
        ...options.slice(pinnedLeading).sort((a, b) => a.label.localeCompare(b.label, undefined, {sensitivity: "base"})),
    ];
    combo.setOptions(sorted, opts.select ? option.value : undefined);
}

// Automatic initialization from the data attributes.

/**
 * The options several comboboxes share, keyed by the element that holds them in its
 * `data-combo-options`, so a dialog that offers one long list in each of its rows draws the list
 * once and reads it once.
 * @type {WeakMap<Element, ComboboxOption[]>}
 */
const sharedOptionsByHolder = new WeakMap();

/**
 * The options of the element with this id, or null when there is no such element.
 * @param {string} id
 * @returns {ComboboxOption[]|null}
 */
function sharedOptions(id) {
    const holder = document.getElementById(id);
    if (!holder) {
        return null;
    }
    let options = sharedOptionsByHolder.get(holder);
    if (options === undefined) {
        try {
            const parsed = JSON.parse(holder.getAttribute("data-combo-options") || "[]");
            options = Array.isArray(parsed) ? parsed : [];
        } catch {
            options = [];
        }
        sharedOptionsByHolder.set(holder, options);
    }
    return options;
}

/**
 * What `data-combo` holds.
 *
 * @typedef {{
 *   name?: string,
 *   options?: Array<{value: string, label: string, optClass?: string, badge?: string, icon?: string | ComboboxImageIcon, iconTitle?: string, title?: string, description?: string}>,
 *   defaultValues?: string[],
 *   value?: string | string[],
 *   className?: string,
 *   multiSelect?: boolean,
 *   checkmark?: boolean,
 *   closeOnSelect?: boolean,
 *   separators?: string[],
 *   footerButton?: {label: string, icon?: string, action?: string, href?: string} | null,
 *   footerToggle?: {label: string, checked: boolean, action: string, title?: string} | null,
 *   icon?: string,
 *   title?: string,
 *   clearValue?: string,
 *   allValue?: string,
 *   neutralValue?: string,
 *   placeholder?: string,
 *   ariaLabel?: string,
 *   allowFreeText?: boolean,
 *   buttonLabel?: {primary: string, secondary: string, tooltip?: string} | null,
 *   searchable?: boolean,
 *   searchAbove?: number,
 *   searchPlaceholder?: string,
 *   note?: ComboboxNote | null,
 *   changeEvent?: boolean,
 *   disabled?: boolean,
 *   form?: string,
 *   optionsFrom?: string,
 *   openAt?: string,
 *   rests?: boolean,
 * }} AutoComboboxConfig
 */

/**
 * The config a container names, with its options, or null when it names none that reads.
 *
 * @param {Element} el
 * @returns {AutoComboboxConfig|null}
 */
function autoConfig(el) {
    const reference = el.getAttribute("data-combo-ref");
    const raw = reference
        ? (document.getElementById(reference)?.textContent || "{}")
        : ((/** @type {HTMLElement} */ (el)).getAttribute("data-combo") || "{}");
    /** @type {AutoComboboxConfig} */
    let cfg;
    try {
        cfg = JSON.parse(raw);
    } catch {
        return null;
    }
    if (!cfg.options && cfg.optionsFrom) {
        cfg.options = sharedOptions(cfg.optionsFrom) ?? undefined;
    }
    return cfg.options ? cfg : null;
}

/**
 * Builds the combobox of a container from its config.
 *
 * @param {Element} el
 * @param {AutoComboboxConfig} cfg
 * @returns {ComboboxApi}
 */
function buildAuto(el, cfg) {
    return createComboBox({
        container: /** @type {HTMLElement} */ (el),
        options: cfg.options || [],
        selectedValue: cfg.value || "",
        name: cfg.name || "",
        className: cfg.className || "",
        registryId: el.id || undefined,
        multiSelect: cfg.multiSelect || false,
        checkmark: cfg.checkmark || false,
        closeOnSelect: cfg.closeOnSelect,
        separators: cfg.separators || [],
        footerButton: cfg.footerButton || null,
        footerToggle: cfg.footerToggle || null,
        icon: cfg.icon || "",
        title: cfg.title || "",
        clearValue: cfg.clearValue || "",
        allValue: cfg.allValue || "",
        neutralValue: cfg.neutralValue || "",
        placeholder: cfg.placeholder || "",
        ariaLabel: cfg.ariaLabel || "",
        allowFreeText: cfg.allowFreeText || false,
        buttonLabel: cfg.buttonLabel || null,
        searchable: cfg.searchable || false,
        searchAbove: cfg.searchAbove || 0,
        searchPlaceholder: cfg.searchPlaceholder || "Search",
        note: cfg.note || null,
        defaultValues: Array.isArray(cfg.defaultValues) ? cfg.defaultValues : null,
        changeEvent: cfg.changeEvent || false,
        disabled: cfg.disabled || false,
        form: cfg.form || "",
        openAt: cfg.openAt || "",
    });
}

/**
 * Draws a container's combobox at rest.
 *
 * @param {Element} el
 * @param {AutoComboboxConfig} cfg
 */
function drawAtRest(el, cfg) {
    el.innerHTML = restingComboboxHtml({
        options: cfg.options ?? [],
        value: String(cfg.value ?? ""),
        className: cfg.className ?? "",
        placeholder: cfg.placeholder ?? "",
        ariaLabel: cfg.ariaLabel ?? "",
        name: cfg.name ?? "",
    });
    bindRestingComboboxes(document.body, (host) => {
        const config = autoConfig(host);
        return config === null ? null : buildAuto(host, config);
    });
}

/**
 * Gives a container's combobox at rest the value its config holds now, once an answer changed it.
 *
 * @param {Element} el
 * @returns {boolean} false when the container's combobox is not at rest
 */
export function followConfigAtRest(el) {
    const cfg = autoConfig(el);
    const value = String(cfg?.value ?? "");
    return cfg !== null && setRestingValue(el, value, cfg.options?.find((option) => option.value === value)?.label ?? "");
}

/**
 * Initializes every [data-combo] element that does not hold its combobox yet.
 *
 * A config names its options in `options`, or in `optionsFrom` the id of an element whose
 * `data-combo-options` holds them for every combobox that names it.
 *
 * A config that says `rests` draws the closed control alone, and its list is built on its first use,
 * for a dialog with a list in each of hundreds of rows, see `app/resting-combobox`.
 *
 * The built combobox is the guard, not the `.combo-initialized` class. HTMX gives a swapped
 * element with a matching id the old element's class until it settles, so at `afterSwap` a
 * fresh, empty container still reads as initialized. Calling it again is safe.
 */
export function initComboboxAuto() {
    document.querySelectorAll("[data-combo], [data-combo-ref]").forEach(/** @param {Element} el */ function (el) {
        el.classList.add("combo-initialized");
        if (el.querySelector(":scope > .combobox:is([data-combobox], [data-combobox-rest])")) {
            return;
        }
        const cfg = autoConfig(el);
        if (cfg?.rests) {
            drawAtRest(el, cfg);
        } else if (cfg !== null) {
            buildAuto(el, cfg);
        }
    });
}
