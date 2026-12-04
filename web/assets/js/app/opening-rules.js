/**
 * What opening a file does: a fetch-once cache of `GET /ui/opening-rules` and the choice an
 * extension resolves to for the host this page runs in.
 *
 * The rule list is one setting for every host, server and desktop alike, so the fetch itself
 * needs nothing host-specific. Resolving a choice does: `default_app` and `ask` need the
 * shell or a loopback browser tab, same as `canOpenOnThisMachine()`; `user_app` needs the
 * shell itself, since only it can invoke a named program. Each carries a browser fallback,
 * which {@link resolveOpenAction} returns instead when the host cannot do what the rule asks,
 * or the named app is not one this machine knows about.
 */

import {settingsPath} from "app/core";
import {requestJson} from "app/json-request";
import {isDesktopShell, listUserApps, onUserAppsChanged} from "app/desktop-shell";
import {canOpenOnThisMachine} from "app/desktop-open";

/** @typedef {{group: string, everythingElse: boolean, extensions: string[], kind: string, userAppName: string, browserFallback: string}} ResolvedRule */
/**
 * `missingApp` names the app a rule chose when this desktop has no app of that name and the
 * rule's browser choice stands in. {@link missingAppNote} turns it into the note the person
 * sees, so the fallback is never silent.
 *
 * @typedef {({type: "view", view: "preview" | "subtitle_manager"}
 *     | {type: "default_app"} | {type: "ask"} | {type: "user_app", name: string}
 *     | {type: "none"}) & {missingApp?: string}} OpenAction
 */

const RULES_URL = "/ui/opening-rules";

/** @type {ResolvedRule[]} */
let rows = [];

/** @type {Set<string> | null} Known app names on this machine, or null before they are asked. */
let userAppNames = null;

/**
 * Starts both fetches. Called once, after `installDesktopShell()`, because whether this host
 * has a user-apps list of its own depends on that running first. The caller does not need to
 * await the result, since every read falls back to Preview until it settles; a test does.
 *
 * @returns {Promise<void>}
 */
export function installOpeningRules() {
    if (isDesktopShell()) {
        onUserAppsChanged((apps) => {
            userAppNames = new Set(apps.map((app) => app.name));
        });
    }
    const appNames = isDesktopShell()
        ? listUserApps().then((names) => {
            userAppNames = new Set(names);
        })
        : Promise.resolve();
    return Promise.all([fetchRules(), appNames]).then(() => undefined);
}

/**
 * @returns {Promise<void>}
 */
function fetchRules() {
    return requestJson(RULES_URL, {headers: {Accept: "application/json"}})
        .then((response) => {
            // ApiResponder::ok() wraps the controller's own payload in {ok, data, error}, so
            // the rows sit at response.data.data, one level past requestJson()'s own envelope.
            const list = response.ok && Array.isArray(response.data?.data?.rows) ? response.data.data.rows : [];
            rows = list.map(normalizeRow);
        })
        .catch(() => {
            rows = [];
        });
}

/**
 * @param {any} row
 * @returns {ResolvedRule}
 */
function normalizeRow(row) {
    const choice = row && typeof row.choice === "object" && row.choice !== null ? row.choice : {};
    return {
        group: String(row?.group ?? ""),
        everythingElse: row?.everything_else === true,
        extensions: Array.isArray(row?.extensions) ? row.extensions.map(String) : [],
        kind: String(choice.kind ?? "preview"),
        userAppName: String(choice.user_app_name ?? ""),
        browserFallback: typeof choice.browser_fallback === "string" ? choice.browser_fallback : "",
    };
}

/**
 * The rule that catches an extension: the first whose own list names it, else the
 * "Everything Else" row, else `null` before the rules have loaded.
 *
 * @param {string} ext without its leading dot, any case
 * @returns {ResolvedRule | null}
 */
function ruleFor(ext) {
    const needle = ext.toLowerCase();
    return rows.find((row) => row.extensions.includes(needle))
        || rows.find((row) => row.everythingElse)
        || null;
}

/**
 * What opening a file with this extension does on this host, right now.
 *
 * @param {string} ext The file extension, with or without its leading dot.
 * @returns {OpenAction}
 */
export function resolveOpenAction(ext) {
    const rule = ruleFor(String(ext || "").replace(/^\./, ""));
    if (!rule) {
        return {type: "view", view: "preview"};
    }

    switch (rule.kind) {
        case "subtitle_manager":
            return {type: "view", view: "subtitle_manager"};
        case "default_app":
            return canOpenOnThisMachine() ? {type: "default_app"} : fallbackAction(rule);
        case "ask":
            return canOpenOnThisMachine() ? {type: "ask"} : fallbackAction(rule);
        case "user_app":
            if (!isDesktopShell()) {
                return fallbackAction(rule);
            }
            if (userAppNames !== null && userAppNames.has(rule.userAppName)) {
                return {type: "user_app", name: rule.userAppName};
            }
            // Before the shell has answered, nothing is known to be missing yet.
            return userAppNames === null
                ? fallbackAction(rule)
                : {...fallbackAction(rule), missingApp: rule.userAppName};
        case "preview":
        default:
            return {type: "view", view: "preview"};
    }
}

/**
 * @param {ResolvedRule} rule
 * @returns {OpenAction}
 */
function fallbackAction(rule) {
    if (rule.browserFallback === "preview" || rule.browserFallback === "subtitle_manager") {
        return {type: "view", view: rule.browserFallback};
    }
    return {type: "none"};
}

/**
 * The note a desktop shows when a rule's app is not on this computer and the rule's browser
 * choice opened the file instead, or `""` when the action is the rule's own choice.
 *
 * @param {OpenAction} action
 * @returns {string}
 */
export function missingAppNote(action) {
    if (!action.missingApp) {
        return "";
    }
    const instead = action.type === "view"
        ? (action.view === "subtitle_manager" ? "opened in Edit Subtitles" : "opened in Preview")
        : "opened without a preview";

    return `${action.missingApp} is not on this computer, so this file ${instead}. Add it on ${settingsPath("Desktop", "Your Apps")}.`;
}

/**
 * This machine's own named apps, once they have loaded. Empty outside the shell and before
 * they answer.
 *
 * @returns {string[]}
 */
export function knownUserAppNames() {
    return userAppNames === null ? [] : [...userAppNames];
}

/**
 * Resets the module between tests. The app does not call it.
 */
export function resetOpeningRulesForTests() {
    rows = [];
    userAppNames = null;
}
