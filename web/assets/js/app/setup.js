/**
 * The guided setup's page at /setup.
 *
 * A step that edits settings wraps them in `form[data-setup-form]`, which names the save it
 * posts to in `data-save-url`, the same save the settings page that holds them uses, or the
 * step's own save over the same services. A step may hold several, one per save, and each
 * posts only when it changed. The setup keeps no
 * state of its own: a first run commits a step and moves on, and a setup opened again writes
 * a step through its Save. Until then the step's rail entry and the foot say Unsaved changes.
 *
 * Leaving the step any other way, by a link in the step rail, Back, a link in the step's text,
 * a link in the top bar, or the browser's Back button, stores only what the person changed,
 * and asks only when that save is refused. A value the step proposes, such as Tabularr Address
 * taken from this browser or a suggested library that starts checked, stays a proposal until
 * Save or a first run's commit, and so do the defaults a first run's commit stores, so a step
 * the person only looked at stores nothing and is not marked set up. Skip, marked
 * `data-setup-skip`, leaves without saving, and asks first when the person changed the step.
 * The browser's Back leaves the page before a page can hold it, so a step with a form adds a
 * guard entry to the browser's history, and the browser's Back returns to the step's own entry
 * first, on the same page.
 *
 * A form may also carry:
 * - `data-setup-baseline`: what the settings hold, when the form opens with proposals such as
 *   checked suggestions, so the proposals count as unsaved changes.
 * - `data-setup-pending`: what it holds is work to start, such as a checked download, so it
 *   counts as changed whenever it holds anything.
 * - `data-setup-each="field"`: it posts once per value of that field.
 * - `data-setup-when="field=value"`: it posts only while that field holds that value.
 * - `data-setup-plain-http`: the page is served over plain HTTP and Network Access is not
 *   Anywhere, so a save that moves it to Anywhere asks the Security page's question first.
 * - `data-setup-changed-only`: it posts the fields it names, divided by spaces, or every field
 *   when it names none, only when their values differ from what the page took as stored, so a
 *   value that was changed somewhere else since the step opened stays as that change left it
 *   unless the person changes it here too.
 *
 * An input marked `data-setup-proposal` holds a value the settings do not hold yet. While it
 * still holds what the page drew, a way out of the step leaves it out of what it posts: a box
 * posts nothing, together with the fields of its `data-setup-proposal-row`, unless the person
 * changed one of those fields, such as a checked suggestion's mapping box, which makes the checkbox
 * the person's choice too. A text field posts nothing either, so its save keeps what the
 * settings hold, which may have changed in another tab since the step opened. A box that
 * `data-setup-checks-when` checks is a proposal too, because the person did not check it.
 *
 * Elsewhere in the step, `data-setup-when` shows an element and `data-setup-muted-when` dims
 * it, as `is-unavailable`, while the field holds the value. A box with
 * `data-setup-checks-when` follows a change of that field, checked when it moves to the value
 * and unchecked when it leaves it. An input with `data-setup-sets` writes its JSON map of
 * field to value into the step's hidden fields while it is checked or filled in, and a hidden
 * field nothing sets is disabled, so it posts nothing and the stored value stays. A radio the
 * page loaded checked writes nothing. A text field with `data-setup-when-changed` posts only a
 * value the page did not load with.
 *
 * A save that stops at a refusal has stored the forms before it. A retry posts what is left:
 * a form posts again only once its fields change, and a box of `data-setup-each` whose request
 * was taken is disabled.
 */

import {registerActions} from "app/actions";
import {confirmDialog} from "app/confirm";
import {emptyLineHtml} from "app/empty-state";
import {confirmPlainHttpAnywhere} from "app/settings-security";
import {postForm} from "app/csrf";
import {SETUP_FIELDS_DRAWN_EVENT, SETUP_STREAM_OPEN_EVENT} from "app/setup-events";
import {onMercureOpen} from "app/mercure-stream";
import {queuedReadMessage, showQueuedRead} from "app/queued-read";
import {toast} from "app/toast";
import {isolate, settingsPath} from "app/core";
import {spinnerHtml} from "app/spinner";
import {setValueTitle} from "app/value-title";

/** Where what a save queued waits for the next page. */
const QUEUED_KEY = "setup.queued";

/** The words the rail entry and the foot show while a step has unsaved changes. */
const UNSAVED_TEXT = "Unsaved changes";

/** What a refusal says when the save gave no reason of its own. */
const FAILED_TEXT = "The step was not saved. Try again, or open the settings page it names.";

/** What a save the server answered with the sign-in page says. */
const SIGNED_OUT_TEXT = "The step was not saved, because this browser is signed out. Sign in, then save it again.";

/** The refusal of a save whose question about plain HTTP was answered No. */
const DECLINED_TEXT = "Network Access stays as it was, because the question about plain HTTP was answered No.";

/** What a declined question about deleting the details a connection keeps leaves the step with. */
const DETAILS_DECLINED_TEXT = "Details to Keep stays as it was, because the question about deleting the details was answered No.";

/** The header a save answers with when it started a background job for each app's webhook. */
const WEBHOOK_JOBS_HEADER = "X-Tabularr-Webhook-Jobs";

/** The block that says what each app's webhook job did, which its attributes say for the commit. */
const WEBHOOK_RESULTS = "[data-setup-webhook-results]";

/** The event that draws the webhook results block again. */
const WEBHOOK_UPDATED_EVENT = "setup-webhooks-updated";

/** Joins the apps Save and Continue waits for into a list a person reads, such as "Radarr and Sonarr". */
const APP_LIST = new Intl.ListFormat("en", {style: "long", type: "conjunction"});

/**
 * The names of the apps Save and Continue waits for, from the JSON list the webhook block
 * carries. The button isolates each one, because a connection's name is the person's own text.
 *
 * @param {string} json
 * @returns {string[]}
 */
function waitedApps(json) {
    try {
        const names = JSON.parse(json);
        return Array.isArray(names) ? names.map((name) => String(name)) : [];
    } catch {
        return [];
    }
}

/** What the commit says when an app's webhook job failed and the block gave no line for it. */
const WEBHOOK_FAILED_TEXT = "An app did not save its webhook, and this step says which and why. Check that app, then press the button again, or press Skip.";

/** Whether a request that draws the webhook results block again runs now. */
let webhookDrawRuns = false;

/** Whether an update arrived while the webhook results block was being drawn, so it is drawn once more. */
let webhookDrawMissed = false;

/** Whether the last save started a background job for an app's webhook, so the commit waits for the results. */
let startedWebhookJobs = false;

/** What the First Scan step says in place of its figures when the count is not answered. */
const COUNT_FAILED_TEXT = "Tabularr could not count the new libraries and their files. Open this step again to count them again.";

/**
 * Each form's fields as the page loaded them, or as the last save wrote them.
 *
 * @type {WeakMap<HTMLFormElement, string>}
 */
let baselines = new WeakMap();

/**
 * Each form's fields as the settings hold them, which is its baseline without the proposals, so
 * a way out of the step posts a form only when the person changed it.
 *
 * @type {WeakMap<HTMLFormElement, string>}
 */
let held = new WeakMap();

/**
 * The forms a save has stored, so a retry leaves the ones that post without a change alone.
 *
 * @type {WeakSet<HTMLFormElement>}
 */
let stored = new WeakSet();

/** Set once the page is leaving on purpose, so the browser's own question stays quiet. */
let leaving = false;

/** Set while a way out of the step saves it, so a second click waits for the first. */
let leavingStep = false;

/**
 * Whether the step added its guard entry to the browser's history. The guard is a second
 * entry for the step's own address, so the browser's Back first returns to the step's own
 * entry on the same page, where the step saves before it goes back further.
 */
let guarded = false;

/** Set when a save reloads the step, which happens once the browser is back on the step's own entry. */
let reloadOnReturn = false;

/** The state of the guard entry. */
const GUARD_STATE = Object.freeze({setupGuard: true});

/** @returns {HTMLFormElement[]} */
function setupForms() {
    return [...document.querySelectorAll("form[data-setup-form]")]
        .filter((form) => form instanceof HTMLFormElement);
}

/**
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function snapshot(form) {
    const fields = new URLSearchParams();
    new FormData(form).forEach((value, key) => fields.append(key, String(value)));
    return fields.toString();
}

/**
 * Takes the fields `names` lists as what the settings hold, and leaves the rest of the form's
 * baseline as it is.
 *
 * @param {HTMLFormElement} form
 * @param {string[]} names
 */
function adoptDrawnFields(form, names) {
    for (const [map, drawn] of [[baselines, new FormData(form)], [held, heldFields(form)]]) {
        const baseline = new URLSearchParams(map.get(form) ?? "");
        names.forEach((name) => baseline.delete(name));
        drawn.forEach((value, key) => {
            if (names.includes(key)) {
                baseline.append(key, String(value));
            }
        });
        map.set(form, baseline.toString());
    }
}

/**
 * Whether a field still holds what the page drew.
 *
 * @param {Element} field
 * @returns {boolean}
 */
function holdsWhatWasDrawn(field) {
    if (field instanceof HTMLInputElement) {
        return field.type === "checkbox" || field.type === "radio"
            ? field.checked === field.defaultChecked
            : field.value === field.defaultValue;
    }
    if (field instanceof HTMLSelectElement) {
        return [...field.options].every((option) => option.selected === option.defaultSelected);
    }
    return !(field instanceof HTMLTextAreaElement) || field.value === field.defaultValue;
}

/**
 * Whether a proposal still holds what the page drew, so the person did not change it. A box
 * whose `data-setup-proposal-row` holds a field the person changed, such as a folder typed into
 * a checked suggestion's mapping box, is the person's choice too, though its checkbox was not touched.
 *
 * @param {HTMLInputElement} input
 * @returns {boolean}
 */
function untouchedProposal(input) {
    if (!input.hasAttribute("data-setup-proposal") || input.disabled || !holdsWhatWasDrawn(input)) {
        return false;
    }
    const row = input.type === "checkbox" || input.type === "radio" ? input.closest("[data-setup-proposal-row]") : null;
    return row === null || [...row.querySelectorAll("input[name], select[name], textarea[name]")]
        .every((field) => field === input || holdsWhatWasDrawn(field));
}

/**
 * Takes each proposal the person did not change out of `fields`, so a save keeps what the
 * settings hold for it. A checked box comes out with the fields of its row, and so does a text field.
 *
 * @param {HTMLFormElement} form
 * @param {FormData} fields
 * @returns {FormData}
 */
function withoutProposals(form, fields) {
    form.querySelectorAll("input[data-setup-proposal]").forEach((input) => {
        if (!(input instanceof HTMLInputElement) || !untouchedProposal(input) || input.name === "") {
            return;
        }
        if (input.type === "checkbox" || input.type === "radio") {
            if (!input.checked) {
                return;
            }
            const kept = fields.getAll(input.name).filter((value) => String(value) !== input.value);
            fields.delete(input.name);
            kept.forEach((value) => fields.append(input.name, value));
            input.closest("[data-setup-proposal-row]")?.querySelectorAll("input[name], select[name], textarea[name]").forEach((other) => {
                if (other !== input && "name" in other && typeof other.name === "string") {
                    fields.delete(other.name);
                }
            });
            return;
        }
        fields.delete(input.name);
    });
    return fields;
}

/**
 * A form's fields without the proposals the person did not change.
 *
 * @param {HTMLFormElement} form
 * @returns {FormData}
 */
function heldFields(form) {
    return withoutProposals(form, new FormData(form));
}

/**
 * @param {FormData} fields
 * @returns {string}
 */
function serialized(fields) {
    const params = new URLSearchParams();
    fields.forEach((value, key) => params.append(key, String(value)));
    return params.toString();
}

/**
 * A snapshot ordered by field name, so the place a field is drawn in changes nothing.
 *
 * @param {string} fields
 * @returns {string}
 */
function ordered(fields) {
    const sorted = new URLSearchParams(fields);
    sorted.sort();
    return sorted.toString();
}

/**
 * The value each field of the step holds now, the first one where a name repeats.
 *
 * @returns {Map<string, string>}
 */
function stepValues() {
    /** @type {Map<string, string>} */
    const values = new Map();
    for (const form of setupForms()) {
        new FormData(form).forEach((value, key) => {
            if (!values.has(key)) {
                values.set(key, String(value));
            }
        });
    }
    return values;
}

/**
 * Whether a `field=value` condition holds for the step's fields.
 *
 * @param {string} condition
 * @param {Map<string, string>} values
 * @returns {boolean}
 */
function holds(condition, values) {
    const at = condition.indexOf("=");
    return at > 0 && (values.get(condition.slice(0, at)) ?? "") === condition.slice(at + 1);
}

/**
 * Whether this form has something to post.
 *
 * @param {HTMLFormElement} form
 * @param {Map<string, string>} values
 * @returns {boolean}
 */
function formChanged(form, values) {
    const when = form.dataset.setupWhen;
    if (when !== undefined && !holds(when, values)) {
        return false;
    }
    return ordered(snapshot(form)) !== ordered(baselines.get(form) ?? "");
}

/**
 * Whether the form holds the results of each app's webhook job and the last run of those jobs
 * failed. The step then stayed with its button ready, and the form counts as saved, so Save posts
 * it again, which runs the failed app's job again, rather than moving on with its webhook missing.
 *
 * @param {HTMLFormElement} form
 * @returns {boolean}
 */
function retriesWebhookJobs(form) {
    const block = form.querySelector(WEBHOOK_RESULTS);
    return block instanceof HTMLElement && block.dataset.setupWebhookState === "failed";
}

/**
 * Whether the person changed this form, so a way out of the step posts it. A proposal that
 * still holds what the page drew is no change.
 *
 * @param {HTMLFormElement} form
 * @param {Map<string, string>} values
 * @returns {boolean}
 */
function personChanged(form, values) {
    const when = form.dataset.setupWhen;
    if (when !== undefined && !holds(when, values)) {
        return false;
    }
    return ordered(serialized(heldFields(form))) !== ordered(held.get(form) ?? "");
}

/**
 * Whether the step's fields differ from what the settings hold.
 *
 * @returns {boolean}
 */
export function setupHasUnsavedChanges() {
    const values = stepValues();
    return setupForms().some((form) => formChanged(form, values));
}

/**
 * Whether the person changed anything on the step, which a way out of it stores.
 *
 * @returns {boolean}
 */
export function setupHasChangesByThePerson() {
    const values = stepValues();
    return setupForms().some((form) => personChanged(form, values));
}

/**
 * The map of field to value an input sets, or an empty one when it sets nothing readable.
 *
 * @param {HTMLInputElement} input
 * @returns {Record<string, string>}
 */
function setsOf(input) {
    try {
        const sets = JSON.parse(input.dataset.setupSets ?? "{}");
        return sets !== null && typeof sets === "object" ? sets : {};
    } catch {
        return {};
    }
}

/**
 * Writes each active `data-setup-sets` map into the step's hidden fields, and disables the
 * fields no active input sets.
 *
 * @param {HTMLElement} page
 */
function applySetters(page) {
    /** @type {Map<string, string>} */
    const next = new Map();
    page.querySelectorAll("input[data-setup-sets]").forEach((input) => {
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        const active = input.type === "radio" || input.type === "checkbox"
            ? input.checked && !(input.type === "radio" && input.defaultChecked)
            : input.value !== "";
        for (const [field, value] of Object.entries(setsOf(input))) {
            if (active) {
                next.set(field, String(value));
            } else if (!next.has(field)) {
                next.set(field, "");
            }
        }
    });
    next.forEach((value, field) => {
        page.querySelectorAll(`input[type="hidden"][name="${CSS.escape(field)}"]`).forEach((hidden) => {
            if (hidden instanceof HTMLInputElement) {
                hidden.value = value;
                hidden.disabled = value === "";
            }
        });
    });
}

/**
 * Shows, hides and dims the step's elements by the conditions they carry. A form's own
 * condition decides only whether it posts.
 *
 * @param {HTMLElement} page
 */
function applyConditions(page) {
    const values = stepValues();
    page.querySelectorAll("[data-setup-when]").forEach((element) => {
        if (element instanceof HTMLElement && !(element instanceof HTMLFormElement)) {
            element.hidden = !holds(element.dataset.setupWhen ?? "", values);
        }
    });
    page.querySelectorAll("[data-setup-muted-when]").forEach((element) => {
        if (element instanceof HTMLElement) {
            element.classList.toggle("is-unavailable", holds(element.dataset.setupMutedWhen ?? "", values));
        }
    });
}

/**
 * Checks or unchecks each box whose `data-setup-checks-when` names the field that just changed.
 *
 * @param {HTMLElement} page
 * @param {EventTarget | null} target
 */
function followChoice(page, target) {
    if (!(target instanceof HTMLInputElement) || target.name === "") {
        return;
    }
    const values = stepValues();
    page.querySelectorAll("input[data-setup-checks-when]").forEach((box) => {
        const condition = box instanceof HTMLInputElement ? box.dataset.setupChecksWhen ?? "" : "";
        if (box instanceof HTMLInputElement && !box.disabled && condition.startsWith(`${target.name}=`)) {
            box.checked = holds(condition, values);
            // The person did not check it, so it stays a proposal a way out leaves alone.
            if (box.hasAttribute("data-setup-proposal")) {
                box.defaultChecked = box.checked;
            }
        }
    });
}

/**
 * Marks the active rail entry and the foot with the step's unsaved state, and enables Save
 * while there is something to save or while the step is not set up, which its Save marks as
 * `data-setup-unset`, so a step whose settings were made elsewhere can always be saved.
 *
 * @param {boolean} unsaved
 */
function showUnsaved(unsaved) {
    const entry = document.querySelector(".setup-rail__step.is-active");
    const state = entry?.querySelector(".setup-rail__state");
    if (entry && state instanceof HTMLElement) {
        if (state.dataset.savedState === undefined) {
            state.dataset.savedState = state.textContent ?? "";
        }
        entry.classList.toggle("is-unsaved", unsaved);
        state.textContent = unsaved ? UNSAVED_TEXT : state.dataset.savedState;
    }
    const status = document.querySelector("[data-setup-unsaved]");
    if (status instanceof HTMLElement) {
        status.hidden = !unsaved;
    }
    const save = document.querySelector('[data-action="setup.save"]');
    if (save instanceof HTMLButtonElement) {
        save.disabled = !unsaved && !save.hasAttribute("data-setup-unset");
    }
}

/**
 * Leaves for `url`. A guarded step leaves by replacing its guard entry, so the browser's Back
 * on the next page returns to the step in one press. A step that reloads itself first goes
 * back to its own entry, so the reloaded step adds a fresh guard there.
 *
 * @param {string} url
 */
function leaveFor(url) {
    leaving = true;
    if (!guarded || history.state?.setupGuard !== true) {
        window.location.assign(url);
        return;
    }
    if (url === window.location.href) {
        reloadOnReturn = true;
        history.back();
        return;
    }
    window.location.replace(url);
}

/**
 * The refusal a save answered with, or "" when it took the change.
 *
 * The settings saves answer a refusal as a status line in a 200, and the connection save as
 * JSON with an error status. No save redirects, so an answer that did came from the sign-in
 * page the browser was sent to, and nothing was saved.
 *
 * @param {Response} response
 * @returns {Promise<string>}
 */
async function refusalOf(response) {
    if (response.redirected) {
        return SIGNED_OUT_TEXT;
    }
    if (!response.ok) {
        // A step's own save and a connection save refuse with a status and name why in JSON.
        const answer = typeof response.json === "function" ? await response.json().catch(() => null) : null;
        return typeof answer?.error === "string" && answer.error !== "" ? answer.error : FAILED_TEXT;
    }
    const body = typeof response.text === "function" ? await response.text() : "";
    if (body === "") {
        return "";
    }
    const status = new DOMParser().parseFromString(body, "text/html")
        .querySelector('.inline-status--error, [data-database-action-state="error"]');
    if (status === null) {
        return "";
    }
    return (status.textContent ?? "").replace(/\s+/g, " ").trim() || FAILED_TEXT;
}

/** The body event after which the top bar fetches its pages again, which the save of a feature switch names. */
export const TOPBAR_PAGES_EVENT = "topbar-pages-changed";

/**
 * Raises the top bar's event when a save's answer names it in `HX-Trigger`, such as the
 * Features step's save after a switch changed, so the bar and its Pages menu follow at once in
 * this tab even while the Mercure hub is away. htmx reads that header of its own requests
 * alone, and this save is sent with fetch.
 *
 * @param {Response} response
 * @param {HTMLElement} [body]
 */
export function raiseTopbarRefresh(response, body = document.body) {
    const names = (response.headers.get("HX-Trigger") ?? "").split(",").map((name) => name.trim());
    if (names.includes(TOPBAR_PAGES_EVENT)) {
        body.dispatchEvent(new CustomEvent(TOPBAR_PAGES_EVENT, {bubbles: true}));
    }
}

/**
 * Posts one request.
 *
 * @param {string} url
 * @param {FormData} fields
 * @returns {Promise<string>} Why the settings refused the change, or "" when they took it.
 */
async function post(url, fields) {
    let refusal = FAILED_TEXT;
    let queued = "";
    try {
        const response = await postForm(url, fields);
        refusal = await refusalOf(response);
        queued = queuedReadMessage(response);
        if (refusal === "") {
            raiseTopbarRefresh(response);
            startedWebhookJobs = startedWebhookJobs || Number(response.headers.get(WEBHOOK_JOBS_HEADER) ?? "0") > 0;
        }
    } catch {
        // A network failure reads as a refusal below.
    }
    if (refusal === "") {
        keepForNextPage(queued);
    }
    return refusal;
}

/**
 * Keeps what a save queued until the next page shows it, because a save that takes the step
 * leaves the page. A browser that stores nothing shows it nowhere.
 *
 * @param {string} message
 */
function keepForNextPage(message) {
    if (message === "") {
        return;
    }
    try {
        window.sessionStorage.setItem(QUEUED_KEY, message);
    } catch {
        // The task is queued either way.
    }
}

/** Shows what the save before this page queued. */
function showKept() {
    try {
        const message = window.sessionStorage.getItem(QUEUED_KEY);
        window.sessionStorage.removeItem(QUEUED_KEY);
        showQueuedRead(message);
    } catch {
        // Nothing was kept.
    }
}

/**
 * A form's fields without the text fields that post only when they changed and did not, and,
 * in a form marked `data-setup-changed-only`, without each field it names, or each field when it
 * names none, that did not change.
 *
 * @param {HTMLFormElement} form
 * @returns {FormData}
 */
function fieldsOf(form) {
    const fields = new FormData(form);
    const changedOnly = form.dataset.setupChangedOnly;
    if (changedOnly !== undefined) {
        const named = changedOnly.trim() === "" ? null : new Set(changedOnly.trim().split(/\s+/));
        const baseline = new URLSearchParams(baselines.get(form) ?? "");
        for (const name of new Set(fields.keys())) {
            if ((named === null || named.has(name))
                && JSON.stringify(fields.getAll(name).map(String)) === JSON.stringify(baseline.getAll(name))) {
                fields.delete(name);
            }
        }
    }
    form.querySelectorAll("[data-setup-when-changed]").forEach((input) => {
        if (input instanceof HTMLInputElement && input.value === input.defaultValue) {
            fields.delete(input.name);
        }
    });
    return fields;
}

/**
 * Posts one form: its fields, or one request per value of its `data-setup-each` field. Each
 * box whose request was taken stays checked and is disabled, so it posts once. A way out of the
 * step leaves out each proposal the person did not change.
 *
 * @param {HTMLFormElement} form
 * @param {boolean} forLeave Whether a way out of the step posts it, rather than its Save or commit.
 * @returns {Promise<string>} Why the settings refused a request, or "" when they took every one.
 */
async function postAll(form, forLeave) {
    const url = form.dataset.saveUrl ?? "";
    const each = form.dataset.setupEach;
    if (each === undefined) {
        const fields = forLeave ? withoutProposals(form, fieldsOf(form)) : fieldsOf(form);
        // A move to Anywhere from a page served over plain HTTP is saved once the person
        // confirms it, as the Security page asks. A declined dialog sends nothing.
        // A move of Details to Keep to Standard deletes the details a connection keeps, so it is
        // saved once the person confirms it, as the connection dialog asks. A declined question
        // sends nothing.
        if (form.querySelector("[data-setup-details-drop]") !== null && !await confirmDetailsDrop(form, fields)) {
            return DETAILS_DECLINED_TEXT;
        }
        const opensOverPlainHttp = form.hasAttribute("data-setup-plain-http") && fields.get("network_access") === "anywhere";
        if (opensOverPlainHttp) {
            if (!await confirmPlainHttpAnywhere()) {
                return DECLINED_TEXT;
            }
            fields.set("accept_plain_http", "1");
        }
        const refusal = await post(url, fields);
        if (refusal === "" && opensOverPlainHttp) {
            form.removeAttribute("data-setup-plain-http");
        }
        return refusal;
    }
    for (const value of (forLeave ? heldFields(form) : new FormData(form)).getAll(each)) {
        const fields = new FormData();
        fields.append(each, value);
        const refusal = await post(url, fields);
        if (refusal !== "") {
            return refusal;
        }
        form.querySelectorAll(`input[name="${CSS.escape(each)}"]`).forEach((box) => {
            if (box instanceof HTMLInputElement && box.value === value) {
                box.disabled = true;
            }
        });
    }
    return "";
}

/**
 * Asks before a post that moves Details to Keep to Standard on a provider whose connections
 * keep details, which its choice names in `data-setup-details-drop` with the sentence that says
 * what the save deletes. Any other post goes on without asking.
 *
 * @param {HTMLFormElement} form
 * @param {FormData} fields What the form posts.
 * @returns {Promise<boolean>} Whether the post goes on.
 */
async function confirmDetailsDrop(form, fields) {
    for (const group of form.querySelectorAll("[data-setup-details-drop]")) {
        const choice = group.querySelector('input[type="radio"]');
        if (!(group instanceof HTMLElement) || !(choice instanceof HTMLInputElement) || fields.get(choice.name) !== "standard") {
            continue;
        }
        const confirmed = await confirmDialog({
            title: "Keep Standard Details",
            variant: "warning",
            okLabel: "Save and Delete Details",
            okVariant: "danger",
            message: group.dataset.setupDetailsDrop ?? "",
        });
        if (!confirmed) {
            return false;
        }
    }
    return true;
}

/**
 * Makes what a form holds what the settings hold, once its save took it. The card that was
 * picked now sets nothing, and the one the page loaded with sets its keys again.
 *
 * @param {HTMLFormElement} form
 */
function settle(form) {
    form.querySelectorAll("input").forEach((input) => {
        if (input.type === "radio" && input.hasAttribute("data-setup-sets")) {
            input.defaultChecked = input.checked;
        }
        if (input.hasAttribute("data-setup-when-changed")) {
            input.defaultValue = input.value;
        }
    });
    const page = form.closest("[data-setup-page]");
    if (page instanceof HTMLElement) {
        applySetters(page);
    }
}

/**
 * Posts each changed form to the save its settings page uses, the forms that start work
 * last, and stops at the first refusal. A first run's commit also posts each form marked
 * `data-setup-commit-always`, whose defaults are not stored until it saves. A way out of the
 * step posts only the forms the person changed, without the proposals they did not change.
 *
 * @param {boolean} [withDefaults] Whether the forms marked to save on commit post unchanged too.
 * @param {boolean} [forLeave] Whether a way out of the step saves it, rather than Save or a commit.
 * @returns {Promise<string>} Why the settings refused a change, or "" when they took every one.
 */
async function saveStep(withDefaults = false, forLeave = false) {
    const values = stepValues();
    const changed = setupForms().filter((form) => forLeave
        ? personChanged(form, values)
        : formChanged(form, values) || retriesWebhookJobs(form) || (withDefaults && form.hasAttribute("data-setup-commit-always") && !stored.has(form)));
    const queue = [
        ...changed.filter((form) => !form.hasAttribute("data-setup-pending")),
        ...changed.filter((form) => form.hasAttribute("data-setup-pending")),
    ];
    for (const form of queue) {
        const refusal = await postAll(form, forLeave);
        if (refusal !== "") {
            return refusal;
        }
        settle(form);
        if (forLeave) {
            held.set(form, serialized(heldFields(form)));
            // A form left with no proposal is stored as it stands, and one that still holds a
            // proposal keeps it unsaved for Save.
            if (ordered(held.get(form) ?? "") === ordered(snapshot(form))) {
                baselines.set(form, snapshot(form));
                stored.add(form);
            }
            continue;
        }
        // Save stored the proposals, so they are what the settings hold now.
        form.querySelectorAll("input[data-setup-proposal]").forEach((input) => input.removeAttribute("data-setup-proposal"));
        baselines.set(form, snapshot(form));
        held.set(form, snapshot(form));
        stored.add(form);
    }
    return "";
}

/**
 * Says why a save the person pressed was refused. A declined question about plain HTTP was
 * the person's own answer, so it says nothing.
 *
 * @param {string} refusal
 */
function sayRefusal(refusal) {
    if (refusal !== "" && refusal !== DECLINED_TEXT) {
        toast.error(refusal);
    }
}

/** @returns {boolean} Whether this is a first run, whose foot commits each step. */
function isFirstRun() {
    return document.querySelector('[data-action="setup.commit"]') !== null;
}

/**
 * Whether leaving the step saves it, which it does when the person changed something on it. A
 * step without a form, such as First Scan, has nothing to save.
 *
 * @returns {boolean}
 */
function leaveSaves() {
    return setupForms().length > 0 && setupHasChangesByThePerson();
}

/**
 * Stores what the person changed on the step before a way out leaves it. The step counts as
 * saved in Setup only when nothing it shows is left unsaved, so a proposal or a first run's
 * defaults that were not stored keep it from being marked set up.
 *
 * @returns {Promise<string>} Why the save was refused, or "" when what the person changed is stored.
 */
async function saveForLeave() {
    const refusal = await saveStep(false, true);
    if (refusal === "" && !setupHasUnsavedChanges() && !firstRunDefaultsUnsaved()) {
        await markSaved();
    }
    return refusal;
}

/** @returns {boolean} Whether a first run's commit would still store defaults no save has stored yet. */
function firstRunDefaultsUnsaved() {
    return isFirstRun() && setupForms().some((form) => form.hasAttribute("data-setup-commit-always") && !stored.has(form));
}

/** @returns {string} The step's name, as the step rail shows it. */
function stepLabel() {
    const page = document.querySelector("[data-setup-page]");
    return page instanceof HTMLElement && page.dataset.setupLabel ? page.dataset.setupLabel : "this";
}

/**
 * Asks whether to leave the step without its changes. The question names the step, says why
 * the changes would be lost, and offers to stay on the step.
 *
 * @param {string} message Why leaving loses the changes.
 * @param {string} [detail] What the refused save answered.
 * @returns {Promise<boolean>} Whether the person chose Discard Changes.
 */
function askDiscard(message, detail = "") {
    return confirmDialog({
        title: `Discard the changes to the ${stepLabel()} step?`,
        message,
        detail,
        variant: "warning",
        okLabel: "Discard Changes",
        cancelLabel: "Stay on This Step",
        initialFocus: "cancel",
    });
}

/**
 * Settles a way out of the step before it leaves. Skip asks first when the step has changes,
 * and every other way saves the step and asks only when the save is refused.
 *
 * @param {boolean} skip Whether the way out is Skip, which saves nothing.
 * @returns {Promise<boolean>} Whether to go on leaving.
 */
async function settleLeave(skip) {
    const label = stepLabel();
    if (skip) {
        return !setupHasChangesByThePerson()
            || askDiscard(`Skip leaves the ${label} step without saving it, so the changes made on it are lost.`);
    }
    const refusal = await saveForLeave();
    if (refusal === "") {
        return true;
    }
    return askDiscard(
        `Tabularr could not save the ${label} step, so leaving it now loses the changes that were not saved. Stay on the step to correct them, or discard them and leave.`,
        refusal === DECLINED_TEXT ? "" : refusal,
    );
}

/**
 * Whether following the link replaces this page. A link to a spot on this page, one that opens
 * another tab, and a click with a modifier or another button keep the step, so none asks.
 *
 * @param {HTMLAnchorElement} link
 * @param {MouseEvent} event
 * @returns {boolean}
 */
function leavesThisTab(link, event) {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return false;
    }
    if ((link.target !== "" && link.target !== "_self") || link.hasAttribute("download")) {
        return false;
    }
    const to = new URL(link.href, document.baseURI);
    const here = new URL(document.baseURI);
    return !(to.hash !== "" && to.origin === here.origin && to.pathname === here.pathname && to.search === here.search);
}

/**
 * Settles the step before a link leaves it, then follows the link. Every link on the page
 * counts, the step rail, Back, the links in the step's text, and those of the top bar outside
 * the step, and Skip leaves without saving. A click while an earlier way out still saves waits for that one. A guarded step
 * follows every link itself, so the link replaces the guard entry.
 *
 * @param {MouseEvent} event
 * @returns {Promise<void>}
 */
async function leaveByLink(event) {
    const target = event.target instanceof Element ? event.target : null;
    const link = target?.closest("a[href]");
    if (event.defaultPrevented || !(link instanceof HTMLAnchorElement) || !leavesThisTab(link, event)) {
        return;
    }
    if (leavingStep) {
        event.preventDefault();
        return;
    }
    const skip = link.hasAttribute("data-setup-skip");
    if (skip ? !setupHasChangesByThePerson() : !leaveSaves()) {
        if (guarded && history.state?.setupGuard === true) {
            event.preventDefault();
            leaveFor(link.href);
        }
        return;
    }
    event.preventDefault();
    leavingStep = true;
    try {
        if (await settleLeave(skip)) {
            leaveFor(link.href);
        }
    } finally {
        leavingStep = false;
    }
}

/**
 * Adds the guard entry to the browser's history, on a step with a form.
 *
 * A page the browser loads on a guard entry, after a Reload or a Back from another page,
 * takes that entry up as its own guard, because the entry behind it is the step's own and
 * belongs to the same page, so the browser's Back from there still arrives as a `popstate`.
 * A step on the first entry of its tab adds no guard, because the browser's Back has nowhere
 * to go from there, and a guard would only enable the desktop window's Back button to save
 * the step and stay. A browser without the Navigation API counts the entries instead.
 */
function addGuard() {
    guarded = false;
    reloadOnReturn = false;
    if (setupForms().length === 0) {
        return;
    }
    if (history.state?.setupGuard === true) {
        guarded = true;
        return;
    }
    const navigation = /** @type {any} */ (window).navigation;
    const canGoBack = typeof navigation?.canGoBack === "boolean" ? navigation.canGoBack : history.length > 1;
    if (!canGoBack) {
        return;
    }
    history.pushState(GUARD_STATE, "");
    guarded = true;
}

/** @param {MouseEvent} event */
function onDocumentClick(event) {
    void leaveByLink(event);
}

/**
 * Settles the step when the browser's Back returns from its guard entry to its own entry,
 * then goes back on. The step stays, with its guard added again, when the person chooses
 * Stay on This Step.
 *
 * @param {PopStateEvent} event
 */
function returnFromGuard(event) {
    if (!guarded || event.state?.setupGuard === true) {
        return;
    }
    if (reloadOnReturn) {
        window.location.reload();
        return;
    }
    if (leaving) {
        return;
    }
    if (leavingStep) {
        history.pushState(GUARD_STATE, "");
        return;
    }
    if (!leaveSaves()) {
        leaving = true;
        history.back();
        return;
    }
    leavingStep = true;
    void settleLeave(false).then((go) => {
        leavingStep = false;
        if (go) {
            leaving = true;
            history.back();
            return;
        }
        history.pushState(GUARD_STATE, "");
    });
}

/**
 * Says in place of the First Scan step's figures that the count failed, when its request is
 * refused, fails, or runs out of time.
 *
 * @param {Event} event
 */
function sayCountFailed(event) {
    const tiles = event.target;
    if (!(tiles instanceof HTMLElement) || !tiles.matches("[data-setup-estimate]")) {
        return;
    }
    tiles.removeAttribute("aria-busy");
    tiles.innerHTML = emptyLineHtml(COUNT_FAILED_TEXT, {icon: "status-warning", error: true});
    tiles.classList.add("setup-tiles--done");
}

/**
 * Saves the step when it changed, or always when the step marks its form
 * `data-setup-commit-always` because its defaults are not stored yet, then moves on.
 *
 * @param {HTMLElement} element The commit button, which names the next place. It is off while
 *     the step saves, so a second press posts nothing.
 * @returns {Promise<void>}
 */
async function commitStep(element) {
    if (!(element instanceof HTMLButtonElement)) {
        return;
    }
    element.disabled = true;
    const always = setupForms().some((form) => form.hasAttribute("data-setup-commit-always"));
    if (always || setupHasUnsavedChanges() || setupForms().some(retriesWebhookJobs)) {
        const refusal = await saveStep(always);
        if (refusal !== "") {
            sayRefusal(refusal);
            element.disabled = false;
            return;
        }
    }
    await markSaved();
    if (!(await webhookJobsSucceeded(element))) {
        element.disabled = false;
        return;
    }
    leaveFor(element.dataset.nextUrl ?? window.location.href);
}

/**
 * Waits, after a save that started a background job for each app's webhook, until every job
 * ended, so one press saves the step and moves on. While the jobs run the button stays off and
 * busy and names the apps it waits for, and the results block shows each app's line as its job
 * ends. A failed job keeps the step, with a toast that names the app and why, so the button can
 * be pressed again. Skip still leaves the step, and the jobs go on.
 *
 * Each job ends by itself within its own limit, and a job that ended without saying so reads as
 * failed once that limit passes, so the block is read once more at the limit it names, in case
 * no live update says it ended.
 *
 * @param {HTMLButtonElement} button The button that saved the step.
 * @returns {Promise<boolean>} Whether the step may move on: no job was started, or every one succeeded.
 */
async function webhookJobsSucceeded(button) {
    if (!startedWebhookJobs) {
        return true;
    }
    startedWebhookJobs = false;
    // The save took every change, so the foot and the rail stop saying that some are unsaved.
    showUnsaved(setupHasUnsavedChanges());
    const label = Array.from(button.childNodes, (node) => node.cloneNode(true));
    button.disabled = true;
    button.setAttribute("aria-busy", "true");
    const outcome = await new Promise((resolve) => {
        let limit = 0;
        let waits = "";
        const read = () => {
            const block = document.querySelector(WEBHOOK_RESULTS);
            const state = block instanceof HTMLElement ? block.dataset.setupWebhookState ?? "none" : "none";
            if (state !== "running" || !(block instanceof HTMLElement)) {
                document.body.removeEventListener("htmx:afterSettle", read);
                window.clearTimeout(limit);
                resolve(state === "failed" ? block?.getAttribute("data-setup-webhook-failed") || WEBHOOK_FAILED_TEXT : "");
                return;
            }
            const names = block.dataset.setupWebhookWaits ?? "";
            if (names !== waits) {
                waits = names;
                // The names can be long, so the label is cut inside the button's room and the
                // whole of it is the button's tooltip.
                const text = `Waiting for ${APP_LIST.format(waitedApps(names).map((name) => isolate(name)))}`;
                const cut = document.createElement("span");
                cut.className = "btn__cut";
                cut.textContent = text;
                button.innerHTML = spinnerHtml();
                button.append(" ", cut);
                button.classList.add("btn--cut");
                setValueTitle(button, text);
            }
            window.clearTimeout(limit);
            limit = window.setTimeout(() => {
                document.body.dispatchEvent(new CustomEvent(WEBHOOK_UPDATED_EVENT, {bubbles: true}));
            }, Math.max(1, Number(block.dataset.setupWebhookSeconds ?? "0")) * 1000);
        };
        document.body.addEventListener("htmx:afterSettle", read);
        // The block is drawn again now, so it shows the save's run and says where it stands.
        document.body.dispatchEvent(new CustomEvent(WEBHOOK_UPDATED_EVENT, {bubbles: true}));
    });
    button.replaceChildren(...label);
    button.classList.remove("btn--cut");
    setValueTitle(button, "");
    button.removeAttribute("aria-busy");
    if (outcome !== "") {
        toast.error(outcome);
        return false;
    }
    return true;
}

/**
 * Notes an update of the webhook results that arrives while the block is being drawn. htmx draws
 * the block by replacing it, and an update that arrives during the request waits on the block
 * the request replaces, so htmx drops it. Jobs that end at the same moment send their updates
 * together, so without this the last job to end would show as running until the job limit.
 * It listens in the capture phase, so it runs before htmx starts the request for the same update.
 *
 * @param {Event} event
 */
function noteWebhookUpdate(event) {
    if (event.type === WEBHOOK_UPDATED_EVENT) {
        webhookDrawMissed ||= webhookDrawRuns;
        return;
    }
    if (event.target instanceof Element && event.target.matches(WEBHOOK_RESULTS)) {
        webhookDrawRuns = true;
    }
}

/**
 * Draws the webhook results block once more when an update arrived while it was being drawn.
 * A request that was answered ends with the settle of the block it drew, and a request that
 * failed with its own end, because the block it was sent from is still on the page then.
 *
 * @param {Event} event
 */
function endWebhookDraw(event) {
    if (!(event.target instanceof Element) || !event.target.matches(WEBHOOK_RESULTS)) {
        return;
    }
    webhookDrawRuns = false;
    if (webhookDrawMissed) {
        webhookDrawMissed = false;
        document.body.dispatchEvent(new CustomEvent(WEBHOOK_UPDATED_EVENT, {bubbles: true}));
    }
}

/**
 * Records that the person saved this step, which its rail mark needs. A refusal leaves the
 * mark off and keeps what the step saved, so it never stops the step.
 *
 * @returns {Promise<void>}
 */
async function markSaved() {
    const step = document.querySelector("[data-setup-page]");
    if (!(step instanceof HTMLElement) || !step.dataset.setupStep) {
        return;
    }
    try {
        await postForm(`/setup/${encodeURIComponent(step.dataset.setupStep)}/saved`, new FormData());
    } catch {
        // The rail shows the step without its mark, and the next save tries again.
    }
}

/**
 * Writes the step and marks it saved, then moves on to the next step that is not set up,
 * which the Save button names, or Summary when every step is.
 *
 * @param {HTMLElement} element The Save button, which names where it moves on to.
 * @returns {Promise<void>}
 */
async function saveAndMoveOn(element) {
    if (!(element instanceof HTMLButtonElement)) {
        return;
    }
    element.disabled = true;
    const refusal = await saveStep();
    if (refusal === "") {
        await markSaved();
        if (!(await webhookJobsSucceeded(element))) {
            element.disabled = false;
            return;
        }
        leaveFor(element.dataset.nextUrl ?? window.location.href);
        return;
    }
    sayRefusal(refusal);
    element.disabled = false;
}

/**
 * Saves what the step's forms hold, then queues the first scan through the step's own request
 * and moves on to the next place, so the scan reads each file as the step's Detailed MediaInfo
 * choice says. A refused save starts no scan. A scan of those libraries that already runs
 * answers 409 and moves on too.
 *
 * @param {HTMLElement} element The Start Scan button, which names its request and the next place.
 * @returns {Promise<void>}
 */
async function startScan(element) {
    if (!(element instanceof HTMLButtonElement)) {
        return;
    }
    element.disabled = true;
    if (setupHasUnsavedChanges()) {
        const refusal = await saveStep();
        if (refusal !== "") {
            sayRefusal(refusal);
            element.disabled = false;
            return;
        }
    }
    try {
        const response = await postForm(element.dataset.startUrl ?? "", new FormData());
        if (response.ok || response.status === 409) {
            leaveFor(element.dataset.nextUrl ?? window.location.href);
            return;
        }
    } catch {
        // A network failure reads as a refusal below.
    }
    toast.error("The first scan did not start. Try again, or press Scan on " + settingsPath("Libraries") + ".");
    element.disabled = false;
}

/**
 * Starts the setup page: records what the settings hold, and watches the step's fields.
 *
 * @returns {void}
 */
export function initSetupPage() {
    const page = document.querySelector("[data-setup-page]");
    if (!(page instanceof HTMLElement)) {
        return;
    }
    leaving = false;
    leavingStep = false;
    showKept();
    applySetters(page);
    applyConditions(page);
    baselines = new WeakMap();
    held = new WeakMap();
    stored = new WeakSet();
    for (const form of setupForms()) {
        const pending = form.hasAttribute("data-setup-pending");
        baselines.set(form, pending ? "" : form.dataset.setupBaseline ?? snapshot(form));
        held.set(form, pending ? "" : serialized(heldFields(form)));
        form.addEventListener("submit", (event) => event.preventDefault());
    }
    // On a setup opened again, a baseline the fields differ from, as proposals do, shows as
    // unsaved from the start, so Save stores them, and a step that is not set up offers Save
    // with nothing changed.
    if (document.querySelector("[data-setup-unsaved]")) {
        showUnsaved(setupHasUnsavedChanges());
    }
    const refresh = () => {
        applySetters(page);
        applyConditions(page);
        showUnsaved(setupHasUnsavedChanges());
    };
    page.addEventListener("change", (event) => {
        followChoice(page, event.target);
        refresh();
    });
    page.addEventListener("input", refresh);
    page.addEventListener(SETUP_FIELDS_DRAWN_EVENT, (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && event instanceof CustomEvent) {
            adoptDrawnFields(form, event.detail.names);
            refresh();
        }
    });
    document.removeEventListener("click", onDocumentClick);
    document.addEventListener("click", onDocumentClick);
    webhookDrawRuns = false;
    webhookDrawMissed = false;
    for (const name of [WEBHOOK_UPDATED_EVENT, "htmx:beforeRequest"]) {
        document.removeEventListener(name, noteWebhookUpdate, true);
        document.addEventListener(name, noteWebhookUpdate, true);
    }
    for (const name of ["htmx:afterSettle", "htmx:afterRequest"]) {
        document.removeEventListener(name, endWebhookDraw);
        document.addEventListener(name, endWebhookDraw);
    }
    for (const failure of ["htmx:responseError", "htmx:sendError", "htmx:timeout"]) {
        page.addEventListener(failure, sayCountFailed);
    }
    addGuard();
    window.removeEventListener("popstate", returnFromGuard);
    window.addEventListener("popstate", returnFromGuard);
    window.addEventListener("beforeunload", (event) => {
        if (!leaving && setupHasChangesByThePerson()) {
            event.preventDefault();
            event.returnValue = "";
        }
    });
}

// A first scan of a small library can end before the page it sent the person to has opened its
// live connection, and a connection that opens replays nothing, so the page would say the scan
// runs until the next scan. Each time the connection opens, the parts of a Setup page that show
// the scan read its state once more.
onMercureOpen(() => {
    if (document.querySelector("[data-setup-page]")) {
        document.body.dispatchEvent(new CustomEvent(SETUP_STREAM_OPEN_EVENT, {bubbles: true}));
    }
});

registerActions({
    // A theme shows on the whole app as soon as it is picked. The step's commit or Save
    // stores it, and leaving without either loads the page in the stored theme again.
    "setup.preview-theme": (element) => {
        if (element instanceof HTMLInputElement && element.checked) {
            document.documentElement.setAttribute("data-theme", element.value);
        }
    },
    // A first run's commit: save the step when it changed, then move on.
    "setup.commit": (element) => {
        void commitStep(element);
    },
    // A setup opened again saves only here, then moves on to the next step that is not set up.
    "setup.save": (element) => {
        void saveAndMoveOn(element);
    },
    // First Scan's commit: queue the Library Scan of every new library, then move on.
    "setup.start-scan": (element) => {
        void startScan(element);
    },
});
