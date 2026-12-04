/**
 * The help topics some shipped help page claims, and the help button for one of them.
 *
 * The layout hands the list to main.js, which sets it here. `App\Web\Help\HelpTopics` is the
 * server's copy and `App\Web\Presenters\HelpButton` its twin, so a dialog a script builds shows
 * the same button as one a view renders, and only for a topic a page claims.
 */
import {escapeHtml} from "app/core";
import {iconHtml} from "app/icons";

/** The help button's accessible name and its hover. */
const LABEL = "Help";

/** The Learn More link's text, as `App\Web\Presenters\LearnMore::LABEL` writes it. */
const LEARN_MORE = "Learn More";

/** @type {Set<string>} */
let claimed = new Set();

/**
 * Replaces the claimed topics.
 *
 * @param {unknown} topics topics without an anchor, such as `dialog:library-path`
 */
export function setHelpTopics(topics) {
    claimed = new Set((Array.isArray(topics) ? topics : []).filter((topic) => typeof topic === "string"));
}

/**
 * Whether a shipped page claims a topic.
 *
 * @param {string} topic
 * @returns {boolean}
 */
export function hasHelpTopic(topic) {
    return claimed.has(topic);
}

/**
 * The round question-mark button that opens a topic in the help panel, or "" for a topic no
 * page claims.
 *
 * @param {string} topic
 * @returns {string}
 */
export function helpButtonHtml(topic) {
    if (!hasHelpTopic(topic)) {
        return "";
    }

    return `<button type="button" class="help-button" data-action="help.open" data-help-topic="${escapeHtml(topic)}"`
        + ` aria-label="${LABEL}" data-tooltip="${LABEL}">${iconHtml("help")}</button>`;
}

/**
 * The Learn More link that opens a topic in the help panel, or "" for a topic no page claims.
 * It is the twin of `App\Web\Presenters\LearnMore::html()`, and a link that answers a question
 * of its own takes that question as its text, which the heading it opens at starts with.
 *
 * @param {string} topic
 * @param {string} [label]
 * @returns {string}
 */
export function learnMoreHtml(topic, label = LEARN_MORE) {
    if (!hasHelpTopic(topic)) {
        return "";
    }

    return `<button type="button" class="btn btn--link" data-action="help.open" data-help-topic="${escapeHtml(topic)}">${escapeHtml(label)}</button>`;
}

/**
 * The topic of a built-in task's manual page, as `App\Web\Help\HelpTopic::task()` builds it.
 *
 * @param {unknown} key
 * @returns {string}
 */
export function taskHelpTopic(key) {
    return `task:${String(key ?? "")}`;
}
