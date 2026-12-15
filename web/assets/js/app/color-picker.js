/**
 * Shared color picker: the swatch palette, the popover, and the rules that turn a stored
 * color into a CSS value.
 *
 * The Style Preset Builder and the Title Tag editor accept theme tokens, hex values, and
 * standard CSS color names. Theme tokens adapt to the selected theme.
 *
 * The markup vocabulary, whose styles live in color-picker.css, is `.color-trigger` for the
 * button that opens the popover, `.color-popover` for the panel, which is `hidden` when
 * closed, `.color-options` for what it offers, and `.color-hex-row` for the `.color-hex-input`
 * and the `.color-reset`. The options are two grids of `.color-swatch` buttons, each under a
 * `.color-group-label`, or a list of `.color-choice` rows.
 *
 * The reposition-on-modal-drag handler is registered once here, for every popover on the
 * page. An open popover is a menu on app/menu-controller, so an outside click or Escape
 * closes it, Escape returns focus to its trigger, and the dialog around it stays open.
 */

import {escapeHtml} from "app/core";
import {pinPopoverToAnchor} from "app/popover-anchor";
import CSS_NAMED_COLORS from "app/css-named-colors";
import {openMenu} from "app/menu-controller";

/**
 * The palette. Every entry is a `--style-*` token defined in each theme, so a swatch means
 * "red" rather than one specific shade of red.
 * @type {string[]}
 */
export const COLOR_SWATCHES = [
    "style-red", "style-orange", "style-amber", "style-yellow", "style-lime",
    "style-green", "style-teal", "style-cyan", "style-blue", "style-indigo",
    "style-purple", "style-violet", "style-pink", "style-rose", "style-coral",
    "style-slate", "style-gray", "style-brown", "style-white", "style-black",
];

/**
 * The other theme colors a stored color can name, as `StoredColor::THEME_TOKENS` lists them.
 * @type {string[]}
 */
export const COLOR_THEME_TOKENS = [
    "text", "text-emphasis", "text-muted", "contrast",
    "accent", "accent-text", "accent2", "accent2-icon",
    "success", "success-text", "info", "info-text",
    "warning", "warning-text", "warning-icon", "danger", "danger-text", "neutral", "neutral-text",
];

/**
 * The name a person reads for each theme color, where a palette color shows its own name such
 * as "red". Each name says the hue the color has in both themes, and in brackets how it differs
 * from the palette color of that hue or what the theme uses it for, so a scale's middle stop reads
 * "amber (deeper)" rather than `warning-icon`. A person may type the name or the token.
 * @type {Readonly<Record<string, string>>}
 */
const THEME_COLOR_NAMES = Object.freeze({
    "text": "text (plain)",
    "text-emphasis": "text (strong)",
    "text-muted": "text (muted)",
    "contrast": "black or white",
    "accent": "teal (accent)",
    "accent-text": "teal (accent text)",
    "accent2": "gold (accent)",
    "accent2-icon": "gold (deeper)",
    "success": "teal (success)",
    "success-text": "teal (success text)",
    "info": "blue (info)",
    "info-text": "blue (info text)",
    "warning": "amber (warning)",
    "warning-text": "amber (warning text)",
    "warning-icon": "amber (deeper)",
    "danger": "red (danger)",
    "danger-text": "red (danger text)",
    "neutral": "gray (neutral)",
    "neutral-text": "gray (neutral text)",
});

/** @type {Map<string, string>} each theme color's name, in lowercase, to its token */
const THEME_COLOR_BY_NAME = new Map(Object.entries(THEME_COLOR_NAMES).map(([token, name]) => [name, token]));

/**
 * The colors that look the same in every theme, with their names.
 * @type {ReadonlyArray<[string, string]>}
 */
const FIXED_SWATCHES = [["#ffffff", "White"], ["#000000", "Black"]];

/** @type {Set<string>} */
const SWATCH_SET = new Set(COLOR_SWATCHES);

/** @type {Set<string>} */
const TOKEN_SET = new Set([...COLOR_SWATCHES, ...COLOR_THEME_TOKENS]);

/**
 * Resolves a stored color to a value CSS can consume, as `StoredColor::css()` does in PHP.
 *
 * Hex values and CSS color names pass through, and a token becomes `var(--name)`. Text that is
 * no color is "", so it never becomes a declaration.
 *
 * @param {string} value stored color such as "style-red", "#7c3aed", or "aquamarine"
 * @returns {string} "" when unset or no color
 */
export function colorCssValue(value) {
    const raw = String(value || "").trim();
    if (!isCompleteColor(raw)) {
        return "";
    }
    if (raw.startsWith("#")) {
        return raw;
    }
    return TOKEN_SET.has(raw) ? `var(--${raw})` : raw.toLowerCase();
}

/**
 * The color space two stored colors mix in, as `StoredColor::mixSpace()` picks it in PHP. A gray
 * has no hue, and an older browser gives it one in oklch.
 *
 * @param {string} one
 * @param {string} other
 * @returns {"oklab"|"oklch"}
 */
export function mixSpace(one, other) {
    return isGray(one) || isGray(other) ? "oklab" : "oklch";
}

/** @param {string} value */
function isGray(value) {
    const raw = String(value || "").trim().toLowerCase();
    if (["style-white", "style-gray", "style-black"].includes(raw)) {
        return true;
    }
    const hex = Object.hasOwn(CSS_NAMED_COLORS, raw) ? CSS_NAMED_COLORS[raw].toLowerCase() : raw;

    return /^#(?:([0-9a-f])\1\1[0-9a-f]?|([0-9a-f]{2})\2\2(?:[0-9a-f]{2})?)$/.test(hex);
}

/**
 * Resolves a stored color to the CSS of a row's text, as `StoredColor::textCss()` does in PHP. A
 * palette color has a token of its own for it.
 *
 * @param {string} value stored color
 * @returns {string} "" when unset or no color
 */
export function textCssValue(value) {
    const raw = String(value || "").trim();

    return SWATCH_SET.has(raw) ? `var(--${raw}-text)` : colorCssValue(raw);
}

/**
 * Resolves a stored color to the fill of a Colorful chip, for `--title-tag-fill`.
 *
 * It mirrors `TitleTag::cssFill()` in PHP. Only a palette token has a fill of its own, such as
 * `--title-tag-red-fill`, and any other color is "" because tag-chip.css derives its fill.
 *
 * @param {string} value stored color such as "style-red"
 * @returns {string} "" when the color is not a palette token
 */
export function colorFillCssValue(value) {
    const raw = String(value || "").trim();

    return SWATCH_SET.has(raw) ? `var(--title-tag-${raw.slice("style-".length)}-fill)` : "";
}

/**
 * Resolves a fill color to a pill's background, as `StyleDecoration::fillCssValue()` does in
 * PHP. A palette color has a soft and a solid fill of its own in each theme. Any other color's
 * soft fill is derived at the theme's lightness and at most its chroma. A Colorful title tag
 * has paler fills of its own, which `colorFillCssValue()` names.
 *
 * @param {string} value stored color
 * @param {boolean} [soft]
 * @returns {string} "" when unset
 */
export function fillCssValue(value, soft = false) {
    const color = String(value || "").trim();
    if (!isCompleteColor(color)) {
        return "";
    }
    if (soft) {
        return SWATCH_SET.has(color)
            ? `var(--${color}-fill)`
            : `oklch(from ${colorCssValue(color)} var(--style-soft-fill-l) min(c, var(--style-soft-fill-c)) h)`;
    }

    return SWATCH_SET.has(color) ? `var(--${color}-solid)` : colorCssValue(color);
}

/**
 * Returns a readable foreground for a fill: the theme's text on a soft one, and white or black
 * on a solid one, as `StyleDecoration::fillInkCssValue()` does in PHP.
 *
 * A theme color such as `text` is dark in one theme and light in another, so the browser
 * chooses its ink from the lightness it has there, at the 0.56 where white and black read
 * equally well on a gray. A hex color that lets most of the row through, with an alpha under a
 * half, takes the row's own text.
 *
 * @param {string} value stored color
 * @param {boolean} [soft]
 * @returns {string} "" when unset
 */
export function fillInkCssValue(value, soft = false) {
    const color = String(value || "").trim();
    if (!isCompleteColor(color)) {
        return "";
    }
    if (soft) {
        return "var(--text-emphasis)";
    }
    if (SWATCH_SET.has(color)) {
        return `var(--${color}-content)`;
    }
    if (TOKEN_SET.has(color)) {
        return `oklch(from var(--${color}) calc((0.56 - l) * 1000) 0 0)`;
    }

    const name = color.toLowerCase();
    const namedHex = Object.hasOwn(CSS_NAMED_COLORS, name) ? CSS_NAMED_COLORS[name] : "";
    let hex = color.startsWith("#") ? color.slice(1) : namedHex.slice(1);
    if (hex === "") {
        return "#000000";
    }
    if (/^[0-9a-f]{3,4}$/i.test(hex)) {
        hex = [...hex].map((digit) => digit + digit).join("");
    }
    if (!/^(?:[0-9a-f]{6}|[0-9a-f]{8})$/i.test(hex)) {
        return "#000000";
    }
    if (hex.length === 8 && parseInt(hex.slice(6), 16) / 255 < 0.5) {
        return "var(--text-emphasis)";
    }

    const channels = [0, 2, 4].map((offset) => {
        const channel = parseInt(hex.slice(offset, offset + 2), 16) / 255;
        return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });
    const luminance = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
    return luminance < 0.179 ? "#ffffff" : "#000000";
}

/**
 * Returns the readable name of a stored color: a palette token without its prefix, the name
 * of a theme color, or the hex or CSS name as it is stored.
 * @param {string} value
 * @returns {string}
 */
export function colorLabel(value) {
    const raw = String(value || "").trim();
    if (Object.hasOwn(THEME_COLOR_NAMES, raw)) {
        return THEME_COLOR_NAMES[raw];
    }
    return raw.startsWith("style-") ? raw.slice(6) : raw;
}

/**
 * Normalizes free text into a stored color.
 *
 * Bare palette names and the names of theme colors, which `colorLabel()` shows, become their
 * tokens. CSS color names become lowercase. Hex values and incomplete input stay unchanged
 * while the user types, and nothing draws one before it is whole.
 * @param {string} value
 * @param {boolean} [palette] false where only fixed colors are offered, so a name is its CSS color
 * @returns {string}
 */
export function normalizeColor(value, palette = true) {
    const raw = String(value || "").trim();
    if (raw === "" || raw.startsWith("#") || raw.startsWith("style-")) {
        return raw;
    }
    const name = raw.toLowerCase();
    const prefixed = `style-${name}`;
    if (palette && SWATCH_SET.has(prefixed)) {
        return prefixed;
    }
    if (palette && THEME_COLOR_BY_NAME.has(name)) {
        return /** @type {string} */ (THEME_COLOR_BY_NAME.get(name));
    }
    return Object.hasOwn(CSS_NAMED_COLORS, name) ? name : raw;
}

/** Whether a stored color changes with the theme, as every token does. @param {string} value */
export function isAdaptiveColor(value) {
    return TOKEN_SET.has(String(value || "").trim());
}

/**
 * Whether a value is a color, rather than one still being typed or other text.
 *
 * @param {string} value
 * @returns {boolean}
 */
export function isCompleteColor(value) {
    const raw = String(value || "").trim();

    return TOKEN_SET.has(raw)
        || Object.hasOwn(CSS_NAMED_COLORS, raw.toLowerCase())
        || /^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(raw);
}

/**
 * One spelling per color, so `white`, `#fff`, and `#ffffff` mark the same swatch.
 * @param {string} value
 * @returns {string}
 */
function colorKey(value) {
    const raw = String(value || "").trim().toLowerCase();
    const named = Object.hasOwn(CSS_NAMED_COLORS, raw) ? CSS_NAMED_COLORS[raw].toLowerCase() : raw;

    return /^#[0-9a-f]{3}$/.test(named) ? "#" + [...named.slice(1)].map((digit) => digit + digit).join("") : named;
}

/** @param {Record<string, string>} [dataAttrs] */
function dataAttributesHtml(dataAttrs) {
    return Object.entries(dataAttrs || {})
        .map(([key, value]) => ` data-${escapeHtml(key)}="${escapeHtml(value)}"`)
        .join("");
}

/**
 * Renders the two labeled grids: the palette, which adapts to the theme, and the colors that
 * stay the same in every theme.
 *
 * Soft draws the palette's soft fills, which white, gray, and black share, so it lists gray
 * alone and no fixed colors.
 *
 * @param {string} current currently stored color, for the selected ring
 * @param {Record<string, string>} [dataAttrs] extra data-* attributes per swatch
 * @param {""|"text"|"soft"|"solid"} [shade] how the swatches are drawn, "" for the color itself
 * @returns {string}
 */
export function renderColorSwatches(current, dataAttrs, shade = "") {
    const extra = dataAttributesHtml(dataAttrs);
    const soft = shade === "soft";
    const selectedKey = soft && ["style-white", "style-black"].includes(current) ? "style-gray" : colorKey(current);
    const swatch = (/** @type {string} */ color, /** @type {string} */ name) => {
        const selected = selectedKey === color;
        const background = shade === "" ? colorCssValue(color) : shade === "text" ? textCssValue(color) : fillCssValue(color, soft);
        return `<button class="color-swatch${selected ? " is-selected" : ""}" type="button"`
            + ` data-color="${color}"${extra}`
            + ` data-tooltip="${escapeHtml(name)}" aria-label="${escapeHtml(name)}" aria-pressed="${selected}"`
            + ` style="background:${background}"></button>`;
    };
    const group = (/** @type {string} */ label, /** @type {string} */ swatches) => `<div class="color-group-label">${label}</div>`
        + `<div class="color-swatches" role="group" aria-label="${label}">${swatches}</div>`;
    const palette = soft ? COLOR_SWATCHES.filter((color) => color !== "style-white" && color !== "style-black") : COLOR_SWATCHES;

    return group("Adapts to the Theme", palette.map((color) => swatch(color, colorLabel(color))).join(""))
        + (soft ? "" : group("Same in Every Theme", FIXED_SWATCHES.map(([color, name]) => swatch(color, name)).join("")));
}

/**
 * Renders the choices of a text or icon on a filled pill, where a color that adapts to the
 * theme rather than to the fill is not offered. Automatic is the empty color.
 *
 * @param {string} current currently stored color
 * @param {Record<string, string>} [dataAttrs] extra data-* attributes per choice
 * @returns {string}
 */
export function renderColorChoices(current, dataAttrs) {
    const extra = dataAttributesHtml(dataAttrs);
    const choices = [["", "Automatic"], ...FIXED_SWATCHES].map(([color, name]) => {
        const selected = colorKey(current) === color;
        return `<button class="menu-item color-choice${selected ? " is-selected" : ""}" type="button"`
            + ` data-color="${color}"${extra} aria-pressed="${selected}">`
            + `<span class="color-choice-dot${color === "" ? " color-choice-dot--automatic" : ""}" aria-hidden="true"`
            + `${color === "" ? "" : ` style="background:${color}"`}></span>${name}</button>`;
    });

    return `<div class="color-choices" role="group" aria-label="Color">${choices.join("")}</div>`;
}

/**
 * Moves the selected mark to a color's swatch or choice, if it is offered.
 * @param {Element} root
 * @param {string} color
 */
export function markSelectedColor(root, color) {
    // Soft lists gray for white and black too.
    const soft = ["style-white", "style-black"].includes(color) && !root.querySelector('[data-color="style-white"]');
    const key = soft ? "style-gray" : colorKey(color);
    root.querySelectorAll("[data-color]").forEach((option) => {
        const selected = option.getAttribute("data-color") === key;
        option.classList.toggle("is-selected", selected);
        option.setAttribute("aria-pressed", String(selected));
    });
}

/**
 * Renders a complete popover body: the options, the hex input and the reset button.
 *
 * The options are left empty, and `bindColorPopover().refresh()` fills them on every open, so
 * the selected ring shows the value at that moment.
 * @returns {string}
 */
export function renderColorPopoverBody() {
    return '<div class="color-options"></div>'
        + '<div class="color-hex-row">'
        + '<input class="color-hex-input" type="text" placeholder="Color" aria-label="Color name or hex value" autocomplete="off" spellcheck="false">'
        + '<button class="btn color-reset" type="button" data-action="reset-color"'
        + ' data-tooltip="Clear the color">&times;</button>'
        + "</div>";
}

/**
 * Wires a popover element for swatch clicks, hex typing and reset.
 *
 * The picker holds no value of its own. `getValue` is asked for the current color on every
 * open, so a caller that rerenders its rows underneath stays in step with the swatch
 * highlight.
 *
 * @param {{
 *   popover: HTMLElement,
 *   getValue: () => string,
 *   onChange: (color: string) => void,
 *   swatchData?: () => Record<string, string>,
 *   closeOnPick?: boolean,
 * }} options
 * @returns {{open: (trigger: HTMLElement) => void, close: () => void, refresh: () => void}}
 */
export function bindColorPopover(options) {
    const {popover, getValue, onChange} = options;
    const closeOnPick = options.closeOnPick !== false;

    const swatches = /** @type {HTMLElement|null} */ (popover.querySelector(".color-options"));
    const hexInput = /** @type {HTMLInputElement|null} */ (popover.querySelector(".color-hex-input"));
    const resetBtn = popover.querySelector('[data-action="reset-color"]');

    function refresh() {
        const current = String(getValue() || "");
        if (swatches) {
            swatches.innerHTML = renderColorSwatches(current, options.swatchData?.());
        }
        if (hexInput) {
            hexInput.value = colorLabel(current);
        }
    }

    swatches?.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest(".color-swatch") : null;
        if (!button) {
            return;
        }
        const color = String(/** @type {HTMLElement} */ (button).dataset.color || "");
        onChange(color);
        if (hexInput) {
            hexInput.value = colorLabel(color);
        }
        markSelectedColor(swatches, color);
        if (closeOnPick) {
            hideColorPopover(popover);
        }
    });

    hexInput?.addEventListener("input", () => {
        const color = normalizeColor(hexInput.value);
        onChange(color);
        if (swatches) {
            markSelectedColor(swatches, color);
        }
    });

    resetBtn?.addEventListener("click", () => {
        onChange("");
        if (hexInput) {
            hexInput.value = "";
        }
        if (swatches) {
            markSelectedColor(swatches, "");
        }
        hideColorPopover(popover);
    });

    return {
        open(trigger) {
            closeColorPopovers(popover);
            refresh();
            openColorPopover(trigger, popover);
        },
        close() {
            hideColorPopover(popover);
        },
        refresh,
    };
}

/**
 * Pins the popover to its trigger as a fixed layer, flipping above it when there is not
 * enough room below.
 *
 * The math belongs to app/popover-anchor, because `position: fixed` resolves against the
 * nearest transformed or contained ancestor rather than the viewport, and a draggable modal
 * is one. That module is the one home for rebasing onto it, and the combobox menu and the
 * builder menus go through it too.
 *
 * @param {HTMLElement} trigger
 * @param {HTMLElement} popover
 */
function positionColorPopover(trigger, popover) {
    popover.hidden = false;
    pinPopoverToAnchor(trigger, popover, {zIndex: "9100", maxHeight: 360});
}

/** @type {WeakMap<HTMLElement, import("app/menu-controller").MenuHandle>} */
const openPopovers = new WeakMap();

/**
 * Shows the popover against its trigger under the menu controller, which closes it on an
 * outside click or Escape and closes any other open menu.
 *
 * @param {HTMLElement} trigger
 * @param {HTMLElement} popover
 */
export function openColorPopover(trigger, popover) {
    positionColorPopover(trigger, popover);
    openPopovers.set(popover, openMenu({
        element: popover,
        anchor: trigger,
        dismiss: () => hideColorPopover(popover),
        returnFocus: trigger,
    }));
}

/**
 * Pins an open popover to its trigger again, after its content or its trigger moved.
 *
 * @param {HTMLElement} popover
 */
export function repositionColorPopover(popover) {
    const triggerSelector = popover.dataset.colorTrigger || "";
    const trigger = triggerSelector
        ? /** @type {HTMLElement | null} */ (document.querySelector(triggerSelector))
        : null;
    if (!popover.hidden && trigger) {
        positionColorPopover(trigger, popover);
    }
}

/**
 * Hides one popover and releases it from the menu controller.
 *
 * @param {HTMLElement} popover
 */
function hideColorPopover(popover) {
    popover.hidden = true;
    openPopovers.get(popover)?.release();
    openPopovers.delete(popover);
}

/**
 * Hides every open color popover.
 * @param {HTMLElement} [except]
 */
export function closeColorPopovers(except) {
    document.querySelectorAll(".color-popover").forEach((node) => {
        const popover = /** @type {HTMLElement} */ (node);
        if (popover !== except) {
            hideColorPopover(popover);
        }
    });
}

// Page-level behavior, registered once.

// Keep an open popover pinned to its trigger while its modal is dragged, so it does not
// drift until the next scroll or resize.
window.addEventListener("modaloffsetchange", () => {
    document.querySelectorAll(".color-popover").forEach((node) => {
        repositionColorPopover(/** @type {HTMLElement} */ (node));
    });
});
