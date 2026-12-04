import {requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {createComboBox} from "app/combobox";
import {availableProviderServices, hasAvailableMediaServer, mediaServerForAction} from "app/service-icons";
import {confirmDialog} from "app/confirm";
import {toast} from "app/toast";
import {appState} from "app/state";
import {postForm} from "app/csrf";
import {extractErrorMessage, liveUpdateLog} from "app/core";
import {isMercureLive, onMercureOpen} from "app/mercure-stream";
import {iconClasses} from "app/icons";
import {taskKeyList} from "app/dom";

const log = createLogger("scan-refresh", "Sidebar scan refresh failures");

/**
 * The shared lifecycle helpers behind the scan buttons.
 *
 * The Scan Libraries button on the Media Table and on the libraries settings page, and the
 * path-nav scan button, launch a scan-family job, which is one of the three scan presets or
 * one source's Get Latest preset. Mercure drives their live state: `mercure.js`
 * dispatches a `scan-state-changed` DOM event whenever a scan-family job changes status. The
 * HTMX button wrapper listens for it through `hx-trigger="scan-state-changed from:body"` and
 * refetches `/partials/scan-button`, which is the authority, and the path-nav button listens
 * directly.
 *
 * Nothing polls while Mercure is delivering. This module owns the one exception, a slow
 * fallback poll that runs only while `isMercureLive()` from app/mercure-stream reports the
 * connection down, so the button still reaches the real scan state rather than sticking.
 */

const ACTIVE_STATUSES = ["queued", "running", "starting"];

/**
 * Says whether a task belongs to the scan family, the `scanFamily` role of the layout's task
 * key map. The family's tasks carry distinct labels so the task log says which kind of scan
 * ran, and any of them drives the Scan Libraries button as an active library scan.
 * @param {number|string|undefined|null} key
 * @returns {boolean}
 */
export function isScanTaskKey(key) {
    const value = String(key || "");
    return value !== "" && taskKeyList("scanFamily").includes(value);
}

/** The quick scan menu's entry that asks other apps, rather than this one, to look again. */
export const ASK_CONNECTIONS_ACTION = "ask-connections-to-rescan";

/** The scan menu entry that moves every library path to a new folder, on Settings, Libraries. */
const CHANGE_LOCATION_ACTION = "change-location";

/** Asks the page to open Change Location for all libraries. */
export const CHANGE_LOCATION_EVENT = "change-media-location";

/**
 * The options of a quick scan menu: the scans, then the request to the connections. The request
 * is left out where no connection covers what the menu acts on. Deep Scan & Update is offered
 * wherever Scan & Update is, because it rechecks the metadata providers and the NFO files as well
 * as the media servers.
 *
 * Every quick scan menu is built from this list, so no action reaches one and not another. A
 * folder's menu starts with the plain Scan, which reads only what changed on disk in the folder
 * and asks no connection about titles an earlier scan already matched. The library-wide menu
 * leaves it out, because the button beside that menu is the plain scan of every library.
 *
 * @param {{connection: boolean}} covered whether any connection covers what the menu acts on
 * @param {{plainScan?: boolean}} [entries] whether the menu offers the plain Scan
 * @returns {import("app/combobox").ComboboxOption[]}
 */
export function quickScanOptions(covered, {plainScan = false} = {}) {
    /** @type {import("app/combobox").ComboboxOption[]} */
    const options = [
        ...(plainScan ? [{value: "scan", label: "Scan", optClass: "path-nav-menu-item", icon: iconClasses("rescan")}] : []),
        {value: "scan-and-update", label: "Scan & Update", optClass: "path-nav-menu-item", icon: iconClasses("scan-and-update")},
        {value: "deep-scan-and-update", label: "Deep Scan & Update", optClass: "path-nav-menu-item", icon: iconClasses("deep-scan-and-update")},
    ];
    if (covered.connection) {
        options[options.length - 1].separator = true;
        options.push({value: ASK_CONNECTIONS_ACTION, label: "Ask Connections to Rescan", optClass: "path-nav-menu-item", icon: iconClasses("ask-connections")});
    }

    return options;
}

/**
 * Asks the connections that cover the folders to rescan them, and says who was asked.
 *
 * @param {{path: string} | {paths: string[]} | {all: string}} scope
 * @returns {Promise<boolean>} whether the request was queued
 */
export async function askConnectionsToRescan(scope) {
    const response = await requestJson("/ui/media/ask-connections-to-rescan", {json: scope});
    if (!response.ok || response.data?.ok !== true) {
        toast.error(extractErrorMessage(response.data, "The connections could not be asked."));
        return false;
    }
    const message = String(response.data.message || "");
    if (response.data.data?.deduplicated === true) {
        toast.info(message);
    } else {
        toast.success(message);
    }

    return true;
}

/**
 * The confirm a scan action is started behind, or null when it starts at once.
 *
 * It lives in one place because the menus and the owed refreshes callout offer the same
 * actions. The title names the action and the button says what it costs, so the question reads
 * the same wherever it is asked. A media server that walks from an incremental baseline, which
 * Jellyfin and Emby do, has one, because its Get Latest action reads the whole library again
 * rather than what changed. That measured 2 h 39 m for one music library.
 *
 * @param {string} preset a `ScanGates` preset name, such as "scan-and-update"
 * @param {string} [scope] what the run covers, as a sentence names it
 * @returns {import("app/confirm").ConfirmOptions | null}
 */
export function scanActionConfirm(preset, scope = "every library") {
    switch (preset) {
        case "force-populate-mediainfo":
            return {
                title: "Re-read MediaInfo",
                message: "This reads every file in " + scope + " from scratch and can take a long time.",
                detail: [
                    {text: "This is rarely needed. ", variant: "warning"},
                    {text: "A scan already matches each file by its size, modification time, and edge hash and reads a changed one again, so this data is almost never out of date. Use it after a MediaInfo upgrade."},
                ],
                variant: "warning",
                okLabel: "Read Every File",
                okVariant: "warning",
            };
        case "scan-and-update":
            return {
                title: "Scan & Update",
                message: "This checks every title in " + scope + " against every media manager and media server again. It can take a long time.",
                variant: "warning",
                okLabel: "Start Scan",
            };
        case "deep-scan-and-update":
            return {
                title: "Deep Scan & Update",
                message: "This checks everything Tabularr holds about " + scope + " against every source again, except MediaInfo, and corrects only what is out of date. It can take several hours.",
                variant: "warning",
                okLabel: "Start Scan",
            };
        default: {
            const server = mediaServerForAction(preset, "force-populate-");

            return server?.incrementalWalk
                ? {
                    title: "Get Latest from " + server.label,
                    message: "This reads every record of each " + server.label + " library that overlaps " + scope + " again, which can take hours on a large music library.",
                    detail: "Scan & Update already reads what " + server.label + " reports as changed.",
                    variant: "warning",
                    okLabel: "Read Library",
                }
                : null;
        }
    }
}

/**
 * Asks before a scan action that has a confirm, and answers true at once for one that has none.
 *
 * @param {string} preset
 * @param {string} [scope]
 * @returns {Promise<boolean>}
 */
export async function confirmScanAction(preset, scope) {
    const options = scanActionConfirm(preset, scope);

    return options === null || await confirmDialog(options);
}

/** The fallback poll's cadence in milliseconds. It is slow, because this is the degraded
 * path. */
export const SCAN_FALLBACK_INTERVAL_MS = 5000;

/**
 * Checks once whether a Library Scan job is active.
 *
 * The Mercure event handler calls it once per pushed event, and the fallback poll calls it
 * each tick. It never throws and resolves false on any error.
 * @returns {Promise<boolean>}
 */
export function isLibraryScanActive() {
    return requestJson("/ui/tasks?limit=200&include_meta=0")
        .then((response) => (response.ok ? response.data : null))
        .then((result) => {
            const jobs = Array.isArray(result?.data?.jobs) ? result.data.jobs : [];
            return jobs.some(/** @param {{taskKey?: string, status?: string}} job */(job) =>
                isScanTaskKey(job?.taskKey)
                && ACTIVE_STATUSES.includes(String(job?.status || "").toLowerCase()));
        });
}

/**
 * Installs the fallback that keeps the scan button converging while Mercure is down.
 *
 * The timer is always installed, and each tick asks `isMercureLive()` first. A tick that
 * finds push delivering does nothing at all, and one that finds it down calls
 * `onState(active)` and stops once no scan is active. The stop function it returns lets the
 * caller tear it down, such as to rearm it on a new launch.
 *
 * The gate belongs inside the tick because a gate read once at install time arms nothing for
 * the rest of the page's life, and the hub is most often reachable at the moment a page
 * installs this.
 *
 * @param {(active: boolean) => void} onState
 * @returns {() => void}
 */
export function installScanFallbackPoll(onState) {
    let timer = /** @type {number | null} */ (null);
    let removeOpenListener = /** @type {() => void} */ (() => {
    });
    let degradedLogged = false;

    const stop = () => {
        if (timer !== null) {
            window.clearInterval(timer);
            timer = null;
        }
        removeOpenListener();
        removeOpenListener = () => {
        };
    };

    timer = window.setInterval(() => {
        if (isMercureLive()) {
            return;
        }
        if (!degradedLogged) {
            degradedLogged = true;
            liveUpdateLog("scan.fallback.poll", {
                intervalMs: SCAN_FALLBACK_INTERVAL_MS, reason: "mercure-not-live",
            }, "warn");
        }
        void isLibraryScanActive().then((active) => {
            onState(active);
            if (!active) {
                stop();
            }
        });
    }, SCAN_FALLBACK_INTERVAL_MS);

    // A reconnect replays nothing, so every scan-state-changed push from the outage is gone
    // and the button can hold a state the server left behind. One authoritative read puts it
    // back. It never stops the poll, because the connection that just opened may drop again.
    removeOpenListener = onMercureOpen(() => {
        void isLibraryScanActive().then((active) => {
            onState(active);
        });
    });

    return stop;
}

/**
 * Builds the library-wide scan variants, which are the caret half of the Libraries settings
 * split button.
 *
 * Its counterpart is the path-nav scan menu, which offers the same entries scoped to the
 * current path. The two are split by scope: the settings control acts on every library and
 * the path-nav bar acts on the current path.
 *
 * A scan posts to `/ui/libraries/scan-all`, and `scan_gates` names the preset, which
 * ScanGates::fromString reads. The primary half of the button is the plain scan. A container
 * with `data-change-location` also offers Change Location for All Libraries, and
 * `app/settings-libraries` opens the dialog on the event it sends. Every swap of the list
 * renders the container again, so that module calls this again after one.
 *
 * @returns {void}
 */
export function initScanLibrariesMenu() {
    // This runs before the container check, because the Media Table toolbar has the primary
    // button and no caret menu, and a button that is never disabled needs its outcome toast
    // everywhere it can be pressed. A launch that added nothing reads as a dead button
    // without one.
    initScanLaunchFeedback();

    const container = document.getElementById("scan-libraries-menu");
    if (!container || container.classList.contains("combo-initialized")) {
        return;
    }
    container.classList.add("combo-initialized");

    // One source, asked one way. A settings page carries the fact on its own bootstrap
    // object and the Media Table carries it on appState, and neither is inferred. A
    // fallback chain that inferred it from `columnBuilderGroups` left this menu short on a
    // page where the catalog had not arrived.
    const settingsBootstrap = /** @type {any} */ (window).__settingsBootstrap;
    const enabledProviders = availableProviderServices(
        settingsBootstrap?.enabledProviders ?? appState.availableProviders,
    );
    const options = quickScanOptions({connection: hasAvailableMediaServer(enabledProviders) || enabledProviders.has("servarr")});
    if (container.hasAttribute("data-change-location")) {
        options[options.length - 1].separator = true;
        options.push({value: CHANGE_LOCATION_ACTION, label: "Change Location…", optClass: "path-nav-menu-item", icon: iconClasses("media-location")});
    }

    const menu = createComboBox({
        container: /** @type {HTMLElement} */ (container),
        options,
        selectedValue: "",
        icon: "fa-solid fa-chevron-down",
        placeholder: "",
        ariaLabel: "More actions for all libraries",
        closeOnSelect: true,
        checkmark: false,
        className: "combobox--icon-menu",
        registryId: "scan-libraries-menu",
        onChange: (value) => {
            void (async () => {
                const preset = String(value);
                menu.setValue("", true);
                if (preset === "") {
                    return;
                }

                if (preset === ASK_CONNECTIONS_ACTION) {
                    await askConnectionsToRescan({all: "1"});
                    return;
                }
                if (preset === CHANGE_LOCATION_ACTION) {
                    document.body.dispatchEvent(new CustomEvent(CHANGE_LOCATION_EVENT));
                    return;
                }
                if (!await confirmScanAction(preset)) {
                    return;
                }

                // Neither half is disabled. A scan already running is no reason to refuse a
                // different one, because it queues behind it, and an exact repeat is collapsed
                // on the server, so a disabled control would prevent nothing that is not
                // prevented. Only the spinner is set, because it is a statement about the scan
                // rather than about the button.
                const primaryButton = document.getElementById("scan-libraries-btn");
                if (primaryButton instanceof HTMLButtonElement) {
                    primaryButton.setAttribute("aria-busy", "true");
                }

                const response = await postForm("/ui/libraries/scan-all", {scan_gates: preset}).catch(() => null);
                await reportScanLaunch(response, options.find((o) => o.value === preset)?.label || preset);

                // The primary half of the split button shows the scan state, so it and the
                // sidebar widget are nudged rather than left for the next Mercure push.
                document.body.dispatchEvent(new CustomEvent("refresh-scan-button", {bubbles: true}));
                triggerSidebarScanRefresh(true, "scan-libraries-menu");
            })();
        },
    });

    scanLibrariesMenu = {menu, options};
    syncScanLibrariesMenuState(menu, options);

    if (scanMenuStateWired) {
        return;
    }
    scanMenuStateWired = true;
    document.body.addEventListener("htmx:afterSwap", (event) => {
        const target = /** @type {CustomEvent} */ (event).detail?.target;
        if (scanLibrariesMenu && target instanceof HTMLElement && target.id === "scan-libraries-btn-wrap") {
            syncScanLibrariesMenuState(scanLibrariesMenu.menu, scanLibrariesMenu.options);
        }
    });
}

/**
 * The caret menu on the page now and its entries, replaced when a swap renders it again.
 *
 * @type {{menu: {setOptions: (options: import('app/combobox').ComboboxOption[], selected?: string) => void}, options: import('app/combobox').ComboboxOption[]}|null}
 */
let scanLibrariesMenu = null;

/** Wired once per page, because a body-level listener would otherwise stack. */
let scanMenuStateWired = false;

/** Wired once per page, because a body-level listener would otherwise stack. */
let scanLaunchFeedbackWired = false;

/**
 * Reports the outcome of a press of the primary Scan Libraries button, which posts through
 * HTMX with `hx-swap="none"` and changes nothing visible on its own. Any other HTMX button
 * that starts a scan names it in `data-scan-launch-label`, as the first scan notice's
 * Start First Scan button does, and gets the same answer.
 *
 * It is separate from initScanLibrariesMenu()'s menu wiring, because the button is on pages
 * the caret menu is not, such as the Media Table toolbar, and a press gets an answer on
 * every one of them.
 *
 * @returns {void}
 */
export function initScanLaunchFeedback() {
    if (scanLaunchFeedbackWired) {
        return;
    }
    scanLaunchFeedbackWired = true;
    document.body.addEventListener("htmx:afterRequest", (event) => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (!(detail?.elt instanceof HTMLElement)) {
            return;
        }
        if (detail.elt.id === "scan-libraries-btn") {
            void reportScanLaunch(detail.xhr, "Scan");
        } else if (detail.elt.dataset.scanLaunchLabel) {
            void reportScanLaunch(detail.xhr, detail.elt.dataset.scanLaunchLabel);
        }
    });
}

/**
 * Reads the scan state the server rendered onto the primary button and badges the caret
 * menu's entries with it.
 *
 * A badge rather than a disable, because disabling the menu while a scan runs answers a
 * refusal to a question whose answer is that the launch will queue. A badge says which
 * entries are spoken for and leaves each of them clickable, and pressing one that reads as
 * queued collapses into the job the badge refers to.
 *
 * @param {{setOptions: (options: import('app/combobox').ComboboxOption[], selected?: string) => void}} menu
 * @param {import('app/combobox').ComboboxOption[]} baseOptions the menu's entries, without any state badge
 */
export function syncScanLibrariesMenuState(menu, baseOptions) {
    const state = readScanPresetState();
    menu.setOptions(baseOptions.map((option) => {
        const status = state[option.value];
        if (status !== "running" && status !== "queued") {
            // Rebuilt from the base entry each time, so a preset that finishes loses its
            // badge rather than keeping a stale one.
            const {badge: _dropped, ...rest} = option;
            return rest;
        }
        return {...option, badge: status === "running" ? "Running" : "Queued"};
    }), "");
}

/**
 * Returns the map from a preset to 'running' or 'queued' that the scan-button partial
 * renders onto the primary button.
 *
 * It is empty when the button is absent or the attribute is unreadable, because an unknown
 * state shows no badge rather than a wrong one.
 *
 * @returns {Record<string, string>}
 */
export function readScanPresetState() {
    const button = document.getElementById("scan-libraries-btn");
    if (!(button instanceof HTMLElement)) {
        return {};
    }
    try {
        const parsed = JSON.parse(button.dataset.scanPresetState || "{}");
        return (parsed && typeof parsed === "object" && !Array.isArray(parsed)) ? parsed : {};
    } catch {
        return {};
    }
}

/**
 * Says what a scan launch did.
 *
 * Three outcomes share one endpoint: the scan started, it queued behind a running scan, or it
 * collapsed into a scan already queued. A press can add nothing, so silence would read as a
 * broken button.
 *
 * @param {Response | XMLHttpRequest | null} response
 * @param {string} label human name of the action, for the fallback error text
 * @returns {Promise<void>}
 */
export async function reportScanLaunch(response, label) {
    if (!response) {
        toast.error(label + " could not be started. The request failed.");
        return;
    }

    // Two callers with two shapes: a menu hands over a fetch Response and the HTMX
    // afterRequest hook an XMLHttpRequest. They are told apart by what they can do rather
    // than by `instanceof Response`, which is false for a test double and for a Response from
    // another realm.
    /** @type {any} */
    const source = response;
    /** @type {any} */
    let payload = null;
    try {
        payload = typeof source.json === "function"
            ? await source.json()
            : JSON.parse(String(source.responseText || "null"));
    } catch {
        payload = null;
    }

    if (!payload || payload.ok !== true) {
        toast.error(extractErrorMessage(payload, (label + " could not be started.")));
        return;
    }

    const message = String(payload.message || "");
    if (payload.data?.deduplicated === true) {
        toast.info(message || (label + " is already queued."));
        return;
    }
    toast.success(message || (label + " queued."));
}

/**
 * Refetches the sidebar scan-activity widget through HTMX, throttled, and keeps a short poll
 * alive while the widget is on screen.
 * @param {boolean} force
 * @param {string} reason
 */
export function triggerSidebarScanRefresh(force = false, reason = "manual") {
    if (!window.htmx) {
        log.debug("Skipped sidebar refresh: HTMX unavailable.", {reason});
        return;
    }

    const now = Date.now();
    if (!force && (now - appState._lastSidebarScanRefreshAt) < 400) {
        appState._diag.sidebarRefreshSkippedCount++;
        return;
    }

    const widget = document.getElementById("sidebar-scan-activity");
    if (!widget) {
        log.debug("Skipped sidebar refresh: widget not found.", {reason});
        return;
    }

    appState._lastSidebarScanRefreshAt = now;
    appState._diag.sidebarRefreshCount++;
    appState._diag.sidebarLastRefreshReason = reason;
    appState._diag.sidebarLastRefreshAt = new Date(now).toISOString();
    window.htmx.trigger(widget, "refresh");

    // Start or continue polling while the widget is visible.
    window.setTimeout(() => {
        const w = document.getElementById("sidebar-scan-activity");
        if (w && !w.hidden && w.style.display !== "none") {
            scheduleSidebarPoll();
        } else if (appState._sidebarPollTimer !== null) {
            clearTimeout(appState._sidebarPollTimer);
            appState._sidebarPollTimer = null;
        }
    }, 500);
}

// The fallback poll runs only while the sidebar widget is visible.
function scheduleSidebarPoll() {
    if (appState._sidebarPollTimer !== null) {
        return;
    }
    appState._sidebarPollTimer = window.setTimeout(() => {
        appState._sidebarPollTimer = null;
        const w = document.getElementById("sidebar-scan-activity");
        if (w && !w.hidden && w.style.display !== "none") {
            triggerSidebarScanRefresh(true, "poll-fallback");
            scheduleSidebarPoll();
        }
    }, 15000);
}
