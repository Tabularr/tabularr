/**
 * Modal lifecycle source contract for settings and task surfaces.
 *
 * Two rules, both learned from bugs that produced no error of any kind:
 *
 * 1. A modal is hidden exclusively through the HTML `hidden` state. Assigning
 * inline `display:none` strands the element after reopen code clears only
 * `hidden`, which caused saved connection and schedule editors to stay closed.
 *
 * 2. A handler that settles a dialog acts only on the request its OWN element
 * issued. HTMX lifecycle events bubble, so a handler on a form fires for
 * every hx-* element nested inside it too, which is how the Settings →
 * Libraries path dialog closed itself on each keystroke of its own live
 * path-existence probe. The rules below are static, so they catch the next
 * dialog before anyone has to notice the symptom.
 */

import {describe, expect, it} from "vitest";
import {readFileSync, readdirSync} from "node:fs";
import {extname, join, relative} from "node:path";

const ROOT = process.cwd();
const SOURCE_ROOTS = [
    "src/Web/Views/pages/settings",
    "src/Web/Views/pages/tasks",
    "src/Web/Views/partials",
    "web/assets/js/app",
];
const MODAL_INLINE_HIDE = /(?:getElementById\(["'][^"']*(?:modal|dialog)["']\)|\b[\w$]*(?:modal|dialog)\b)\.style\.display\s*=\s*["']none["']/i;
/**
 * An `hx-on` attribute that hides its dialog by hand.
 *
 * An inline copy has no way to tell the save apart from a nested field's own
 * request. settleModalFormRequest (settings-editor-core.js) is the one place
 * that knows to check. No view carries such an attribute any more, because a
 * Content Security Policy refuses the `new Function` htmx compiles one with and
 * `ViewInlineHandlerScanner` holds the count at zero. This stays as the rule for
 * what the attribute must never say, wherever one is reintroduced.
 */
const UNGUARDED_MODAL_CLOSE = /hx-on(?:--|::)after-request="[^"]*hidden\s*=\s*true/i;

/**
 * The delegated actions a modal form's response goes through. The connection dialog names
 * its own, because a new media server's save goes on to a second step, and that action
 * still settles through settleModalFormRequest, which the test below checks.
 */
const SETTLE_ACTIONS = ["settings.settle-modal-form", "connections.settle-form"];

/**
 * A listener bound to a specific element (not the delegating body/document) for
 * an HTMX lifecycle event. Such a handler receives its descendants' requests as
 * well, so it must consult the origin before acting.
 */
const SCOPED_HTMX_LISTENER = /(\w[\w.?[\]"'-]*)\.addEventListener\(\s*"(htmx:[A-Za-z-]+)"\s*,\s*(?:function\s*\([^)]*\)|\([^)]*\)\s*=>)\s*\{([\s\S]*?)\n( {4})\}\)/g;
const DELEGATING_ROOTS = ["document", "body", "window", "documentElement"];
/** What settling a dialog looks like inside such a handler. */
const SETTLES_A_DIALOG = /closeModal\(|openModal\(|\.hidden\s*=\s*(?:true|false)/;
/** Consulting the origin, however the handler spells it. */
const CONSULTS_ORIGIN = /isOwnHtmxRequest\(|htmxRequestOrigin\(|detail\??\.elt|isFormSaveRequest\(/;

/**
 * Collect PHP and JavaScript source files below a directory.
 *
 * @param {string} directory
 * @returns {string[]}
 */
function sourceFiles(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap(function (entry) {
        const path = join(directory, entry.name);
        if (entry.isDirectory()) {
            return sourceFiles(path);
        }
        return [".js", ".php"].includes(extname(entry.name)) ? [path] : [];
    });
}

/** @returns {Array<{path: string, source: string}>} every scanned source file. */
function allSources() {
    return SOURCE_ROOTS
        .flatMap((directory) => sourceFiles(join(ROOT, directory)))
        .map((path) => ({
            path: relative(ROOT, path).replaceAll("\\", "/"),
            source: readFileSync(path, "utf8"),
        }));
}

/**
 * PHP blocks removed, so an attribute list that embeds one (`<?php // … ?>`)
 * still reads as a single tag. The `?>` would otherwise end the match early.
 *
 * @param {string} source
 * @returns {string}
 */
function withoutPhp(source) {
    return source.replace(/<\?(?:php|=)[\s\S]*?\?>/g, " ");
}

describe("settings and task modal lifecycle", () => {
    it("never closes a modal with inline display none", () => {
        const offenders = allSources()
            .filter(({source}) => MODAL_INLINE_HIDE.test(source))
            .map(({path}) => path);

        expect(offenders).toEqual([]);
    });

    it("never closes a modal straight from a form's own htmx:afterRequest attribute", () => {
        const offenders = allSources()
            .filter(({source}) => UNGUARDED_MODAL_CLOSE.test(source))
            .map(({path}) => path);

        expect(offenders).toEqual([]);
    });

    it("settles every modal form through the shared helper, named after itself", () => {
        /** @type {string[]} */
        const offenders = [];
        /** @type {string[]} */
        const inspected = [];

        allSources().forEach(({path, source}) => {
            const markup = withoutPhp(source);
            const forms = markup.match(/<form\b[^>]*>/g) || [];

            forms.forEach((tag) => {
                // A form whose response merely refreshes another region is out of scope,
                // such as the Status page's update card after its channel picker saves. It
                // opens and closes nothing, so it has no dialog to settle.
                const action = /\bdata-hx-after-request="([^"]*)"/.exec(tag);
                if (action === null || !SETTLE_ACTIONS.includes(action[1])) {
                    return;
                }
                const formId = /\bid="([^"]*)"/.exec(tag);
                if (formId === null) {
                    offenders.push(`${path}: a form that settles a dialog needs an id of its own`);
                    return;
                }
                inspected.push(`${path}#${formId[1]}`);

                const named = ["data-form-id", "data-modal-id", "data-message-id"]
                    .map((attribute) => new RegExp(`\\b${attribute}="([^"]*)"`).exec(tag));
                if (named.some((found) => found === null)) {
                    offenders.push(`${path}: #${formId[1]} must name its form, modal and message ids`);
                    return;
                }
                const [form, modal, message] = named.map((found) => String(found?.[1]));
                // The whole point of the guard: name YOUR form, or the dialog
                // never closes and nothing says why.
                if (form !== formId[1]) {
                    offenders.push(`${path}: #${formId[1]} gives '${form}' as its own id`);
                }
                [modal, message].forEach((id) => {
                    if (!markup.includes(`id="${id}"`)) {
                        offenders.push(`${path}: #${formId[1]} names '${id}', which this file does not render`);
                    }
                });
            });
        });

        expect(offenders).toEqual([]);
        // A scan that matched nothing reports clean. These five dialogs are the
        // ones the rule exists for; if the tag scan stops seeing them, say so
        // here rather than pass silently.
        expect(inspected.sort()).toEqual([
            "src/Web/Views/partials/settings/connections/connection-modal.php#connection-form",
            "src/Web/Views/partials/settings/libraries/library-modal.php#library-form",
            "src/Web/Views/partials/settings/libraries/move-path-modal.php#move-path-form",
            "src/Web/Views/partials/settings/libraries/path-modal.php#path-form",
            "src/Web/Views/partials/settings/schedules/schedule-modal.php#schedule-form",
        ]);
    });

    it("settles the connection dialog through the shared helper too", () => {
        const source = readFileSync(join(ROOT, "web/assets/js/app/settings-connections.js"), "utf8");
        const registration = /"connections\.settle-form":\s*\([^)]*\)\s*=>\s*\{([\s\S]*?)\n {4}\},/.exec(source);

        expect(registration).not.toBeNull();
        expect(String(registration?.[1])).toContain("settleModalFormRequest(");
    });

    it("never settles a dialog from a scoped htmx listener without checking the origin", () => {
        /** @type {string[]} */
        const offenders = [];
        /** @type {string[]} */
        const inspected = [];

        allSources().filter(({path}) => path.endsWith(".js")).forEach(({path, source}) => {
            for (const match of source.matchAll(SCOPED_HTMX_LISTENER)) {
                const [, target, eventName, body] = match;
                // A body/document listener is deliberate delegation. It is
                // expected to sort out what it just heard, and other contracts
                // (combobox-close-ownership) govern how.
                if (DELEGATING_ROOTS.some((root) => target.includes(root))) {
                    continue;
                }
                inspected.push(`${path}: ${target} → ${eventName}`);
                if (SETTLES_A_DIALOG.test(body) && !CONSULTS_ORIGIN.test(body)) {
                    offenders.push(`${path}: ${target}.addEventListener("${eventName}") settles a dialog for any request beneath it`);
                }
            }
        });

        expect(offenders).toEqual([]);
        // Same reason as above. The matcher has to be seeing real listeners.
        expect(inspected.length).toBeGreaterThan(0);
    });
});
