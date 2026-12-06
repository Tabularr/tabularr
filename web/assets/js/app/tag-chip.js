/**
 * The browser-side twin of `App\Web\Presenters\TitleTagChip`.
 *
 * Two languages render this chip. The server renders everything already on the page, and
 * this module renders the tag modal's live preview, the import list and the token picker.
 * The two builders emit the same HTML byte for byte, which one PHPUnit test and one Vitest
 * test prove by reading the same fixtures in tests/Fixtures/title-tag-chip-parity.json.
 *
 * The look lives in web/assets/css/app/tag-chip.css. Nothing else spells `title-tag-chip`
 * out, and a source guard enforces that.
 */

import {colorCssValue, colorFillCssValue} from "app/color-picker";
import {iconClasses} from "app/icons";
import {nameHtml} from "app/core";

/**
 * @typedef {Object} TagChipSpec
 * @property {string} label
 * @property {string} [color]      the stored color, which is a `style-*` token or a hex value
 * @property {string} [icon]       a FontAwesome glyph class from the tag's stored icon
 * @property {string} [href]       present for an anchor carrying data-temp-filter
 * @property {boolean} [automatic] owned by a rule or a mapping, so it carries the wand
 * @property {string} [tooltip]
 * @property {string} [extraClass]
 */

/** The class every chip carries, which a reader of the markup finds chips by. */
export const TAG_CHIP_CLASS = "title-tag-chip";

/** The dot that shows a colored tag's color when it has no icon. */
const DOT = '<span class="title-tag-chip-dot" aria-hidden="true"></span>';

/** The automatic marker, which says the tag came from a rule or a mapping. */
const AUTOMATIC_GLYPH =
    `<i class="${iconClasses("automatic-rule")} title-tag-chip-auto" aria-hidden="true"></i>`;

/**
 * PHP's `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`, to the byte.
 *
 * It is not `escapeHtml()` from app/core, which writes `&#39;` where PHP writes `&#039;`, and
 * this module exists so the two renderers produce the same string.
 *
 * @param {string} value
 * @returns {string}
 */
function esc(value) {
    return String(value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

/**
 * The chip's leading glyph: the icon, else the dot for a colored tag, else nothing.
 * @param {string|undefined} icon
 * @param {string} color the resolved color, "" when the tag has none
 * @returns {string}
 */
function leadHtml(icon, color) {
    const glyph = String(icon || "").trim();
    if (glyph !== "") {
        return `<i class="fa-solid ${esc(glyph)}" aria-hidden="true"></i>`;
    }

    return color === "" ? "" : DOT;
}

/**
 * One tag's chip, as markup.
 *
 * The attribute order is fixed rather than incidental, because it is half of what the parity
 * test compares.
 *
 * @param {TagChipSpec} spec
 * @returns {string}
 */
export function tagChipHtml(spec) {
    const href = typeof spec.href === "string" && spec.href !== "" ? spec.href : null;
    const tag = href === null ? "span" : "a";
    const automatic = spec.automatic === true;
    const tooltip = String(spec.tooltip || "");
    const color = colorCssValue(String(spec.color || ""));
    const fill = colorFillCssValue(String(spec.color || ""));

    let classes = TAG_CHIP_CLASS;
    if (automatic) {
        classes += " is-automatic";
    }
    if (spec.extraClass) {
        classes += ` ${spec.extraClass}`;
    }

    let html = `<${tag} class="${esc(classes)}"`;
    if (href !== null) {
        html += ` href="${esc(href)}" data-temp-filter`;
    }
    if (tooltip !== "") {
        html += ` data-tooltip="${esc(tooltip)}"`;
    }
    if (color !== "") {
        html += ` style="${esc(`--title-tag-color:${color}${fill === "" ? "" : `;--title-tag-fill:${fill}`}`)}"`;
    }

    // The name is isolated, so a right-to-left tag keeps a number after it on its side. The
    // apostrophe is written as PHP's ViewEscape writes it, so the two chips stay alike.
    const label = `<span class="title-tag-chip-label">${nameHtml(spec.label).replaceAll("&#39;", "&#039;")}</span>`;

    return `${html}>${leadHtml(spec.icon, color)}${label}${automatic ? AUTOMATIC_GLYPH : ""}</${tag}>`;
}

/**
 * The same chip as an element.
 * @param {TagChipSpec} spec
 * @returns {HTMLElement}
 */
export function buildTagChip(spec) {
    return elementFromHtml(tagChipHtml(spec));
}

/** @param {string} html @returns {HTMLElement} */
function elementFromHtml(html) {
    const holder = document.createElement("div");
    holder.innerHTML = html;

    return /** @type {HTMLElement} */ (holder.firstElementChild);
}

/**
 * Paints an element something else built as this tag's chip.
 *
 * The token picker's tokens come from the shared builder toolkit, so they cannot be replaced
 * whole, and they still carry the same class, the same custom properties and the same icon or
 * dot, which is what this applies. A token ends in its remove control, so it is the removable
 * chip.
 *
 * @param {HTMLElement} element
 * @param {{color?: string, icon?: string}} spec
 * @param {Element|null} [before] where the icon goes, which defaults to the first child
 */
export function decorateTagChip(element, spec, before) {
    element.classList.add(TAG_CHIP_CLASS, "title-tag-chip--removable");
    const color = colorCssValue(String(spec?.color || ""));
    const fill = colorFillCssValue(String(spec?.color || ""));
    if (color !== "") {
        element.style.setProperty("--title-tag-color", color);
    }
    if (fill !== "") {
        element.style.setProperty("--title-tag-fill", fill);
    }
    const lead = leadHtml(spec?.icon, color);
    if (lead !== "") {
        element.insertBefore(elementFromHtml(lead), before ?? element.firstChild);
    }
}
