/**
 * The callout a script builds or fills.
 *
 * The twin of App\Web\Presenters\Callout, so a callout built here has the same markup as one
 * a view renders: an optional leading icon and one flow container. Its text passes through
 * {@link noBreakHtml}, so a sentence never begins with a word left alone at a line's end and
 * a number never leaves its unit.
 *
 * A callout given a tip is one that teaches how to use what is beside it, and it draws the X
 * after its icon that hides it for good, as the presenter's does. `app/help-tips` handles the X.
 */
import {escapeHtml, settingsPath} from "app/core";
import {iconHtml} from "app/icons";
import {noBreakHtml} from "app/no-break-text";

/** The modifier class of each tone, written out whole so the class guard can read it. */
const TONE_CLASSES = {
    info: "callout--info",
    success: "callout--success",
    warning: "callout--warning",
    danger: "callout--danger",
    guide: "callout--guide",
};

/**
 * @typedef {"" | "info" | "success" | "warning" | "danger" | "guide"} CalloutToneName
 * @typedef {{id: string, key: string}} CalloutTip The tip's key, and the key its dismissal is stored under.
 * @typedef {{tone?: CalloutToneName, small?: boolean, breakAll?: boolean, extra?: string, tip?: CalloutTip | null}} CalloutBoxOptions
 * @typedef {{icon?: string, busy?: boolean, markup?: boolean, bodyTag?: "span" | "div" | ""}} CalloutContentOptions
 */

/**
 * The callout's classes, in the order the presenter writes them.
 *
 * @param {CalloutBoxOptions} options
 * @returns {string}
 */
function calloutClasses({tone = "", small = false, breakAll = false, extra = "", tip = null}) {
    const modifier = tone === "" ? "" : TONE_CLASSES[tone];
    return "callout" + (modifier ? " " + modifier : "") + (small ? " callout--sm" : "")
        + (breakAll ? " callout--break" : "") + (tip ? " callout--tip" : "") + (extra === "" ? "" : " " + extra);
}

/**
 * The X of a tip, which follows the icon as the presenter's does.
 *
 * @param {CalloutTip | null | undefined} tip
 * @returns {string}
 */
function hideButtonHtml(tip) {
    if (!tip) {
        return "";
    }
    return '<button type="button" class="btn btn--icon btn--xs btn--quiet callout-hide" data-action="tip.hide"'
        + ` data-notice-key="${escapeHtml(tip.key)}" aria-label="Hide this tip"`
        + ` data-tooltip="Hide this tip for good. Show Hidden Tips Again on ${settingsPath("General")} brings it back.">`
        + iconHtml("close") + "</button>";
}

/**
 * The inside of a callout: the icon, then the body in its flow container.
 *
 * @param {string} body The body, as text, or as markup the caller built and escaped.
 * @param {CalloutContentOptions} [options] An icon key, a spinner in place of the icon,
 *     whether the body is markup, and the flow container, `""` for the body alone.
 * @returns {string}
 */
export function calloutContent(body, {icon = "", busy = false, markup = false, bodyTag = "span"} = {}) {
    const lead = busy ? iconHtml("busy-spinner", "fa-spin") : (icon === "" ? "" : iconHtml(icon));
    const joined = noBreakHtml(markup ? body : escapeHtml(body));
    return lead + (bodyTag === "" ? joined : `<${bodyTag}>${joined}</${bodyTag}>`);
}

/**
 * One callout. An empty body with no icon draws an empty holder, which takes no room until a
 * script fills it.
 *
 * @param {string} body
 * @param {CalloutBoxOptions & CalloutContentOptions & {attributes?: Record<string, string>, tag?: "div" | "p" | "aside"}} [options]
 *     The box options, the content options, the element's own attributes such as a role,
 *     and the element.
 * @returns {string}
 */
export function calloutHtml(body, options = {}) {
    const {attributes = {}, tag = "div", tip = null} = options;
    const all = tip ? {...attributes, "data-help-tip": tip.id} : attributes;
    const attrs = Object.entries(all).map(([name, value]) => ` ${name}="${escapeHtml(value)}"`).join("");
    const empty = body === "" && !options.icon && !options.busy;
    if (empty) {
        return `<${tag} class="${escapeHtml(calloutClasses(options))}"${attrs}></${tag}>`;
    }
    const lead = calloutContent("", {icon: options.icon, busy: options.busy, bodyTag: ""});
    const rest = calloutContent(body, {...options, icon: "", busy: false});
    return `<${tag} class="${escapeHtml(calloutClasses(options))}"${attrs}>` + lead + hideButtonHtml(tip) + rest + `</${tag}>`;
}

/**
 * Turns an element into a callout of the given tone and writes its body, keeping the hook
 * classes `extra` names.
 *
 * @param {Element | null} el
 * @param {string} body
 * @param {CalloutBoxOptions & CalloutContentOptions} [options]
 */
export function setCallout(el, body, options = {}) {
    if (!(el instanceof HTMLElement)) {
        return;
    }
    el.className = calloutClasses(options);
    el.innerHTML = calloutContent(body, options);
}

/**
 * Makes an element a callout with these options, or takes the callout's classes off it again, for
 * an element that is a callout only in one state, such as Edit Subtitles' note, which is a bar
 * while a task runs. The element keeps its content and its other classes.
 *
 * @param {Element | null | undefined} el
 * @param {boolean} on
 * @param {CalloutBoxOptions} [options]
 */
export function toggleCallout(el, on, options = {}) {
    if (!(el instanceof HTMLElement)) {
        return;
    }
    el.classList.remove("callout", ...Object.values(TONE_CLASSES), "callout--sm", "callout--break", "callout--tip");
    if (on) {
        el.classList.add(...calloutClasses({...options, extra: ""}).split(" "));
    }
}

/**
 * Writes text into a callout or into its flow container, joined as the callout's own text is.
 *
 * @param {Element | null} el
 * @param {string} text
 */
export function setCalloutText(el, text) {
    if (el instanceof HTMLElement) {
        el.innerHTML = noBreakHtml(escapeHtml(text));
    }
}
