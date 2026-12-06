/**
 * Online in the preset browser of the column, filter, and style builders: the presets of
 * presets.tabularr.com. Import… opens the review of `app/preset-review`, which saves one.
 *
 * The server asks the website, and only while the setting is on. Browsing and a preset's details ask
 * the website nothing. Import… asks once whether the preset is still there, and the review shows
 * what the website answered. What comes back was written by strangers, so it is set as text.
 */
import {escapeHtml, optionNameHtml} from "app/core";
import {calloutHtml} from "app/callout";
import {countText, formatCount} from "app/count-formatter";
import {dom} from "app/dom";
import {emptyStateHtml, loadingStateHtml} from "app/empty-state";
import {iconClasses} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {drawBrowser} from "app/preset-browser";
import {openPresetReview} from "app/preset-review";
import {appState} from "app/state";
import {failedAgainText} from "app/tried-again";
import {markBuilderButtonBusy, setBuilderView} from "app/builder-modes";

/**
 * @typedef {"column"|"filter"|"style"|"tag_set"} TemplateType
 * @typedef {{id: string, name: string, category: string, description: string, keywords: string[], author: string, license: string, number: number, url: string, gone: boolean}} OnlineEntry
 * @typedef {{id: string, author: string, license: string, number: number, changed: boolean}} OnlineSource
 * @typedef {{entry: OnlineEntry, source: OnlineSource|null, seal: string, fingerprint: string, refused: string, made_with: string, maker: string, config: *, notes: string[], words: {lead: string, lines: Array<{text: string, join: string}>}|null}} OnlinePreview
 * @typedef {{status: "loading"|"ready"|"failed", data: OnlinePreview|null, message: string, passing: boolean}} PreviewState
 * @typedef {{isOnline: boolean, phase: "loading"|"off"|"problem"|"list", presets: OnlineEntry[], readAt: number, gotAt: number, freshUntil: number, kept: boolean, stale: boolean, message: string, passing: boolean, retryAt: number, waitTimer: ReturnType<typeof setTimeout>|undefined, cut: boolean, held: number, selectedId: string|null, previews: Map<string, PreviewState>, asked: number, failedAgainAt: number}} OnlineState
 */

/** @returns {OnlineState} */
function freshState() {
    return {
        isOnline: false, phase: "loading", presets: [], readAt: 0, gotAt: 0, freshUntil: 0, kept: true, stale: false, message: "", passing: false,
        retryAt: 0, waitTimer: undefined, cut: false, held: 0, selectedId: null, previews: new Map(), asked: 0, failedAgainAt: 0,
    };
}

/** @type {Record<TemplateType, OnlineState>} */
const states = {column: freshState(), filter: freshState(), style: freshState(), tag_set: freshState()};

/** Whether the templates view shows the website's presets. @param {TemplateType} type */
export function showsOnline(type) {
    return states[type].isOnline;
}

/**
 * What the browser reads of Online.
 * @param {TemplateType} type
 * @returns {{isOnline: boolean, phase: OnlineState["phase"], presets: OnlineEntry[], readAt: number, kept: boolean, stale: boolean, message: string, passing: boolean}}
 */
export function onlineView(type) {
    const {isOnline, phase, presets, readAt, kept, stale, message, passing} = states[type];
    return {isOnline, phase, presets, readAt, kept, stale, message, passing};
}

/** Forgets what a page read of the website, for a test. */
export function resetOnlinePresets() {
    for (const type of /** @type {TemplateType[]} */ (Object.keys(states))) {
        clearTimeout(states[type].waitTimer);
        states[type] = freshState();
    }
}

/**
 * Leaves Online, so the included templates show.
 * @param {TemplateType} type
 */
export function leaveOnline(type) {
    const state = states[type];
    state.isOnline = false;
    state.selectedId = null;
    drawImportButton(type, "Import Template", "download", "Saves templates as presets.");
}

/**
 * Shows Online. The list comes from the server, which asks the website at most once a day. A list the
 * page holds is read again once it is older than the server keeps one without asking, and also when the
 * computer's clock now reads earlier than when the list came, because a clock set back would otherwise
 * keep the list for as long as it was set back.
 * @param {TemplateType} type
 * @returns {Promise<void>}
 */
export async function enterOnline(type) {
    const state = states[type];
    state.isOnline = true;
    state.selectedId = null;
    setInlineStatus(dom.templateEl(type, "status"), "");
    const now = Date.now();
    if (state.phase === "list" && !state.stale && now >= state.gotAt && now < state.freshUntil) {
        drawOnline(type);
        return;
    }
    await readList(type);
}

/**
 * Turns the setting on from the browser, which is the first time anything is asked of the website.
 * @param {TemplateType} type
 * @returns {Promise<void>}
 */
export async function turnOnOnline(type) {
    const state = states[type];
    const restore = markBuilderButtonBusy(dom.templateEl(type, "empty")?.querySelector("button") ?? null);
    const result = await requestJson("/settings/save", {
        form: {key: "ui.online_presets", value: "1"},
        headers: {"Accept": "application/json"},
    });
    restore();
    if (!state.isOnline) {
        return;
    }
    if (!result.ok) {
        setInlineStatus(dom.templateEl(type, "status"), result.message || "The setting could not be saved.", {tone: "error"});
        return;
    }
    await readList(type);
}

/**
 * Try Again on the list: asks for it again, and a failure that comes back, or a list the website
 * still could not refresh, then says that it was tried again and when.
 * @param {TemplateType} type
 * @returns {Promise<void>}
 */
export function retryList(type) {
    return readList(type, Date.now());
}

/**
 * Asks the server for the list.
 * @param {TemplateType} type
 * @param {number} [retriedAt] when Try Again was pressed, in milliseconds since 1970, or 0 for a read nobody asked to repeat
 * @returns {Promise<void>}
 */
export async function readList(type, retriedAt = 0) {
    const state = states[type];
    const hadList = state.phase === "list";
    if (!hadList) {
        state.phase = "loading";
    }
    setInlineStatus(dom.templateEl(type, "status"), "");
    drawOnline(type);
    const asked = ++state.asked;
    const result = await requestJson("/ui/media/presets/online/list", {form: {type}, headers: {"HX-Request": "true"}});
    if (asked !== state.asked) {
        return;
    }
    const data = result.data?.data;
    if (result.ok && Array.isArray(data?.presets)) {
        state.phase = "list";
        state.presets = data.presets;
        state.readAt = Number(data.read_at) || 0;
        // The page's own clock, so a server clock that differs cannot keep an old list.
        state.gotAt = Date.now();
        state.freshUntil = state.gotAt + (Number(data.fresh_for) || 0) * 1000;
        state.kept = data.kept !== false;
        state.stale = data.stale === true;
        state.message = typeof data.problem === "string" ? data.problem : "";
        state.passing = data.passing !== false;
        state.cut = data.cut === true;
        state.held = Number(data.held) || 0;
        state.failedAgainAt = state.stale ? retriedAt : 0;
        waitFor(type, data.retry_in);
    } else {
        showProblem(type, result);
        state.failedAgainAt = state.phase === "problem" ? retriedAt : 0;
        waitFor(type, result.data?.retry_in);
    }
    if (state.isOnline) {
        drawOnline(type);
    }
}

/**
 * Holds the server's wait after a read of the list that failed for as many seconds as the server said, and draws
 * Online again once, when the wait is over, so Try Again can be pressed then. The time the page shows is read from
 * its own clock.
 * @param {TemplateType} type
 * @param {*} seconds What the server answered as `retry_in`.
 */
function waitFor(type, seconds) {
    const state = states[type];
    const wait = Number(seconds) || 0;
    clearTimeout(state.waitTimer);
    state.waitTimer = undefined;
    state.retryAt = wait > 0 ? Date.now() + wait * 1000 : 0;
    if (state.retryAt > 0) {
        state.waitTimer = setTimeout(() => {
            state.waitTimer = undefined;
            if (state.isOnline) {
                drawOnline(type);
            }
        }, wait * 1000);
    }
}

/**
 * Whether the server still waits after a read that failed, which the timer says rather than the clock, because a
 * clock that is set back meanwhile would keep Try Again off for as long as it was set back.
 * @param {OnlineState} state
 */
function isWaiting(state) {
    return state.waitTimer !== undefined;
}

/** When the server asks the website again, as the page's clock reads it. @param {OnlineState} state */
function waitText(state) {
    const time = new Date(state.retryAt).toLocaleTimeString([], {hour: "numeric", minute: "2-digit", second: "2-digit"});
    return `Tabularr waits a minute after a request that failed, so it asks ${ONLINE_PRESET_HOST} again after ${time}.`;
}

/** Try Again, which waits as long as the server does. @param {OnlineState} state @param {string} classes */
function retryButtonHtml(state, classes) {
    return `<button class="btn ${classes}" type="button" data-recheck="online-presets" data-action="builder.online-retry"${isWaiting(state) ? " disabled" : ""}><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button>`;
}

/** That the website lists more than Tabularr reads, and how many presets the list holds. @param {OnlineState} state */
function cutText(state) {
    return `${ONLINE_PRESET_HOST} lists more presets than Tabularr reads, so Tabularr keeps only its newest ${formatCount(state.held)} presets, counting every kind together, and the older ones are not shown here.`;
}

/**
 * @param {TemplateType} type
 * @param {import("app/json-request").JsonResult} result
 */
function showProblem(type, result) {
    const state = states[type];
    state.phase = result.data?.problem === "off" ? "off" : "problem";
    state.message = result.message || `${ONLINE_PRESET_HOST} could not be asked.`;
    state.passing = result.data?.passing !== false;
}

/**
 * Chooses the preset whose details are open. Nothing is asked until Import….
 * @param {TemplateType} type
 * @param {string|null} id
 */
export function chooseOnline(type, id) {
    const state = states[type];
    state.selectedId = id !== null && state.presets.some((preset) => preset.id === id) ? id : null;
    setInlineStatus(dom.templateEl(type, "status"), "");
}

/**
 * Asks the website for the chosen preset, which Import… does once a page, to read it as a save would.
 * @param {TemplateType} type
 * @param {string} id
 * @returns {Promise<PreviewState|undefined>}
 */
async function askForPreset(type, id) {
    const state = states[type];
    const entry = state.presets.find((preset) => preset.id === id);
    if (!entry) {
        return undefined;
    }
    const held = state.previews.get(id);
    if (held && held.status !== "failed") {
        return held;
    }
    state.previews.set(id, {status: "loading", data: null, message: "", passing: false});
    const result = await requestJson("/ui/media/presets/online/preview", {form: {type, id}, headers: {"HX-Request": "true"}});
    const data = result.data?.data;
    if (result.ok && data) {
        state.previews.set(id, {status: "ready", data, message: "", passing: false});
        // The list can be a day old, and a save keeps what the website answered.
        Object.assign(entry, data.entry, {gone: false});
    } else if (result.data?.problem === "off") {
        state.previews.delete(id);
        showProblem(type, result);
    } else {
        state.previews.set(id, {status: "failed", data: null, message: result.message || `${ONLINE_PRESET_HOST} could not be asked.`, passing: result.data?.passing !== false});
        entry.gone = entry.gone || result.data?.problem === "gone";
    }
    return state.previews.get(id);
}

/**
 * Keeps what the website answered for a preset whose details asked for it, so Import… asks nothing more.
 * @param {TemplateType} type
 * @param {string} id
 * @param {OnlinePreview} preview
 */
export function holdOnlinePreview(type, id, preview) {
    const state = states[type];
    const entry = state.presets.find((preset) => preset.id === id);
    if (!entry) {
        return;
    }
    state.previews.set(id, {status: "ready", data: preview, message: "", passing: false});
    Object.assign(entry, preview.entry, {gone: false});
}

/**
 * Import… asks whether the preset is still there, and opens it in the review, whose Back comes back here.
 * @param {TemplateType} type
 * @param {(id: string, name: string) => void} onSaved what follows a save
 * @returns {Promise<void>}
 */
export async function importOnline(type, onSaved) {
    const state = states[type];
    const id = state.selectedId;
    if (id === null) {
        return;
    }
    const status = dom.templateEl(type, "status");
    const restore = markBuilderButtonBusy(dom.templateEl(type, "import"));
    const held = await askForPreset(type, id);
    restore();
    if (state.selectedId !== id || !state.isOnline) {
        return;
    }
    if (held?.status === "failed") {
        setInlineStatus(status, held.message, {tone: "error"});
        drawOnline(type);
        return;
    }
    const preview = chosenPreview(type);
    if (preview === null) {
        drawOnline(type);
        return;
    }
    // The list's entry holds what the preview said of the preset, which the review names. A preset this
    // version refuses opens its review all the same, which says why.
    const entry = state.presets.find((preset) => preset.id === id) ?? preview.entry;
    setInlineStatus(status, "");
    openPresetReview(type, {...preview, kind: type, entry}, "online", {onBack: () => setBuilderView(type, "templates"), onSaved});
}

/** @param {TemplateType} type @returns {OnlinePreview|null} */
function chosenPreview(type) {
    const state = states[type];
    const held = state.selectedId === null ? undefined : state.previews.get(state.selectedId);

    return held?.status === "ready" ? held.data : null;
}

// Drawing.

/**
 * @param {TemplateType} type
 * @param {string} label
 * @param {string} icon an icon key
 * @param {string} tooltip
 */
function drawImportButton(type, label, icon, tooltip) {
    const button = dom.templateEl(type, "import");
    const text = dom.templateEl(type, "import-label");
    const glyph = button?.querySelector("i");
    if (text) {
        text.textContent = label;
    }
    if (glyph) {
        glyph.className = iconClasses(icon) + " button-icon";
    }
    if (tooltip === "") {
        button?.removeAttribute("data-tooltip");
    } else {
        button?.setAttribute("data-tooltip", tooltip);
    }
}

/** Draws Online as it stands: the browser, what stands in place of a list, and Import. @param {TemplateType} type */
function drawOnline(type) {
    const state = states[type];
    drawBrowser(type);
    if (!state.isOnline) {
        return;
    }
    drawEmpty(type);
    drawKept(type);
    drawOnlineImport(type);
}

/**
 * Import… for the open preset, and none for one this version refuses.
 * @param {TemplateType} type
 */
export function drawOnlineImport(type) {
    const state = states[type];
    const entry = state.presets.find((preset) => preset.id === state.selectedId);
    const preview = chosenPreview(type);
    drawImportButton(type, "Import…", "download", "");
    const button = dom.templateEl(type, "import");
    if (button instanceof HTMLButtonElement) {
        const refused = preview !== null && preview.refused !== "" || Boolean(/** @type {*} */ (entry)?.refused);
        button.disabled = entry === undefined || refused;
    }
}

/**
 * What stands in place of a list: asking, off, the website down with no list kept, or no preset shared yet.
 * @param {TemplateType} type
 */
function drawEmpty(type) {
    const state = states[type];
    const holder = dom.templateEl(type, "empty");
    if (!holder || (state.phase === "list" && state.presets.length > 0)) {
        holder?.replaceChildren();
        return;
    }
    const plural = {column: "column presets", filter: "filters", style: "styles", tag_set: "tag sets"}[type];
    const one = {column: "column preset", filter: "filter", style: "style", tag_set: "tag set"}[type];
    if (state.phase === "loading") {
        holder.innerHTML = loadingStateHtml(`Asking ${ONLINE_PRESET_HOST}…`);
    } else if (state.phase === "off") {
        holder.innerHTML = emptyStateHtml("Online presets are off", {
            icon: "website", plain: true,
            hint: `When they are on, Tabularr asks ${ONLINE_PRESET_HOST} for its list of presets at most once a day, asks once for each preset you preview, and tells the site once more when you save one. It sends its version and nothing about your library.`,
        }) + '<button class="btn btn--primary" type="button" data-action="builder.online-turn-on">Turn On</button>';
    } else if (state.phase === "problem") {
        holder.innerHTML = emptyStateHtml(state.message, {icon: "error-alert", plain: true, error: true, hint: `No list of ${plural} is kept on this server yet. The Included tab works without it.`})
            + (state.failedAgainAt > 0 ? `<p class="preset-browser-instead-line">${escapeHtml(failedAgainText(state.failedAgainAt))}</p>` : "")
            + '<div class="preset-browser-instead-actions">'
            + (state.passing ? retryButtonHtml(state, "btn--secondary") : "")
            + '<button class="btn btn--ghost" type="button" data-action="builder.template-origin" data-origin="included">Browse Included</button></div>'
            + (state.passing && isWaiting(state) ? `<p class="preset-browser-instead-line">${escapeHtml(waitText(state))}</p>` : "");
    } else {
        const included = (appState.presetTemplates[type] || []).length;
        holder.innerHTML = emptyStateHtml(`No one has shared a ${one} yet`, {
            icon: "website", plain: true, large: true,
            hint: `The ${formatCount(included)} ${included === 1 ? `${one} that comes with Tabularr is` : `${plural} that come with Tabularr are`} on the Included tab. Share one you made and it shows here for everyone, once a person has looked it over.`,
        }) + '<div class="preset-browser-instead-actions"><button class="btn btn--secondary" type="button" data-action="builder.template-origin" data-origin="included">Browse Included</button></div>'
            + `<ol class="preset-browser-steps"><li><b>1</b>Choose ${optionNameHtml("Share")} in a preset’s menu, in its builder.</li>`
            + `<li><b>2</b>Send it on ${escapeHtml(ONLINE_PRESET_HOST)}, signed in with GitHub.</li>`
            + "<li><b>3</b>A person looks it over, and it shows here the next day.</li></ol>"
            + `<p class="preset-browser-instead-line">${escapeHtml(keptText(state))}</p>`;
    }
}

/** How old the list is, and whether it is kept. @param {OnlineState} state */
function keptText(state) {
    if (!state.kept) {
        return "The list could not be kept on this server, so each visit asks for it again.";
    }
    const ago = agoText(Math.floor(Date.now() / 1000) - state.readAt);
    return state.stale ? `The list was read ${ago}, because ${ONLINE_PRESET_HOST} could not be reached since.` : `The list was read ${ago} and is read again tomorrow.`;
}

/** @param {TemplateType} type */
function drawKept(type) {
    const state = states[type];
    const line = dom.templateEl(type, "kept");
    if (line) {
        line.textContent = state.kept ? `List read ${agoText(Math.floor(Date.now() / 1000) - state.readAt)}` : "The list could not be kept on this server, so each visit asks for it again.";
    }
    const note = dom.templateEl(type, "note");
    if (!(note instanceof HTMLElement)) {
        return;
    }
    const isDown = state.phase === "list" && state.stale;
    const isCut = state.phase === "list" && state.cut;
    note.hidden = !isDown && !isCut;
    if (isDown) {
        const said = [
            `${ONLINE_PRESET_HOST} could not be reached, so this is the list from ${agoText(Math.floor(Date.now() / 1000) - state.readAt)}. Import asks the website first, so it waits until the website answers.`,
            state.failedAgainAt > 0 ? failedAgainText(state.failedAgainAt) : "",
            state.passing && isWaiting(state) ? waitText(state) : "",
            isCut ? cutText(state) : "",
        ].filter((text) => text !== "").join(" ");
        note.innerHTML = calloutHtml(escapeHtml(said), {tone: "warning", small: true, markup: true}) + (state.passing ? retryButtonHtml(state, "btn--secondary btn--sm") : "");
    } else {
        note.innerHTML = isCut ? calloutHtml(escapeHtml(cutText(state)), {tone: "info", small: true, markup: true}) : "";
    }
}

/** @param {number} seconds @returns {string} */
function agoText(seconds) {
    if (seconds < 120) {
        return "a moment ago";
    }
    if (seconds < 7200) {
        return `${countText(Math.floor(seconds / 60), "minute", "minutes")} ago`;
    }
    return seconds < 172_800 ? `${countText(Math.floor(seconds / 3600), "hour", "hours")} ago` : `${countText(Math.floor(seconds / 86_400), "day", "days")} ago`;
}

