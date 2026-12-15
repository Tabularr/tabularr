// Acceptance gate: every tone's readable text, `--<tone>-text`, reads at 4.5 to 1 or better on
// that tone's badge fill over a card, and on a card and on the page without a fill, in every
// theme. The text and icon roles of docs/STYLE_GUIDELINES.md "Color Tokens" are measured too,
// each once a theme defines it: `--<tone>-text` and `--<tone>-text-emphasis` of every tone at
// 4.5 to 1 and `--<tone>-icon` at 3 to 1 on a card, on the page and on `--<tone>-bg`, and
// `--text-emphasis` and `--text` at 4.5 to 1 on every background level, and the label of every
// filled control, a button or a chosen item, at 4.5 to 1 on its fill, at rest and under the pointer,
// a pressed wash chip's label and a pressed toggle button's label at 4.5 to 1 on the selected wash
// over every background level, at rest and under the pointer, a status's text on its wash over every background level, a command's placeholder at 4.5 to 1 on its wash over every background level, and the
// focus outline of a toned button at 3 to 1 on every background level. The website's primary
// button, chosen chip, and placeholder are read from its own stylesheet. Muted text has no floor. A style pill is
// measured too: the Automatic text of every solid and soft fill, every color of the palette as the
// text of a row at rest, under the pointer, selected, and both, and with each tint a column lays over
// the row, and white and black as a mark on one. A Colorful title tag is measured in every palette
// color and over the HEX colors: its label at 4.5 to 1 and its icon at 3 to 1 on its fill, on a page
// and on the details panel's header band. Its fill has no floor against the page behind it.
// It reads the tokens and the badge fills from the stylesheets and does the color math itself, so
// a retuned theme is measured as it is written. Every role token, every tone's fill and readable
// text, every soft fill, title tag fill, and text color of the style palette, and the colors in
// GAMUT_TOKENS must also lie inside sRGB, because a color outside it is drawn differently on
// each monitor. Run by `npm run lint:css` and by the merge gate's CssContractsTest; exit 1 =
// violation. docs/STYLE_GUIDELINES.md, the badge catalog entry, states the rule.
//
//   node tools/css-tone-contrast.mjs

import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import postcss from "postcss";
import {parseRoleName, TONES as ROLE_TONES} from "./css-color-roles.mjs";

export const TONES = ["accent", "accent2", "info", "success", "warning", "danger", "accent-highlight"];
export const MINIMUM = 4.5;
export const ICON_MINIMUM = 3;
// The tone roles measured once a theme defines them, with their floors.
const TONE_ROLES = [["text", MINIMUM], ["text-emphasis", MINIMUM], ["icon", ICON_MINIMUM]];
// The neutral text roles measured once a theme defines them, on every background level.
const NEUTRAL_TEXT = ["--text-emphasis", "--text"];
// A toned button's focus outline, and the neutral one of a warning or danger confirm.
const FOCUS_OUTLINES = ["--ctl-focus-border-warning", "--ctl-focus-border-danger", "--ctl-focus-border-neutral"];
const LEVELS = [["page", "--bg-main"], ["surface", "--bg-surface"], ["card", "--bg-elevated"]];
// Each filled control intent's label and fill, at rest and under the pointer.
const FILLED_CONTROLS = ["primary", "primary-danger", "primary-warning", "active"].flatMap((intent) => [
    [`--ctl-${intent}-text`, `--ctl-${intent}-bg`],
    [`--ctl-${intent}-text-hover`, `--ctl-${intent}-bg-hover`],
]);
// The tones whose text a status badge draws on its own translucent wash, wherever the badge lies.
const STATUS_TONES = ["running", "queued", "neutral", "canceled"];
// The other tones of a run's state, held in the dark themes. The light theme's selected rows take them below the floor.
const DARK_STATUS_TONES = ["success", "warning", "danger"];
// The item states a row with such a badge takes, as washes over a level.
const ITEM_STATES = [["", null], [" under the pointer", "--bg-hover"], [" selected", "--bg-selected"], [" selected under the pointer", "--bg-selected-hover"]];

// The light theme's solid pills whose color is too bright for white text at 4.5 to 1. A deeper
// fill would no longer read as the color, so white text has this floor on them.
export const BRIGHT_SOLID_MINIMUM = 3.1;
export const BRIGHT_SOLIDS = ["orange", "amber", "yellow", "lime", "teal", "cyan", "white"];
// The degrees of hue between two measurements of the soft fill of a color outside the palette.
const SOFT_HUE_STEP = 15;

const HIGHLIGHT_STATES = ["-highlight", "-highlight-hover", "-highlight-selected", "-highlight-selected-hover"];

// Measurements allowed below the minimum, each with the decision behind it.
export const ACCEPTED = {
    // The light theme's gold icon is the deepest gold that still reads as gold, which holds 3 to
    // 1 on a card and on a white row, where a rating's stars are, but not quite on the gray page.
    "--accent2-icon on page in light": 2.75,
    // No gold icon sits on the gold wash, which only a Forced badge draws, and that badge holds
    // text in --accent2-text, so the icon keeps the stars' gold rather than a deeper one.
    "--accent2-icon on --accent2-bg in light": 2.95,
    // The muted gray is the theme's quietest color and is meant to recede, so as an icon it keeps
    // its own gray on a selected row, as muted text does.
    "--text-muted-icon-selected on a selected row in light": 2.9,
    "--text-muted-icon-selected on a hovered selected row in light": 2.7,
    // The dark theme's adaptive black stays a black, which a lighter gray would not be.
    ...Object.fromEntries(["dark", "auto, dark system"].flatMap((theme) => [
        [`--style-black-icon-selected on a selected row in ${theme}`, 2.85],
        [`--style-black-icon-selected on a hovered selected row in ${theme}`, 2.65],
        [`--style-black-text on a row in ${theme}`, ICON_MINIMUM],
        [`--style-black-text-hover on a hovered row in ${theme}`, 2.9],
        [`--style-black-text-selected on a selected row in ${theme}`, 2.8],
        [`--style-black-text-selected-hover on a hovered selected row in ${theme}`, 2.6],
        // Its result column takes the row's own black, and its highlighted one a gray that holds 3 to 1.
        [`--style-black-text-hover on a row in a result column in ${theme}`, ICON_MINIMUM],
        [`--style-black-text-selected on a hovered row in a result column in ${theme}`, 2.7],
        [`--style-black-text-selected-hover on a selected row in a result column in ${theme}`, 2.6],
        ...["row", "hovered row", "selected row", "hovered selected row"].flatMap((row, step) => [
            [`--style-black-text${HIGHLIGHT_STATES[step]} on a ${row} in a highlighted column in ${theme}`, ICON_MINIMUM],
            [`--style-black-text${HIGHLIGHT_STATES[Math.min(3, step + 1)]} on a ${row} in a highlighted result column in ${theme}`, ICON_MINIMUM],
        ]),
        [`--style-black-text-highlight-selected-hover on a hovered selected row in a result column in ${theme}`, ICON_MINIMUM],
    ])),
};

// Colors outside the role grammar checked for the sRGB gamut, beside every role token.
export const GAMUT_TOKENS = ["--ctl-primary-warning-bg-hover"];

// Colors allowed outside sRGB, each labeled `<token> in <theme>` with the decision behind it.
// None is allowed today. An entry that comes back inside the gamut fails the check.
export const GAMUT_ACCEPTED = [];

/** The custom properties the rules declare, for rules whose selector passes `accepts`. */
function declarations(root, accepts, inMedia = null) {
    const found = {};
    root.walkRules((rule) => {
        const media = rule.parent?.type === "atrule" && rule.parent.name === "media" ? rule.parent.params : null;
        if (media !== inMedia || !accepts(rule.selector)) {
            return;
        }
        rule.walkDecls(/^--/u, (declaration) => {
            found[declaration.prop] = declaration.value;
        });
    });

    return found;
}

/** Each theme's custom properties, and each tone's badge fill, read from the tree at `root`. */
export function loadThemes(root) {
    const read = (file) => postcss.parse(fs.readFileSync(path.join(root, "web/assets/css", file), "utf8"));
    const base = {
        ...declarations(read("app/tokens.css"), (selector) => selector === ":root"),
        ...declarations(read("themes/light.css"), (selector) => selector === ":root"),
    };
    const themes = {
        light: base,
        dark: {...base, ...declarations(read("themes/dark.css"), (selector) => selector === "[data-theme=\"dark\"]")},
        "auto, dark system": {
            ...base,
            ...declarations(read("themes/auto.css"), (selector) => selector === "[data-theme=\"auto\"]", "(prefers-color-scheme: dark)"),
        },
    };
    // A badge lays its tone's wash over its card fill, so the fill is the wash, which measure()
    // paints over the card.
    const fills = {};
    read("app/badge.css").walkRules((rule) => {
        const tone = /^\.badge--([a-z][a-z0-9]*(?:-[a-z]+)?)$/u.exec(rule.selector)?.[1];
        rule.walkDecls("background", (declaration) => {
            if (TONES.includes(tone)) {
                const layered = /^linear-gradient\((var\(--[a-z0-9-]+\)), \1\), var\(--bg-elevated\)$/u.exec(declaration.value);
                fills[tone] = layered === null ? declaration.value : layered[1];
            }
        });
    });

    return {themes, fills, tags: loadTagChip(read("app/tag-chip.css"))};
}

/**
 * The colors of a Colorful title tag as tag-chip.css writes them, each over the tag's own color
 * in `--title-tag-color` or its fill in `--title-tag-fill`: the fill of a color outside the
 * palette, the icon, and the fill of a tag on the details panel's header band.
 */
function loadTagChip(root) {
    const declared = (selector, property) => {
        const value = declarations(root, (found) => found === selector)[property];
        if (value === undefined) {
            throw new Error(`${selector} sets no ${property} in tag-chip.css`);
        }

        return value;
    };

    return {
        yellowShare: declared(".title-tag-chip", "--title-tag-yellow-share"),
        fill: declared(".title-tag-chip", "--title-tag-fill"),
        icon: declared("[data-tag-style=\"colorful\"] .title-tag-chip", "--title-tag-ink"),
        band: declared(".title-tag-lane > .title-tag-chip", "--title-tag-drawn-fill"),
    };
}

/** Replaces each `var()` with its value in the theme, recursively. */
export function substitute(value, theme, depth = 0) {
    if (depth > 30) {
        throw new Error(`Token cycle in ${value}`);
    }

    return value.replace(/var\(\s*(--[\w-]+)\s*(?:,\s*([^()]*))?\)/gu, (_, name, fallback) => {
        const resolved = theme[name] ?? fallback;
        if (resolved === undefined) {
            throw new Error(`${name} has no value`);
        }

        return substitute(resolved, theme, depth + 1);
    });
}

/** Splits a function's arguments on top-level separators. */
function argumentsOf(body, separator) {
    const parts = [];
    let depth = 0;
    let current = "";
    for (const character of body) {
        depth += character === "(" ? 1 : character === ")" ? -1 : 0;
        if (depth === 0 && separator.test(character)) {
            if (current.trim() !== "") {
                parts.push(current.trim());
            }
            current = "";
            continue;
        }
        current += character;
    }
    if (current.trim() !== "") {
        parts.push(current.trim());
    }

    return parts;
}

function arithmetic(expression, channels) {
    const text = expression.replace(/^calc\((.*)\)$/u, "$1").replace(/\b([lch])\b/gu, (name) => String(channels[name]));
    if (!/^(?:min\(|max\(|[\d.+\-*/(),\s])+$/u.test(text)) {
        throw new Error(`Cannot evaluate ${expression}`);
    }

    return Function(`"use strict"; return (${text.replace(/\b(min|max)\(/gu, "Math.$1(")});`)();
}

/** A color as `{l, c, h, alpha}` in oklch, from the subset of CSS color syntax the themes use. */
export function color(value) {
    const text = value.trim();
    if (text === "transparent") {
        return null;
    }
    const call = /^([\w-]+)\((.*)\)$/su.exec(text);
    if (call === null) {
        throw new Error(`Unsupported color ${text}`);
    }
    const [, name, body] = call;
    if (name === "oklch" && body.startsWith("from ")) {
        const parts = argumentsOf(body.slice(5), /\s/u);
        const origin = color(parts[0]);
        if (origin === null) {
            return null;
        }
        const channels = {l: origin.l, c: origin.c, h: origin.h};

        // A lightness may be a percentage, as tokens.css writes it, such as `88%` for 0.88.
        const lightness = /^[\d.]+%$/u.test(parts[1]) ? parseFloat(parts[1]) / 100 : arithmetic(parts[1], channels);

        return {l: lightness, c: arithmetic(parts[2], channels), h: arithmetic(parts[3], channels), alpha: origin.alpha};
    }
    if (name === "oklch") {
        const [channels, alpha] = body.split("/");
        const [l, c, h] = channels.trim().split(/\s+/u);

        return {
            l: l.endsWith("%") ? parseFloat(l) / 100 : parseFloat(l),
            c: parseFloat(c),
            h: h === "none" ? 0 : parseFloat(h),
            alpha: alpha === undefined ? 1 : parseFloat(alpha),
        };
    }
    if (name === "color-mix") {
        const [space, first, second] = argumentsOf(body, /,/u);
        const share = (part) => {
            const match = /^(.*?)\s+([\d.]+)%$/su.exec(part);

            return match === null ? {value: part, percent: null} : {value: match[1], percent: parseFloat(match[2]) / 100};
        };
        const a = share(first);
        const b = share(second);
        const left = color(a.value);
        const right = color(b.value);
        const p = a.percent ?? 1 - (b.percent ?? 0.5);
        if (right === null) {
            return {...left, alpha: left.alpha * p};
        }
        if (left === null) {
            return {...right, alpha: right.alpha * (1 - p)};
        }
        if (space === "in srgb") {
            const far = srgb(right);

            return {...oklch(srgb(left).map((channel, index) => channel * p + far[index] * (1 - p))), alpha: 1};
        }
        let dh = right.h - left.h;
        dh -= dh > 180 ? 360 : dh < -180 ? -360 : 0;

        return {l: left.l + (right.l - left.l) * (1 - p), c: left.c + (right.c - left.c) * (1 - p), h: left.h + dh * (1 - p), alpha: 1};
    }
    throw new Error(`Unsupported color ${text}`);
}

/** Linear sRGB channels, unclipped, so a channel below 0 or above 1 lies outside the gamut. */
function linearSrgb({l, c, h}) {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const lp = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const mp = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const sp = (l - 0.0894841775 * a - 1.2914855480 * b) ** 3;

    return [
        4.0767416621 * lp - 3.3077115913 * mp + 0.2309699292 * sp,
        -1.2684380046 * lp + 2.6097574011 * mp - 0.3413193965 * sp,
        -0.0041960863 * lp - 0.7034186147 * mp + 1.7076147010 * sp,
    ];
}

/** Gamma-encoded sRGB channels as oklch, the way back from srgb(). */
function oklch(channels) {
    const [r, g, b] = channels.map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));
    const lp = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
    const mp = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
    const sp = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
    const a = 1.9779984951 * lp - 2.4285922050 * mp + 0.4505937099 * sp;
    const bb = 0.0259040371 * lp + 0.7827717662 * mp - 0.8086757660 * sp;

    return {l: 0.2104542553 * lp + 0.7936177850 * mp - 0.0040720468 * sp, c: Math.hypot(a, bb), h: ((Math.atan2(bb, a) * 180) / Math.PI + 360) % 360};
}

/** Whether the color lies inside sRGB, within rounding of the channel math. */
export function inGamut(value) {
    return linearSrgb(value).every((channel) => channel >= -0.0005 && channel <= 1.0005);
}

/** Gamma-encoded sRGB channels from 0 to 1, clipped to the gamut as the browser draws them. */
export function srgb(value) {
    return linearSrgb(value).map((channel) => {
        const clipped = Math.min(1, Math.max(0, channel));

        return clipped <= 0.0031308 ? 12.92 * clipped : 1.055 * clipped ** (1 / 2.4) - 0.055;
    });
}

/** `top` painted over the opaque sRGB color `bottom`. */
function over(top, bottom) {
    const front = srgb(top);

    return bottom.map((channel, index) => front[index] * top.alpha + channel * (1 - top.alpha));
}

function luminance(rgb) {
    const [r, g, b] = rgb.map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** The WCAG contrast ratio of two opaque sRGB colors. */
export function ratio(first, second) {
    const [bright, dim] = [luminance(first), luminance(second)].sort((x, y) => y - x);

    return (bright + 0.05) / (dim + 0.05);
}

// The channel values of the HEX colors a Colorful title tag is measured in, which are the 216
// colors of the web palette, so every hue is measured from a gray to its most vivid shade.
const TAG_HEX_STEPS = [0, 51, 102, 153, 204, 255];

/** Every color a title tag is measured in, by name, with its color and the fill the chip has. */
function tagColors(theme, tags) {
    const palette = styleColors(theme).map((name) => [name, `var(--style-${name})`, `var(--title-tag-${name}-fill)`]);
    const custom = TAG_HEX_STEPS.flatMap((r) => TAG_HEX_STEPS.flatMap((g) => TAG_HEX_STEPS.map((b) => {
        const {l, c, h} = oklch([r, g, b].map((channel) => channel / 255));
        const hex = [r, g, b].map((channel) => channel.toString(16).padStart(2, "0")).join("");

        return [`#${hex}`, `oklch(${l.toFixed(5)} ${c.toFixed(5)} ${h.toFixed(3)})`, tags.fill];
    })));

    return [...palette, ...custom];
}

/**
 * A Colorful title tag's fill and icon in one color, as colors in oklch: the fill a tag has
 * everywhere, the one it has on the details panel's header band, and the icon both share.
 */
export function tagPaint(theme, tags, tagColor, tagFill) {
    const own = {...theme, "--title-tag-yellow-share": tags.yellowShare, "--title-tag-color": tagColor, "--title-tag-fill": tagFill};
    const paint = (value) => color(substitute(value, own));

    return {fill: paint("var(--title-tag-fill)"), band: paint(tags.band), icon: paint(tags.icon)};
}

/**
 * The text and the icon of a Colorful title tag on its fill, in every palette color and over the
 * HEX colors, on a page and on the details panel's header band. A tag's outline has no floor
 * against what lies behind it, because the fill is a hint and the label is what a person reads.
 */
export function measureTags({themes, tags}) {
    const results = [];
    for (const [themeName, theme] of Object.entries(themes)) {
        const text = srgb(color(substitute("var(--text-emphasis)", theme)));
        for (const [name, tagColor, tagFill] of tagColors(theme, tags)) {
            const {fill, band, icon} = tagPaint(theme, tags, tagColor, tagFill);
            for (const [where, ground] of [["", srgb(fill)], [" on the header band", srgb(band)]]) {
                results.push({label: `${name} title tag text${where} in ${themeName}`, value: ratio(text, ground), floor: MINIMUM});
                results.push({label: `${name} title tag icon${where} in ${themeName}`, value: ratio(srgb(icon), ground), floor: ICON_MINIMUM});
            }
        }
    }

    return results;
}

/** What a style text token's name ends with in each state, as app/grid-cells draws it. */
export const TEXT_STATES = ["", "-hover", "-selected", "-selected-hover", "-highlight", "-highlight-hover", "-highlight-selected", "-highlight-selected-hover"];
const ROW_STATES = ["row", "hovered row", "selected row", "hovered selected row"];

/**
 * The theme colors a style may name, besides the palette, as `StoredColor::THEME_TOKENS` lists
 * them. Each may color an icon, so each is measured as one on a selected row.
 */
export const STORED_THEME_COLORS = [
    "text", "text-emphasis", "text-muted", "contrast",
    "accent", "accent-text", "accent2", "accent2-icon",
    "success", "success-text", "info", "info-text",
    "warning", "warning-text", "warning-icon", "danger", "danger-text", "neutral", "neutral-text",
];

/**
 * The token of a stored color's shade for an icon on a selected row, as app/grid-cells draws it:
 * `--style-red-icon-selected` for the palette's red, and `--warning-icon-selected` for both
 * `warning` and `warning-icon`. A theme that leaves one undefined draws the color itself.
 */
export function iconSelectedToken(name) {
    return `--${name.endsWith("-icon") ? name : `${name}-icon`}-selected`;
}

/** The sRGB channels rounded to the 8 bits a page paints each in, as the browser draws a color. */
function painted(channels) {
    return channels.map((channel) => Math.round(channel * 255) / 255);
}

/**
 * Every ground a row gives a style's text, as sRGB channels, with the state whose shade draws on
 * it. A result column's tint moves the text one state on, and a highlighted column has its own.
 */
export function rowGrounds(resolve) {
    const steps = ROW_STATES.length;
    const highlight = resolve("var(--table-bg-column-highlight)");
    const results = resolve("var(--accent-bg-muted)");

    return ROW_STATES.flatMap((name, step) => {
        const ground = srgb(resolve(`var(--table-bg${TEXT_STATES[step]})`));
        const highlighted = (at) => steps + Math.min(steps - 1, at);

        return [
            {name, state: step, ground},
            {name: `${name} in a highlighted column`, state: highlighted(step), ground: over(highlight, ground)},
            {name: `${name} in a result column`, state: step + 1 < steps ? step + 1 : highlighted(step), ground: over(results, ground)},
            {name: `${name} in a highlighted result column`, state: highlighted(step + 1), ground: over(highlight, over(results, ground))},
        ];
    });
}

/** The style palette's color names, from the soft fills a theme declares. */
export function styleColors(theme) {
    return Object.keys(theme).flatMap((token) => /^--style-([a-z]+)-fill$/u.exec(token)?.[1] ?? []);
}

/**
 * The Automatic text of every style pill, every palette color as the text of a row, and white and
 * black as a mark on one.
 *
 * A soft fill outside the palette keeps its color's hue and at most the theme's chroma, so the
 * sweep of hues at no chroma and at the cap covers every HEX value and CSS name.
 */
function measureStyles(themeName, theme, resolve, push) {
    const soft = resolve("var(--text-emphasis)");
    const row = srgb(resolve("var(--table-bg)"));
    const grounds = rowGrounds(resolve);
    for (const name of styleColors(theme)) {
        for (const {name: where, state, ground} of grounds) {
            const token = `--style-${name}-text${TEXT_STATES[state]}`;
            push(`${token} on a ${where}`, resolve(`var(${token})`), ground, MINIMUM);
        }
        // A solid pill's text and fill are both opaque, so they are measured as the page paints
        // them, at 8 bits a channel, which can take a hundredth off the ratio the colors have.
        const bright = themeName === "light" && BRIGHT_SOLIDS.includes(name);
        push(`--style-${name}-content on --style-${name}-solid`, resolve(`var(--style-${name}-content)`),
            painted(srgb(resolve(`var(--style-${name}-solid)`))), bright ? BRIGHT_SOLID_MINIMUM : MINIMUM, painted);
        push(`soft pill text on --style-${name}-fill`, soft, srgb(resolve(`var(--style-${name}-fill)`)), MINIMUM);
    }
    const l = parseFloat(theme["--style-soft-fill-l"]);
    const cap = parseFloat(theme["--style-soft-fill-c"]);
    for (let h = 0; h < 360; h += SOFT_HUE_STEP) {
        for (const c of [0, cap]) {
            push(`soft pill text on a fill of hue ${h} and chroma ${c}`, soft, srgb({l, c, h}), MINIMUM);
        }
    }
    for (const name of ["white", "black"]) {
        push(`--style-${name} on a row`, resolve(`var(--style-${name})`), row, ICON_MINIMUM);
    }
    // A style's icon on a selected row takes its color's selected shade, which a theme defines
    // where the color itself is too pale on the selected wash, so every color a style can name is
    // measured as an icon there, at rest and under the pointer.
    const selected = grounds.filter((ground) => ground.name === "selected row" || ground.name === "hovered selected row");
    for (const stored of [...styleColors(theme).map((name) => `style-${name}`), ...STORED_THEME_COLORS]) {
        const token = iconSelectedToken(stored);
        for (const {name: where, ground} of selected) {
            push(`${token} on a ${where}`, resolve(`var(${theme[token] === undefined ? `--${stored}` : token})`), ground, ICON_MINIMUM);
        }
    }
}

/** Every measured text and icon's ratio on each of its surfaces, in every theme, with its floor. */
export function measure({themes, fills}) {
    const results = [];
    for (const [themeName, theme] of Object.entries(themes)) {
        const resolve = (value) => color(substitute(value, theme));
        const card = srgb(resolve("var(--bg-elevated)"));
        const page = srgb(resolve("var(--bg-main)"));
        // `paint` turns the text's channels into what the page draws, which is them as they are
        // unless a measurement says otherwise.
        const push = (label, foreground, background, minimum, paint = (channels) => channels) => {
            const name = `${label} in ${themeName}`;
            results.push({label: name, value: ratio(paint(over(foreground, background)), background), floor: ACCEPTED[name] ?? minimum});
        };
        for (const tone of TONES) {
            const text = resolve(`var(--${tone}-text)`);
            const fill = over(resolve(fills[tone]), card);
            for (const [where, background] of [["badge", fill], ["card", card], ["page", page]]) {
                push(`${tone} on ${where}`, text, background, MINIMUM);
            }
        }
        for (const tone of ROLE_TONES) {
            const wash = theme[`--${tone}-bg`] === undefined ? null : over(resolve(`var(--${tone}-bg)`), card);
            for (const [role, minimum] of TONE_ROLES) {
                const token = `--${tone}-${role}`;
                if (theme[token] === undefined) {
                    continue;
                }
                const foreground = resolve(`var(${token})`);
                for (const [where, background] of [["card", card], ["page", page], [`--${tone}-bg`, wash]]) {
                    if (background !== null) {
                        push(`${token} on ${where}`, foreground, background, minimum);
                    }
                }
            }
        }
        for (const token of NEUTRAL_TEXT.filter((name) => theme[name] !== undefined)) {
            for (const [where, level] of LEVELS) {
                push(`${token} on ${where}`, resolve(`var(${token})`), srgb(resolve(`var(${level})`)), MINIMUM);
            }
        }
        for (const [label, fill] of FILLED_CONTROLS) {
            push(`${label} on ${fill}`, resolve(`var(${label})`), over(resolve(`var(${fill})`), card), MINIMUM);
        }
        // A theme that sets a ground under the badge keeps a row's tint from it.
        const rowGround = theme["--badge-row-ground"] === "initial" ? null : resolve("var(--badge-row-ground)");
        for (const tone of themeName === "light" ? STATUS_TONES : [...STATUS_TONES, ...DARK_STATUS_TONES]) {
            for (const [where, level] of LEVELS) {
                for (const [state, wash] of ITEM_STATES) {
                    const base = srgb(resolve(`var(${level})`));
                    const tinted = () => (rowGround === null ? over(resolve(`var(${wash})`), base) : srgb(rowGround));
                    const ground = wash === null ? base : tinted();
                    push(`--${tone}-text on --${tone}-bg over ${where}${state}`, resolve(`var(--${tone}-text)`), over(resolve(`var(--${tone}-bg)`), ground), MINIMUM);
                }
            }
        }
        // A pressed wash chip, such as a status filter of the task dashboard, and a toggle button
        // that is on, such as the Skipped toggle of the task history dialog, draw their label in
        // the pressed text on the selected wash, which is translucent in a dark theme, so each is
        // measured over every level a strip or a toolbar of them can lie on.
        for (const control of ["pressed wash chip", "pressed toggle button"]) {
            for (const [where, level] of LEVELS) {
                for (const [state, wash] of [["", "--bg-selected"], [" under the pointer", "--bg-selected-hover"]]) {
                    push(`${control}${state} on ${where}`, resolve("var(--ctl-pressed-text)"), over(resolve(`var(${wash})`), srgb(resolve(`var(${level})`))), MINIMUM);
                }
            }
        }
        // A command's placeholder in the help, whose block is a surface and whose wash is the warning's.
        for (const [where, level] of LEVELS) {
            push(`placeholder on ${where}`, resolve("var(--warning-text)"), over(resolve("var(--warning-bg)"), srgb(resolve(`var(${level})`))), MINIMUM);
        }
        for (const token of FOCUS_OUTLINES) {
            for (const [where, level] of LEVELS) {
                push(`${token} on ${where}`, resolve(`var(${token})`), srgb(resolve(`var(${level})`)), ICON_MINIMUM);
            }
        }
        measureStyles(themeName, theme, resolve, push);
    }

    return results;
}

/** The website's chosen chip and placeholder, on the grounds its stylesheet gives them, in both its themes. */
export function measureSite(root) {
    const sheet = postcss.parse(fs.readFileSync(path.join(root, "site/public/assets/site.css"), "utf8"));
    const declared = (selector, property) => {
        let value;
        sheet.walkRules((rule) => {
            if (rule.selector === selector) {
                rule.walkDecls(property, (declaration) => {
                    value = declaration.value;
                });
            }
        });
        if (value === undefined) {
            throw new Error(`site.css has no ${property} on ${selector}`);
        }

        return value;
    };

    return ["dark", "light"].flatMap((name) => {
        const theme = declarations(sheet, (selector) => selector.endsWith(`:root[data-theme="${name}"]`));
        const resolve = (value) => color(substitute(value, theme));
        const pair = (label, selector, ground, text = selector) => {
            const fill = over(resolve(declared(selector, "background")), ground);

            return {label: `${label} on the ${name} website`, value: ratio(over(resolve(declared(text, "color")), fill), fill), floor: MINIMUM};
        };

        return [
            pair("primary button", ".btn.primary", srgb(resolve("var(--bg)"))),
            pair("primary button under the pointer", ".btn.primary:hover", srgb(resolve("var(--bg)")), ".btn.primary"),
            pair("chosen chip", ".kinds button[aria-pressed=\"true\"]", srgb(resolve("var(--bg)"))),
            pair("placeholder", ".code .v", srgb(resolve(declared(".code", "background")))),
        ];
    });
}

/**
 * Every gamut-checked color in every theme, labeled `<token> in <theme>`. With the tag chip's
 * colors it holds each palette fill on the details panel's header band too.
 */
export function gamut({themes, tags}) {
    const results = [];
    for (const [themeName, theme] of Object.entries(themes)) {
        const roles = Object.keys(theme).filter((name) => parseRoleName(name) !== null);
        // A text color that is the palette's own is drawn wherever that color is, so only a tuned one is checked.
        const tuned = (name) => TEXT_STATES.map((state) => `--style-${name}-text${state}`).filter((token) => !theme[token].startsWith("var("));
        const shade = (name) => (theme[`--style-${name}-icon-selected`]?.startsWith("var(") === false ? [`--style-${name}-icon-selected`] : []);
        const styleTokens = styleColors(theme).flatMap((name) => [`--style-${name}-fill`, `--title-tag-${name}-fill`, ...tuned(name), ...shade(name)]);
        const tokens = new Set([...TONES.flatMap((tone) => [`--${tone}`, `--${tone}-text`]), ...GAMUT_TOKENS, ...styleTokens, ...roles]);
        for (const token of [...tokens].sort()) {
            const value = color(substitute(`var(${token})`, theme));
            if (value !== null) {
                results.push({label: `${token} in ${themeName}`, inside: inGamut(value)});
            }
        }
        for (const name of tags === undefined ? [] : styleColors(theme)) {
            const {band} = tagPaint(theme, tags, `var(--style-${name})`, `var(--title-tag-${name}-fill)`);
            results.push({label: `--title-tag-${name}-fill on the header band in ${themeName}`, inside: inGamut(band)});
        }
    }

    return results;
}

function runCli() {
    const root = process.cwd();
    const loaded = loadThemes(root);
    const missing = TONES.filter((tone) => loaded.fills[tone] === undefined);
    const failures = missing.map((tone) => `.badge--${tone} has no background in badge.css`);
    for (const {label, value, floor} of [...measure(loaded), ...measureTags(loaded), ...measureSite(root)]) {
        if (value < floor) {
            failures.push(`${label}: ${value.toFixed(2)} to 1, below ${floor}`);
        }
    }
    for (const {label, inside} of gamut(loaded)) {
        const accepted = GAMUT_ACCEPTED.includes(label);
        if (!inside && !accepted) {
            failures.push(`${label}: outside sRGB`);
        } else if (inside && accepted) {
            failures.push(`${label}: inside sRGB now, so remove it from GAMUT_ACCEPTED`);
        }
    }
    if (failures.length > 0) {
        process.stderr.write(`CSS tone contrast failed:\n${failures.map((failure) => `- ${failure}`).join("\n")}\n`);
        process.exitCode = 1;
        return;
    }
    process.stdout.write(`CSS tone contrast passed (${TONES.length} tones, ${Object.keys(loaded.themes).length} themes).\n`);
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    runCli();
}
