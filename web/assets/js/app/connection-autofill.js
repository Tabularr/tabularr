/**
 * Fills the connection dialog so the user types less: the services found on a host, where a
 * service shows its API key, and the sign-ins that get a key on the user's approval.
 *
 * The finder sits on the kind picker's first page. It asks this computer when the dialog opens
 * for a new connection, and a host the user types when Search is pressed. A found service opens
 * its form with the address, port and Use SSL filled in.
 *
 * A sign-in keeps its key on the server. The form carries the grant naming it in
 * `api_key_grant`, and the save, Test and Show turn it back into the key only for the address
 * it was granted for. A Jellyfin or Emby sign-in, with a username and password or with Quick
 * Connect, holds the signed-in session in its grant, and the save creates the key from it, so a
 * dialog that never saves leaves no key and no session on the server. The username and the
 * password go to the sign-in alone, and the password field is emptied once it answers. A
 * sign-in whose approval page is on another site, such as Plex's, opens
 * that page in a window of its own as the button is pressed, and the page the site sends the
 * browser back to tells this dialog through the `connection-sign-in` broadcast channel. In the
 * desktop window the page opens in the person's web browser, which cannot tell this window, so
 * the dialog asks when the window has the focus again. Continue asks the same question by hand,
 * and nothing asks on a timer. A dialog that is
 * canceled or starts over, a Continue that fails, and a page that is left tell the server to
 * drop the sign-in and the keys it granted.
 *
 * `app/settings-connections` owns the dialog and hands this module the few things it needs
 * from it through `initConnectionAutofill()`.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage, setParts} from "app/core";
import {registerActions} from "app/actions";
// The desktop window opens a page of another site in the person's web browser.
import {isDesktopShell, openInBrowser} from "app/desktop-shell";

/** The channel the sign-in return page posts on. */
const RETURN_CHANNEL = "connection-sign-in";

/** The page Plex sends the browser back to, which `ConnectionAutofillController` serves. */
const RETURN_PATH = "/settings/connections/sign-in/return";

/**
 * @typedef {object} FoundService
 * @property {string} type
 * @property {string} label
 * @property {string} address
 * @property {number} port
 * @property {boolean} ssl
 * @property {string} name
 * @property {string} version
 * @property {string} added the name of the connection that already points here, or ""
 */

/**
 * @typedef {object} SignInAddress
 * @property {string} address
 * @property {number} port
 * @property {boolean} ssl
 * @property {boolean} local
 */

/**
 * @typedef {object} SignInChoice
 * @property {string} label the button's text
 * @property {boolean} returns_here whether the approval page sends the browser back
 * @property {boolean} needs_address whether the sign-in asks the server at the address entered
 * @property {string} site the site whose page approves the sign-in, such as plex.tv, or "" for the server itself
 */

/**
 * @typedef {object} SignInServer
 * @property {string} name
 * @property {boolean} owned
 * @property {string} id the server's own id, such as a Plex machine identifier, or ""
 * @property {string} grant
 * @property {boolean} [key_at_save] whether the save creates the key, so Show has none to reveal before it
 * @property {SignInAddress[]} addresses
 */

/**
 * @typedef {object} AutofillHooks
 * @property {(type: string) => boolean} chooseService opens the form on a type, false when the picker has no such service
 * @property {(target: {address: string, port: number, ssl: boolean}) => void} fillTarget writes the address, port and Use SSL
 * @property {() => {type: string, address: string, port: string, ssl: boolean, base_url: string, web_url: string}} formData the form's fields
 * @property {(type: string) => string} serviceLabel the service's name, such as Plex
 * @property {(type: string) => HTMLElement|null} serviceLogo a copy of the service's logo, or null
 * @property {() => void} grantChanged called after the form's grant is set or dropped
 */

/** The id of the server a sign-in should pick, such as a Plex server found on this computer, or "". */
let preferredServer = "";

/** @type {AutofillHooks|null} */
let hooks = null;

/** The type the form shows, or "" on the picker. */
let currentType = "";

/** Invalidates a finder answer after the dialog closes or another search starts. */
let finderTicket = 0;

/** Invalidates a sign-in answer after the dialog changes or closes. */
let signInTicket = 0;

/** The sign-in waiting for approval, or "" when none is. */
let pendingSignIn = "";

/** The grants the last finished sign-in returned, which the server drops on a cancel. */
/** @type {string[]} */
let issuedGrants = [];

/** The targets the granted key belongs to, so a changed address can say the key stays behind. */
/** @type {string[]} */
let grantedTargets = [];

/**
 * Whether the sign-in that waits opened its page in the person's web browser, from the desktop
 * window. The return page then loads in that browser, which cannot tell this window, so the
 * sign-in is finished when the person comes back to the window.
 */
let signInInBrowser = false;

/**
 * Whether the dialog is asking the server about the waiting sign-in now. A second question then
 * waits for the first answer, because once Plex confirmed the sign-in the server closes it with
 * the first answer, and a second question would find it closed and drop what it granted.
 */
let finishAsked = false;

/** @type {BroadcastChannel|null} */
let returnChannel = null;

/** Whether the connection being edited holds a key that a sign-in created, which a new sign-in deletes. */
let keyFromSignIn = false;

/** The line that says which key the grant carries, shown again when the address matches it. */
let grantedLine = "";

/**
 * @typedef {object} AutofillData
 * @property {Record<string, {steps: string, page: string, on_service: boolean, creates?: boolean, earlier_steps?: string, earlier_versions?: string}>} keyLocations
 * @property {Record<string, SignInChoice>} signIns the sign-in that is approved somewhere else, by type
 * @property {string[]} loginTypes the types that sign in with a username and password
 * @property {Record<string, string>} signInHelp what the Account row says, by type
 * @property {Record<string, string>} signInHelpInBrowser what the Account row says in the desktop
 *     window, where the sign-in page opens in the web browser, by type
 */

/** @returns {AutofillData} */
function autofillData() {
    const block = document.getElementById("connection-autofill-data");
    try {
        const data = block ? JSON.parse(block.textContent || "{}") : {};
        return {
            keyLocations: data.keyLocations || {},
            signIns: data.signIns || {},
            loginTypes: Array.isArray(data.loginTypes) ? data.loginTypes : [],
            signInHelp: data.signInHelp || {},
            signInHelpInBrowser: data.signInHelpInBrowser || {},
        };
    } catch {
        return {keyLocations: {}, signIns: {}, loginTypes: [], signInHelp: {}, signInHelpInBrowser: {}};
    }
}

/** @param {string} id @returns {HTMLElement|null} */
function byId(id) {
    return document.getElementById(id);
}

/**
 * @param {string} id
 * @param {string} text the line, or "" to hide it
 */
function setLine(id, text) {
    const line = byId(id);
    if (!line) {
        return;
    }
    line.textContent = text;
    line.hidden = text === "";
}

/**
 * The address a target compares by, as the server's `ConnectionTarget` builds it.
 *
 * @param {{address: string, port: number|string, ssl: boolean, base_url?: string}} fields
 * @returns {string}
 */
function targetOf(fields) {
    return [
        String(fields.address || "").trim().toLowerCase(),
        String(parseInt(String(fields.port), 10) || 0),
        fields.ssl ? "1" : "0",
        "/" + String(fields.base_url || "").trim().replace(/^\/+|\/+$/g, ""),
    ].join("\0");
}

/**
 * The host a browser reaches `host` at. A loopback host is the app's own computer, which the
 * browser reaches at the host it opened the app by.
 *
 * @param {string} host
 * @returns {string}
 */
function browserHost(host) {
    if (!/^(127\.\d+\.\d+\.\d+|localhost|\[::1\])$/i.test(host)) {
        return host;
    }
    const own = window.location.hostname;
    return own.includes(":") && !own.startsWith("[") ? "[" + own + "]" : own;
}

/**
 * `url` with a loopback host swapped for the one the browser reaches the app by, as
 * {@see browserHost} does, or `url` as it is when it cannot be read.
 *
 * @param {string} url
 * @returns {string}
 */
function browserUrl(url) {
    try {
        const parsed = new URL(url);
        parsed.hostname = browserHost(parsed.hostname);
        return parsed.href;
    } catch {
        return url;
    }
}

/**
 * The browser-facing base address of the service the form names: Web URL when it is set,
 * else the address, port and path.
 *
 * @returns {string} the base without a trailing slash, or "" when the form has no address
 */
function serviceBase() {
    if (!hooks) {
        return "";
    }
    const fields = hooks.formData();
    const webUrl = String(fields.web_url || "").trim();
    if (/^https?:\/\//i.test(webUrl)) {
        return webUrl.replace(/\/+$/, "");
    }
    const address = browserHost(String(fields.address || "").trim());
    if (address === "") {
        return "";
    }
    const port = parseInt(String(fields.port), 10);
    const path = String(fields.base_url || "").trim().replace(/^\/+|\/+$/g, "");
    return (fields.ssl ? "https://" : "http://") + address + (port > 0 ? ":" + port : "") + (path !== "" ? "/" + path : "");
}

/** Writes where the chosen service shows its key, with a link to the page when one can be built. */
function refreshKeyLocation() {
    const location = autofillData().keyLocations[currentType];
    const help = byId("connection-api-key-location");
    const text = byId("connection-api-key-location-text");
    const link = /** @type {HTMLAnchorElement|null} */ (byId("connection-api-key-location-link"));
    if (!help || !text || !link) {
        return;
    }
    help.hidden = !location;
    if (!location || !hooks) {
        return;
    }

    const label = hooks.serviceLabel(currentType);
    // A service whose earlier versions show the key elsewhere names that path after its own.
    const earlier = location.earlier_steps ? ", and " + label + " " + location.earlier_versions + " under " + location.earlier_steps : "";
    if (location.on_service) {
        text.textContent = location.creates
            ? "Create a key in " + label + " under " + location.steps + earlier + "."
            : label + " shows its key under " + location.steps + earlier + ".";
        const base = serviceBase();
        link.hidden = base === "";
        link.href = base === "" ? "" : base + location.page;
        link.textContent = "Open in " + label;
        return;
    }
    text.textContent = "Find the key under " + location.steps + ".";
    link.hidden = false;
    link.href = location.page;
    link.textContent = "Visit " + new URL(location.page).hostname.replace(/^www\./, "");
}

/**
 * Shows the chosen service's sign-in in its Account row, then the line with OR in its middle,
 * then the API Key row, or hides both Account rows and the line for a type that has no sign-in.
 * A sign-in that finds the address sits in the row under Display Name, and one that asks the
 * server at the address sits in the row after Web URL. A type with a password sign-in shows the
 * username and the password with its own Sign In button, beside a sign-in that is approved
 * somewhere else, such as Quick Connect.
 */
function refreshSignIn() {
    const data = autofillData();
    const choice = data.signIns[currentType];
    const password = data.loginTypes.includes(currentType);
    const block = byId("connection-sign-in");
    const start = byId("connection-sign-in-start");
    if (!block || !start) {
        return;
    }
    const signsIn = Boolean(choice) || password;
    const first = Boolean(choice) && !choice.needs_address && !password;
    const slot = byId(first ? "connection-sign-in-first" : "connection-sign-in-after");
    if (slot && block.parentElement !== slot) {
        slot.append(block);
    }
    const row = byId("connection-sign-in-row");
    if (row) {
        row.hidden = !first;
    }
    const after = byId("connection-sign-in-row-after");
    if (after) {
        after.hidden = !signsIn || first;
    }
    // The OR line and the key row follow the Account row in use, so the sign-in comes first and
    // the key right under it, and they go back under the second row for a type with no sign-in.
    const or = byId("connection-sign-in-or");
    const keyRow = byId("connection-api-key-row");
    const anchor = signsIn && first ? row : after;
    if (or && keyRow && anchor && (anchor.nextElementSibling !== or || or.nextElementSibling !== keyRow)) {
        anchor.after(or, keyRow);
    }
    if (or) {
        or.hidden = !signsIn;
    }
    // In the desktop window a sign-in on another site opens in the web browser, whose page says
    // only that the sign-in succeeded, so the row says before the click to come back here.
    const inBrowser = isDesktopShell() && Boolean(choice?.returns_here);
    document.querySelectorAll("[data-connection-sign-in-help]").forEach(help => {
        help.textContent = (inBrowser ? data.signInHelpInBrowser[currentType] : "") || data.signInHelp[currentType] || "";
    });
    // Before the sign-in, because a new sign-in to a server that creates its key, as Jellyfin
    // and Emby do, deletes the key the earlier one created. Plex keeps the server's own token.
    document.querySelectorAll("[data-connection-sign-in-replaces]").forEach(line => {
        /** @type {HTMLElement} */ (line).hidden = !(keyFromSignIn && password);
    });
    block.hidden = !signsIn;
    start.hidden = !choice;
    if (choice) {
        start.textContent = choice.label;
    }
    const fields = byId("connection-sign-in-password");
    if (fields) {
        fields.hidden = !password;
    }
    const submit = byId("connection-sign-in-password-submit");
    if (submit) {
        submit.hidden = !password;
    }
}

/** Empties the password field, and the username too when `all` is set. */
function clearPasswordFields(all) {
    const secret = /** @type {HTMLInputElement|null} */ (byId("connection-sign-in-secret"));
    if (secret) {
        secret.value = "";
    }
    const username = /** @type {HTMLInputElement|null} */ (byId("connection-sign-in-username"));
    if (all && username) {
        username.value = "";
    }
}

/**
 * Drops a sign-in in progress and its answers, and the grant the form carries, here and on the
 * server. The request outlives the page, so leaving the page drops them too.
 */
function resetSignIn() {
    signInTicket++;
    signInInBrowser = false;
    if (pendingSignIn !== "" || issuedGrants.length > 0) {
        void requestJson("/settings/connections/sign-in/cancel", {json: {sign_in: pendingSignIn, grants: issuedGrants}, keepalive: true});
    }
    pendingSignIn = "";
    preferredServer = "";
    issuedGrants = [];
    grantedTargets = [];
    const grant = /** @type {HTMLInputElement|null} */ (byId("connection-api-key-grant"));
    if (grant && grant.value !== "") {
        grant.value = "";
        hooks?.grantChanged();
    }
    setLine("connection-sign-in-status", "");
    const code = byId("connection-sign-in-code");
    if (code) {
        code.hidden = true;
    }
    const servers = byId("connection-sign-in-servers");
    if (servers) {
        servers.replaceChildren();
        servers.hidden = true;
    }
    const proceed = byId("connection-sign-in-continue");
    if (proceed) {
        proceed.hidden = true;
    }
    const start = /** @type {HTMLButtonElement|null} */ (byId("connection-sign-in-start"));
    if (start) {
        start.disabled = false;
    }
    const submit = /** @type {HTMLButtonElement|null} */ (byId("connection-sign-in-password-submit"));
    if (submit) {
        submit.disabled = false;
    }
    clearPasswordFields(false);
}

/**
 * Starts the chosen service's sign-in. A sign-in on another site gets its window now, while
 * the click still lets the page open one, and the window is sent to the site once the server
 * answers. The desktop window opens no window of its own for another site, so there the page
 * opens in the person's web browser once the server answers, through the shell.
 */
async function startSignIn() {
    const choice = autofillData().signIns[currentType];
    if (!choice || !hooks) {
        return;
    }
    // A sign-in started again, after a blocked window for one, still looks for the same server.
    const preferred = preferredServer;
    resetSignIn();
    preferredServer = preferred;
    const ticket = signInTicket;
    const inBrowser = choice.returns_here && isDesktopShell();
    const popup = choice.returns_here && !inBrowser ? window.open("", RETURN_CHANNEL, "popup,width=560,height=720") : null;
    const start = /** @type {HTMLButtonElement|null} */ (byId("connection-sign-in-start"));
    if (start) {
        start.disabled = true;
    }
    setLine("connection-sign-in-status", "Starting the sign-in…");

    // The web browser the desktop window opens the page in holds no Tabularr session, so it is
    // given no page to come back to, and the site keeps its own page open after the approval.
    const response = await requestJson("/settings/connections/sign-in/start", {
        json: {...hooks.formData(), return_url: inBrowser ? "" : new URL(RETURN_PATH, window.location.origin).href},
    });
    if (ticket !== signInTicket) {
        popup?.close();
        return;
    }
    if (start) {
        start.disabled = false;
    }
    const data = response.data;
    if (!response.ok || !data?.ok) {
        popup?.close();
        setLine("connection-sign-in-status", extractErrorMessage(data, response.message || "The sign-in could not start."));
        return;
    }

    pendingSignIn = String(data.sign_in || "");
    const proceed = byId("connection-sign-in-continue");
    if (proceed) {
        proceed.hidden = false;
    }
    const approveUrl = String(data.approve_url || "");
    if (inBrowser) {
        // The site's page says only that the sign-in succeeded and never names Tabularr, so the
        // line says before the browser opens where to go once it does.
        const site = choice.site || "The " + hooks.serviceLabel(currentType) + " sign-in page";
        const says = choice.site ? choice.site : "that page";
        setLine("connection-sign-in-status", site + " opens in your web browser. Once " + says + " says that you signed in, come back to this window.");
        await openSignInPage(approveUrl);
        if (ticket !== signInTicket) {
            return;
        }
        signInInBrowser = true;
        setLine("connection-sign-in-status", site + " opened in your web browser. Sign in there, and once " + says + " says that you signed in, come back to this window, where the sign-in finishes. If it does not, select Continue.");
        return;
    }
    if (choice.returns_here) {
        if (popup) {
            popup.location.href = approveUrl;
            setLine("connection-sign-in-status", "Sign in on the page that opened. This dialog continues when it closes, or select Continue.");
        } else {
            setLine("connection-sign-in-status", "The browser blocked the sign-in window. Allow pop-ups for this page and select the button again.");
        }
        return;
    }

    const code = byId("connection-sign-in-code");
    const value = byId("connection-sign-in-code-value");
    const approve = /** @type {HTMLAnchorElement|null} */ (byId("connection-sign-in-approve"));
    if (code && value && approve) {
        value.textContent = String(data.code || "");
        approve.href = browserUrl(approveUrl);
        code.hidden = false;
    }
    setLine("connection-sign-in-status", "");
}

/**
 * Opens a sign-in page of another site in the person's web browser, from the desktop window.
 * A desktop window older than the shell's command opens it as a link instead, which the window
 * on Windows sends to the browser too.
 *
 * @param {string} url
 * @returns {Promise<void>}
 */
async function openSignInPage(url) {
    try {
        await openInBrowser(url);
    } catch {
        window.open(url, "_blank", "noopener");
    }
}

/**
 * Finishes a sign-in whose page opened in the person's web browser, when the person comes back
 * to the desktop window. A sign-in Plex has not confirmed yet says so and waits for the next
 * return or for Continue.
 */
function finishOnReturn() {
    if (signInInBrowser && pendingSignIn !== "") {
        void finishSignIn();
    }
}

/**
 * Signs in to the chosen Jellyfin or Emby server with the username and password typed, and
 * carries the grant of the session, from which the save creates the key. A sign-in already in
 * the dialog is dropped first, so the one it replaces leaves no session on the server, and an
 * answer that arrives after the dialog moved on is dropped on the server too.
 */
async function signInWithPassword() {
    if (!hooks || !autofillData().loginTypes.includes(currentType)) {
        return;
    }
    const usernameField = /** @type {HTMLInputElement|null} */ (byId("connection-sign-in-username"));
    const secretField = /** @type {HTMLInputElement|null} */ (byId("connection-sign-in-secret"));
    const username = String(usernameField?.value || "").trim();
    const password = String(secretField?.value || "");
    const fields = hooks.formData();
    const label = hooks.serviceLabel(currentType);
    if (String(fields.address || "").trim() === "") {
        setLine("connection-sign-in-status", "Enter the address of the " + label + " server above first.");
        byId("connection-address")?.focus();
        return;
    }
    if (username === "") {
        setLine("connection-sign-in-status", "Enter the username of an administrator of " + label + ".");
        usernameField?.focus();
        return;
    }
    resetSignIn();
    const ticket = signInTicket;
    const submit = /** @type {HTMLButtonElement|null} */ (byId("connection-sign-in-password-submit"));
    if (submit) {
        submit.disabled = true;
    }
    setLine("connection-sign-in-status", "Signing in to " + label + "…");

    const response = await requestJson("/settings/connections/sign-in/password", {
        json: {type: fields.type, address: fields.address, port: fields.port, ssl: fields.ssl, base_url: fields.base_url, username, password},
    });
    const data = response.data;
    const servers = /** @type {SignInServer[]} */ (response.ok && data?.ok && Array.isArray(data.servers) ? data.servers : []);
    if (ticket !== signInTicket) {
        const late = servers.map(server => server.grant).filter(grant => grant !== "");
        if (late.length > 0) {
            void requestJson("/settings/connections/sign-in/cancel", {json: {sign_in: "", grants: late}, keepalive: true});
        }
        return;
    }
    clearPasswordFields(false);
    if (submit) {
        submit.disabled = false;
    }
    if (!response.ok || !data?.ok) {
        setLine("connection-sign-in-status", extractErrorMessage(data, response.message || "The sign-in did not finish."));
        secretField?.focus();
        return;
    }
    showServers(servers);
}

/** Asks whether the user approved the sign-in, and shows the servers it reaches when they did. */
async function finishSignIn() {
    if (pendingSignIn === "" || finishAsked) {
        return;
    }
    const ticket = signInTicket;
    const proceed = /** @type {HTMLButtonElement|null} */ (byId("connection-sign-in-continue"));
    if (proceed) {
        proceed.disabled = true;
    }
    setLine("connection-sign-in-status", "Checking the sign-in…");
    finishAsked = true;
    let response;
    try {
        response = await requestJson("/settings/connections/sign-in/finish", {json: {sign_in: pendingSignIn}});
    } finally {
        finishAsked = false;
    }
    if (ticket !== signInTicket) {
        return;
    }
    if (proceed) {
        proceed.disabled = false;
    }
    const data = response.data;
    if (!response.ok || !data?.ok) {
        // The answer may be the one that got lost, so the server drops what it granted.
        void requestJson("/settings/connections/sign-in/cancel", {json: {sign_in: pendingSignIn, grants: []}});
        pendingSignIn = "";
        if (proceed) {
            proceed.hidden = true;
        }
        setLine("connection-sign-in-status", extractErrorMessage(data, response.message || "The sign-in did not finish."));
        return;
    }
    if (data.pending) {
        setLine("connection-sign-in-status", String(data.message || ""));
        return;
    }

    pendingSignIn = "";
    signInInBrowser = false;
    if (proceed) {
        proceed.hidden = true;
    }
    const code = byId("connection-sign-in-code");
    if (code) {
        code.hidden = true;
    }
    showServers(/** @type {SignInServer[]} */ (Array.isArray(data.servers) ? data.servers : []));
}

/**
 * Applies the first address of the preferred server, or of the first server the account owns,
 * and lists every address when there is more than one to choose from.
 *
 * @param {SignInServer[]} servers
 */
function showServers(servers) {
    issuedGrants = servers.map(server => server.grant).filter(grant => grant !== "");
    const choices = servers.flatMap(server => server.addresses.map(address => ({server, address})));
    if (choices.length === 0) {
        setLine("connection-sign-in-status", "The sign-in worked, but the account has no server to connect to.");
        return;
    }
    const preferred = preferredServer === "" ? undefined : choices.find(choice => choice.server.id === preferredServer);
    const first = preferred || choices.find(choice => choice.server.owned) || choices[0];
    applyGrant(first.server, first.address);
    if (choices.length === 1) {
        return;
    }

    const host = byId("connection-sign-in-servers");
    if (!host) {
        return;
    }
    host.replaceChildren(...servers.filter(server => server.addresses.length > 0).map(server => {
        const group = document.createElement("div");
        group.className = "connection-sign-in__server";
        const name = document.createElement("span");
        name.className = "connection-sign-in__server-name";
        name.textContent = server.name || "Server";
        group.append(name, ...server.addresses.map(address => addressButton(server, address, first.server === server && first.address === address)));
        return group;
    }));
    host.hidden = false;
}

/**
 * One address of a server, as a line that applies it.
 *
 * @param {SignInServer} server
 * @param {SignInAddress} address
 * @param {boolean} chosen
 * @returns {HTMLButtonElement}
 */
function addressButton(server, address, chosen) {
    const button = document.createElement("button");
    button.type = "button";
    button.className = "connection-sign-in__address";
    button.setAttribute("aria-pressed", chosen ? "true" : "false");
    const where = address.address + ":" + address.port;
    button.dataset.tooltip = where;
    const place = document.createElement("span");
    place.className = "connection-sign-in__address-where";
    place.textContent = where;
    const kind = document.createElement("span");
    kind.className = "connection-sign-in__address-kind";
    kind.textContent = (address.local ? "Local" : "Remote") + (address.ssl ? ", secure" : "");
    button.append(place, kind);
    button.addEventListener("click", () => {
        applyGrant(server, address);
        byId("connection-sign-in-servers")?.querySelectorAll(".connection-sign-in__address").forEach(other => {
            other.setAttribute("aria-pressed", other === button ? "true" : "false");
        });
    });
    return button;
}

/**
 * Fills the form from one server's address, and carries the grant of its key.
 *
 * @param {SignInServer} server
 * @param {SignInAddress} address
 */
function applyGrant(server, address) {
    if (!hooks) {
        return;
    }
    if (server.addresses.length > 0 && address.address !== "" && hooks.formData().address !== address.address) {
        hooks.fillTarget(address);
    }
    const grant = /** @type {HTMLInputElement|null} */ (byId("connection-api-key-grant"));
    if (grant) {
        grant.value = server.grant;
    }
    hooks.grantChanged();
    const basePath = hooks.formData().base_url;
    grantedTargets = server.addresses.map(each => targetOf({...each, base_url: basePath}));
    const label = hooks.serviceLabel(currentType);
    if (server.key_at_save) {
        grantedLine = label + " accepted the sign-in. When you save the connection, Tabularr creates an API key named Tabularr, so leave API Key blank.";
    } else {
        grantedLine = server.name
            ? label + " supplied the key for " + server.name + ". Leave API Key blank to use it."
            : label + " supplied a key. Leave API Key blank to use it.";
    }
    setLine("connection-sign-in-status", grantedLine);
    refreshKeyLocation();
}

/** Says the granted key stays behind when the address no longer matches the one it was granted for. */
function refreshGrantNote() {
    const grant = /** @type {HTMLInputElement|null} */ (byId("connection-api-key-grant"));
    if (!grant || grant.value === "" || !hooks) {
        return;
    }
    setLine("connection-sign-in-status", grantedTargets.includes(targetOf(hooks.formData()))
        ? grantedLine
        : "The signed-in key belongs to another address. Sign in again for this one, or enter a key.");
}

/**
 * @param {FoundService} service
 * @returns {HTMLButtonElement}
 */
function foundButton(service) {
    const button = document.createElement("button");
    button.type = "button";
    button.className = "connection-finder__service";
    const logo = hooks?.serviceLogo(service.type) || null;
    if (logo) {
        // The small logo, so a found service sits at the height of its two lines.
        logo.classList.add("kind-picker-logo--sm");
        button.append(logo);
    }
    const text = document.createElement("span");
    text.className = "connection-finder__text";
    const name = document.createElement("span");
    name.className = "connection-finder__name";
    name.textContent = service.label + (service.name ? " (" + service.name + ")" : "");
    const detail = document.createElement("span");
    detail.className = "connection-finder__detail";
    setParts(detail, [service.address + ":" + service.port, service.version || "", service.added ? "Added as " + service.added : ""]);
    text.append(name, detail);
    button.append(text);
    button.addEventListener("click", () => {
        if (hooks && hooks.chooseService(service.type)) {
            hooks.fillTarget({address: service.address, port: service.port, ssl: service.ssl});
            refreshKeyLocation();
        }
    });
    return button;
}

/**
 * Asks the server which services answer on a host and lists them.
 *
 * @param {string} host "" for this computer
 */
async function findServices(host) {
    const ticket = ++finderTicket;
    const results = byId("connection-finder-results");
    const where = host === "" ? "this computer" : host;
    setLine("connection-finder-status", "Looking for services on " + where + "…");
    const response = await requestJson("/settings/connections/detect", {json: {host}});
    if (ticket !== finderTicket || !results) {
        return;
    }
    const data = response.data;
    if (!response.ok || !data?.ok) {
        results.replaceChildren();
        setLine("connection-finder-status", extractErrorMessage(data, response.message || "The search did not finish."));
        return;
    }
    const services = /** @type {FoundService[]} */ (Array.isArray(data.services) ? data.services : []);
    results.replaceChildren(...services.map(foundButton));
    setLine("connection-finder-status", services.length === 0
        ? "No service answered on " + where + " at its usual port. Choose a kind below, or search another host."
        : "On " + where + ". Choose one to fill in its address.");
}

/**
 * Wires the finder, the key help and the sign-ins to the dialog.
 *
 * @param {AutofillHooks} dialogHooks
 */
export function initConnectionAutofill(dialogHooks) {
    hooks = dialogHooks;
    byId("connection-finder-form")?.addEventListener("submit", event => {
        event.preventDefault();
        const input = /** @type {HTMLInputElement|null} */ (byId("connection-finder-host"));
        void findServices(String(input?.value || "").trim());
    });
    ["connection-address", "connection-port", "connection-ssl", "connection-base-url", "connection-web-url"].forEach(id => {
        byId(id)?.addEventListener("input", () => {
            refreshKeyLocation();
            refreshGrantNote();
        });
        byId(id)?.addEventListener("change", () => {
            refreshKeyLocation();
            refreshGrantNote();
        });
    });
    // Enter in the username or the password signs in, and never saves the connection.
    ["connection-sign-in-username", "connection-sign-in-secret"].forEach(id => {
        byId(id)?.addEventListener("keydown", event => {
            if (event.key === "Enter") {
                event.preventDefault();
                void signInWithPassword();
            }
        });
    });
    window.addEventListener("pagehide", resetSignIn);
    window.removeEventListener("focus", finishOnReturn);
    window.addEventListener("focus", finishOnReturn);
    if (typeof BroadcastChannel === "function") {
        returnChannel = new BroadcastChannel(RETURN_CHANNEL);
        returnChannel.addEventListener("message", event => {
            if (event.data?.returned && pendingSignIn !== "") {
                void finishSignIn();
            }
        });
    }
}

/**
 * Shows or hides the finder. Showing it for the first time since the dialog opened asks this
 * computer.
 *
 * @param {boolean} shown
 */
export function showFinder(shown) {
    const finder = byId("connection-finder");
    if (!finder) {
        return;
    }
    const first = shown && finder.dataset.searched !== "1";
    finder.hidden = !shown;
    if (first) {
        finder.dataset.searched = "1";
        void findServices("");
    }
}

/**
 * Puts the key help and the sign-in on the chosen type, dropping a sign-in of another type and
 * the username typed for it, which names an account of another server.
 *
 * @param {string} type "" on the picker
 */
export function applyAutofillType(type) {
    if (type !== currentType) {
        resetSignIn();
        clearPasswordFields(true);
    }
    currentType = type;
    refreshKeyLocation();
    refreshSignIn();
}

/**
 * Starts the chosen service's sign-in for the server whose id is given, which the sign-in picks
 * among the account's servers. It runs inside the click that asked for it, so the browser lets
 * the sign-in page open in a new tab.
 *
 * @param {string} serverId "" for no preference
 */
export function startSignInFor(serverId) {
    preferredServer = serverId;
    void startSignIn();
}

/**
 * Says whether the connection the dialog edits holds a key that a sign-in created, so the
 * Account row says before a new sign-in that the new one deletes that key. Call it before
 * {@link applyAutofillType}.
 *
 * @param {boolean} created
 */
export function setKeyFromSignIn(created) {
    keyFromSignIn = created;
}

/** Clears everything for a dialog that opens again. */
export function resetAutofill() {
    finderTicket++;
    currentType = "";
    keyFromSignIn = false;
    resetSignIn();
    const finder = byId("connection-finder");
    if (finder) {
        delete finder.dataset.searched;
        finder.hidden = true;
    }
    clearPasswordFields(true);
    const host = /** @type {HTMLInputElement|null} */ (byId("connection-finder-host"));
    if (host) {
        host.value = "";
    }
    byId("connection-finder-results")?.replaceChildren();
    setLine("connection-finder-status", "");
}

/**
 * Drops the sign-in and its grants when the dialog is canceled. A save needs no call, because
 * the server drops the grants once it stores the key.
 */
export function discardSignIn() {
    resetSignIn();
}

/** @returns {string} the grant the form carries, or "" */
export function currentGrant() {
    return /** @type {HTMLInputElement|null} */ (byId("connection-api-key-grant"))?.value || "";
}

registerActions({
    "connections.sign-in-start": () => {
        void startSignIn();
    },
    "connections.sign-in-finish": () => {
        void finishSignIn();
    },
    "connections.sign-in-password": () => {
        void signInWithPassword();
    },
});
