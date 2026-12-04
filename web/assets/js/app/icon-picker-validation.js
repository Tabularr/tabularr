/** Validation for an icon specification entered by hand. */

import {isFontAwesomeSolidIcon} from "app/font-awesome-icons";
import {automaticIcon} from "app/automatic-icons";
import {ICONIFY_PREFIXES} from "app/icon-picker-iconify";

const COLOR_SUFFIX = /-#[0-9a-f]{3,8}$/i;
const BARE_HEX_SUFFIX = /#[0-9a-f]{3,8}$/i;
const SAFE_NAME = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const STORED_COLOR_SUFFIX = /-#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i;
const CATALOG_NAME = /^[a-z0-9][a-z0-9._-]{0,63}$/;
// What one visible character holds, as `VisibleText::isOneCharacter()` reads it in PHP.
const HIDDEN_CHARACTER = /[\p{Cc}\u00AD\u061C\u115F\u1160\u180E\u200B\u200E\u200F\u2028-\u202E\u2060-\u206F\u2800\u3164\uFEFF\uFFA0]/u;
const VISIBLE_CHARACTER = /[\p{L}\p{N}\p{P}\p{S}]/u;
const MAX_CHARACTER_BYTES = 64;
const MARK_STACK = /\p{M}{4}/u;
const FONT_AWESOME_PREFIXES = new Set(["fa-", "fa-solid-"]);

export const ICON_COLOR_SUFFIX_ERROR =
    "A trailing -#hex color on the icon name is not supported. Set the color with the color control instead.";

export const FONT_AWESOME_ONLY_ERROR =
    "This picker only accepts Font Awesome Free solid classes such as fa-shield. Other icon families are available in the style preset builder.";

export const FONT_AWESOME_CLASS_ERROR =
    "Enter a Font Awesome Free solid class such as fa-shield.";

export const STYLE_SPEC_ERROR =
    "Enter a supported symbol, shell icon, Font Awesome icon, or icon-library name.";

/** @param {string} value @returns {boolean} */
function isSingleGrapheme(value) {
    if (value === "" || new TextEncoder().encode(value).length > MAX_CHARACTER_BYTES || HIDDEN_CHARACTER.test(value) || !VISIBLE_CHARACTER.test(value) || MARK_STACK.test(value)) {
        return false;
    }
    if (typeof Intl.Segmenter === "function") {
        return Array.from(new Intl.Segmenter(undefined, {granularity: "grapheme"}).segment(value)).length === 1;
    }
    return Array.from(value).length === 1;
}

/**
 * Says whether the value carries a `name-#rrggbb` color suffix or a bare trailing hex.
 *
 * A file-type icon stores that shape. A style decoration, a tag and a favorite reject it,
 * because each has a color control of its own.
 *
 * @param {string} value
 * @returns {boolean}
 */
export function hasIconColorSuffix(value) {
    const spec = value.trim();
    return COLOR_SUFFIX.test(spec) || BARE_HEX_SUFFIX.test(spec);
}

/**
 * Says whether the value belongs to a style-builder family this Font Awesome picker does not
 * accept, such as an Iconify prefix, a shell icon or a UTF glyph.
 *
 * @param {string} value
 * @returns {boolean}
 */
export function isOtherIconFamilySpec(value) {
    const spec = value.trim();
    if (spec.startsWith("utf:") || spec.startsWith("sh-") || spec.startsWith("auto:")) {
        return true;
    }
    return ICONIFY_PREFIXES.some(function (prefix) {
        return !FONT_AWESOME_PREFIXES.has(prefix) && spec.startsWith(prefix);
    });
}

/**
 * Says whether the value is an icon format the style renderer understands.
 *
 * A trailing hex suffix is not one of them, because the icon color is a separate control.
 *
 * @param {string} value
 * @returns {boolean}
 */
export function isValidStyleIconSpec(value) {
    const spec = value.trim();
    if (spec === "" || hasIconColorSuffix(spec)) {
        return false;
    }
    if (spec.startsWith("utf:")) {
        return isSingleGrapheme(spec.slice(4));
    }
    if (spec.startsWith("auto:")) {
        return automaticIcon(spec) !== undefined;
    }
    if (spec.startsWith("sh-")) {
        return SAFE_NAME.test(spec.slice(3));
    }
    if (spec.startsWith("fa-")) {
        return isFontAwesomeSolidIcon(spec);
    }
    return ICONIFY_PREFIXES.some(function (prefix) {
        return prefix !== "fa-" && spec.startsWith(prefix) && SAFE_NAME.test(spec.slice(prefix.length));
    });
}

/**
 * Says whether a stored value is an icon the app draws, as `StyleIcon` reads one in PHP.
 *
 * It also takes a Font Awesome name the bundled font lacks, a catalog name with a dot or an
 * underscore, and the color an earlier version stored on a name.
 *
 * @param {*} value
 * @returns {boolean}
 */
export function isDrawableIcon(value) {
    const spec = String(value ?? "").trim();
    if (spec.startsWith("utf:")) {
        return isSingleGrapheme(spec.slice(4));
    }
    if (spec.startsWith("auto:")) {
        return automaticIcon(spec) !== undefined;
    }
    const name = spec.replace(STORED_COLOR_SUFFIX, "");
    if (spec.startsWith("fa-")) {
        return spec.length <= 100 && /^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/.test(name);
    }
    if (spec.startsWith("sh-")) {
        return CATALOG_NAME.test(spec.slice(3)) && !spec.includes("..");
    }
    return !spec.includes("..") && ICONIFY_PREFIXES.some((prefix) => !FONT_AWESOME_PREFIXES.has(prefix)
        && name.startsWith(prefix) && CATALOG_NAME.test(name.slice(prefix.length)));
}

/**
 * Returns the reason the Advanced field cannot commit, or null when the value is usable.
 *
 * @param {string} value
 * @param {"style" | "font-awesome-solid"} profile
 * @returns {string | null}
 */
export function advancedIconError(value, profile) {
    const spec = value.trim();
    if (hasIconColorSuffix(spec)) {
        return ICON_COLOR_SUFFIX_ERROR;
    }
    if (profile === "font-awesome-solid") {
        if (isFontAwesomeSolidIcon(spec)) {
            return null;
        }
        if (isOtherIconFamilySpec(spec)) {
            return FONT_AWESOME_ONLY_ERROR;
        }
        return FONT_AWESOME_CLASS_ERROR;
    }
    return isValidStyleIconSpec(spec) ? null : STYLE_SPEC_ERROR;
}
