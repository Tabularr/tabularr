/**
 * Tests for the media servers' buttons in the footer of Compare Episodes: Set in Plex, Set in
 * Jellyfin, and Set in Emby open Set Episode Order in Media Servers on their server with the order
 * chosen, as the series' Episode Matching card opens it, in the layer Compare Episodes is in and
 * with a way back to the list.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {beforeEach, describe, expect, it, vi} from "vitest";

const openEpisodeOrder = vi.fn(() => Promise.resolve());
vi.mock("app/set-episode-order", () => ({openEpisodeOrder}));

const {setInServer} = await import("app/episode-compare");
const {getComboboxFromElement, initComboboxAuto} = await import("app/combobox");
const {toast} = await import("app/toast");

/**
 * The `data-combo` attribute of the order's combo box, as the view draws it.
 *
 * @param {string} marksHtml the marks of TMDB Aired
 * @returns {string}
 */
function orderCombo(marksHtml) {
    const config = {name: "pick", value: "themoviedb|aired:", className: "combobox--sm", ariaLabel: "Episode Order", options: [
        {value: "themoviedb|aired:", label: "TMDB Aired: All 2 at the same episode number", marksHtml},
        {value: "themoviedb|dvd:d1", label: "TMDB DVD: 1 of 2 at the same episode number", marksHtml: ""},
    ]};
    return JSON.stringify(config).replace(/&/g, "&amp;").replace(/"/g, "&quot;");
}

/**
 * A footer's Set of one server, in a Compare Episodes opened in the modal anchor named.
 *
 * @param {string} type @param {string} connection @param {string} wish @param {string} anchor
 * @returns {HTMLButtonElement}
 */
function footer(type, connection, wish, anchor = "task-log-modal-anchor") {
    document.body.innerHTML = `<div id="${anchor}"><div class="modal-backdrop" id="episode-compare-modal">
        <div class="modal-footer" id="episode-compare-footer">
            <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status></div>
            <button type="button" class="btn btn--primary" data-action="episode-compare.set-in-server" data-set-order-titles="7"
                    data-set-order-wish="${wish}" data-set-order-connection="${connection}"
                    data-compare-back="/partials/title/7/episode-compare?service=tmdb&amp;order=aired">Set in ${type}…</button>
        </div></div></div>`;
    return /** @type {HTMLButtonElement} */ (document.querySelector("button"));
}

describe("A media server's Set in Compare Episodes", () => {
    beforeEach(() => {
        openEpisodeOrder.mockClear();
    });

    it.each([
        ["Plex", "plex-2", "order:tmdbAiring"],
        ["Jellyfin", "jellyfin-5", "order:dvd"],
        ["Emby", "emby-6", "library"],
    ])("opens Set Episode Order on %s with the order chosen and a way back", async (type, connection, wish) => {
        await setInServer(footer(type, connection, wish));

        expect(openEpisodeOrder).toHaveBeenCalledWith({
            mode: "set",
            titles: ["7"],
            wish,
            connection,
            back: "/partials/title/7/episode-compare?service=tmdb&order=aired",
            into: "#task-log-modal-anchor",
        });
    });

    /**
     * ORDER-STAND-IN-AND-PICTURES 5 COMPARE-OPENERS: the Task Monitor opens Compare Episodes in the
     * anchor stacked over it, so Set Episode Order opens there too and leaves the Task Monitor open
     * under it, rather than replace the Task Monitor and open under Compare Episodes.
     */
    it("opens Set Episode Order in the layer Compare Episodes is in", async () => {
        await setInServer(footer("Jellyfin", "jellyfin-5", "order:dvd", "task-monitor-stack-anchor"));

        expect(openEpisodeOrder).toHaveBeenCalledWith(expect.objectContaining({into: "#task-monitor-stack-anchor"}));
    });
});

/**
 * A run that ends redraws the Episode Matching cards of its series, and an open Compare Episodes of
 * one of them draws its footer again, so a busy Set there ends as the card's does.
 */
describe("A run that ends while Compare Episodes is open", () => {
    const den = '<span class="pm-users"><span class="pm-users__app" data-tooltip="Den shows it">Den</span></span>';
    const answer = (marksHtml) => `<div class="list-toolbar eo-toolbar">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo(marksHtml)}" hx-get="/partials/title/7/episode-compare?body=1"></div></div>
        <div class="modal-footer" id="episode-compare-footer" hx-swap-oob="true">
            <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status>Lab Jellyfin shows this series in TMDB Aired already.</div>
            <button type="button" class="btn btn--primary" disabled aria-pressed="true">Set in Jellyfin…</button>
        </div>`;

    /** A Compare Episodes of title 7 on TMDB Aired, its Set in Jellyfin busy. */
    function openCompare() {
        document.body.innerHTML = `<div id="task-log-modal-anchor"><div class="modal-backdrop" id="episode-compare-modal">
            <div class="modal-body" id="episode-compare-body">
                <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo('<span class="pm-users"><span class="pm-users__app">spinner</span></span>')}" hx-get="/partials/title/7/episode-compare?body=1"></div>
                <div id="eo-table">the list</div>
            </div>
            <div class="modal-footer" id="episode-compare-footer">
                <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status>Tabularr sets this order in Jellyfin.</div>
                <button type="button" class="btn btn--primary" disabled aria-busy="true">Set in Jellyfin…</button>
            </div></div></div>`;
        initComboboxAuto();
    }

    beforeEach(() => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve(new Response(answer(den), {status: 200}))));
    });

    it("draws the footer of its series again and leaves the list as it was", async () => {
        openCompare();
        const list = document.getElementById("eo-table");

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.querySelector("#episode-compare-footer [aria-busy]")).toBeNull());

        expect(fetch).toHaveBeenCalledWith("/partials/title/7/episode-compare?body=1&pick=themoviedb%7Caired%3A");
        expect(document.getElementById("episode-compare-footer-status")?.textContent).toBe("Lab Jellyfin shows this series in TMDB Aired already.");
        expect(document.querySelector("#episode-compare-footer button")?.getAttribute("aria-pressed")).toBe("true");
        expect(document.getElementById("episode-compare-footer")?.hasAttribute("hx-swap-oob")).toBe(false);
        expect(document.getElementById("eo-table")).toBe(list);
    });

    it("draws the marks in the order's box again and keeps the box and its choice", async () => {
        openCompare();
        const box = document.querySelector("#eo-order-pick .combobox");
        getComboboxFromElement(/** @type {HTMLElement} */ (box))?.setValue("themoviedb|dvd:d1", true);

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(getComboboxFromElement(/** @type {HTMLElement} */ (box))?.getOptions()[0].marksHtml).toBe(den));

        expect(document.querySelector("#eo-order-pick .combobox")).toBe(box);
        expect(getComboboxFromElement(/** @type {HTMLElement} */ (box))?.getValue()).toBe("themoviedb|dvd:d1");
    });

    it("shows the new marks in the box when they are the chosen order's, and none once no app uses it", async () => {
        openCompare();
        expect(document.querySelector("#eo-order-pick .combobox-marks")?.textContent).toBe("spinner");

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.querySelector("#eo-order-pick .combobox-marks")?.textContent).toBe("Den"));

        vi.mocked(fetch).mockResolvedValueOnce(new Response(answer(""), {status: 200}));
        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.querySelector("#eo-order-pick .combobox-marks")?.hasAttribute("hidden")).toBe(true));
    });

    /**
     * 467-REVIEW: a run this tab did not follow, such as one started in another tab or before the
     * page was loaded again, raises no redraw of the cards, but its end comes through the live
     * update, so a busy Set in an open Compare Episodes ends as the card's does.
     */
    it("draws the footer again when any task ends while a Set there is busy", async () => {
        openCompare();

        document.body.dispatchEvent(new CustomEvent("task-run-ended", {bubbles: true}));
        await vi.waitFor(() => expect(document.querySelector("#episode-compare-footer [aria-busy]")).toBeNull());

        expect(fetch).toHaveBeenCalledWith("/partials/title/7/episode-compare?body=1&pick=themoviedb%7Caired%3A");
    });

    it("draws the footer again when any task ends while an app in the order's box is being moved", async () => {
        openCompare();
        const box = /** @type {HTMLElement} */ (document.querySelector("#eo-order-pick .combobox"));
        getComboboxFromElement(box)?.setOptions([
            {value: "themoviedb|aired:", label: "TMDB Aired", marksHtml: ""},
            {value: "themoviedb|dvd:d1", label: "TMDB DVD", marksHtml: '<span class="pm-users"><span class="pm-users__logo" data-order-waiting>spinner</span></span>'},
        ]);
        document.querySelector("#episode-compare-footer [aria-busy]")?.removeAttribute("aria-busy");

        document.body.dispatchEvent(new CustomEvent("task-run-ended", {bubbles: true}));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
    });

    it("asks nothing when a task ends and nothing in Compare Episodes waits", async () => {
        openCompare();
        document.querySelector("#episode-compare-footer [aria-busy]")?.removeAttribute("aria-busy");

        document.body.dispatchEvent(new CustomEvent("task-run-ended", {bubbles: true}));
        await Promise.resolve();

        expect(fetch).not.toHaveBeenCalled();
    });

    /**
     * 467-REVIEW: Set in Tabularr answers with only the footer, so the marks in the order's box
     * still showed Tabularr on the order it left until Compare Episodes was opened again.
     */
    it("draws the marks again when Set in Tabularr moves the series to another order", async () => {
        openCompare();

        document.body.dispatchEvent(new CustomEvent("metadataChoicesSaved", {bubbles: true, detail: {titleIds: [7], quiet: true}}));
        await vi.waitFor(() => expect(document.querySelector("#eo-order-pick .combobox-marks")?.textContent).toBe("Den"));
    });

    /**
     * 467-REVIEW: the footer drawn again after a run ended dropped what Set in Tabularr did and its
     * Undo, because the server draws a footer without either, so the Undo went away unasked.
     */
    it("keeps what Set in Tabularr did and its Undo when the footer is drawn again", async () => {
        openCompare();
        const footer = /** @type {HTMLElement} */ (document.getElementById("episode-compare-footer"));
        footer.innerHTML = `<div class="inline-status inline-status--success" id="episode-compare-footer-status" data-compare-footer-status>Tabularr numbers this series by TMDB DVD now.</div>
            <button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>
            <button type="button" class="btn btn--ghost" data-row-action="undo-use" hx-post="/ui/title/7/episode-orders/undo-use">Undo</button>
            <button type="button" class="btn btn--primary" disabled aria-busy="true">Set in Jellyfin…</button>`;
        vi.mocked(fetch).mockResolvedValueOnce(new Response(`<div id="eo-order-pick" data-combo="${orderCombo(den)}" hx-get="/partials/title/7/episode-compare?body=1"></div>
            <div class="modal-footer" id="episode-compare-footer" hx-swap-oob="true">
                <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status></div>
                <button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>
                <button type="button" class="btn btn--ghost" disabled aria-pressed="true">Set in Tabularr</button>
                <button type="button" class="btn btn--secondary" disabled aria-pressed="true">Set in Jellyfin…</button>
            </div>`, {status: 200}));

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.querySelector("#episode-compare-footer [aria-busy]")).toBeNull());

        expect(document.getElementById("episode-compare-footer-status")?.textContent).toBe("Tabularr numbers this series by TMDB DVD now.");
        expect(document.getElementById("episode-compare-footer-status")?.classList.contains("inline-status--success")).toBe(true);
        expect([...document.querySelectorAll("#episode-compare-footer button")].map((button) => button.textContent?.trim())).toEqual(["Close", "Undo", "Set in Jellyfin…"]);
    });

    it("leaves the footer of another series as it is", async () => {
        openCompare();

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["8"]}}));
        await Promise.resolve();

        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector("#episode-compare-footer [aria-busy]")).not.toBeNull();
    });
});

/** A request for another order that fails puts the order the dialog shows back in the box. */
describe("The order's combo box when the dialog cannot draw another order", () => {
    it("goes back to the order the dialog shows and says why", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo("")}" hx-get="/partials/title/7/episode-compare?body=1"></div>
            <div class="inline-status" id="episode-compare-status" role="alert"></div></div></div>`;
        initComboboxAuto();
        const pick = /** @type {HTMLElement} */ (document.getElementById("eo-order-pick"));
        const combo = getComboboxFromElement(pick);
        combo?.setValue("themoviedb|dvd:d1", true);
        vi.spyOn(toast, "error");

        pick.dispatchEvent(new CustomEvent("htmx:sendError", {bubbles: true, detail: {elt: pick, xhr: {status: 0, responseText: ""}}}));

        expect(combo?.getValue()).toBe("themoviedb|aired:");
        expect(/** @type {HTMLInputElement} */ (document.querySelector("#eo-order-pick input[name='pick']")).value).toBe("themoviedb|aired:");
        expect(document.getElementById("episode-compare-status")?.textContent?.trim()).toBe("The server did not answer.");
    });
});

/**
 * Choosing an order draws the dialog's body again, the order's combo box with it, so the focus
 * goes back to the new box rather than to the page.
 */
describe("The order's combo box after another order is drawn", () => {
    it("takes the focus back", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo("")}" hx-get="/partials/title/7/episode-compare?body=1"></div></div></div>`;
        const asked = document.createElement("div");
        asked.id = "eo-order-pick";
        initComboboxAuto();

        document.getElementById("episode-compare-body")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {requestConfig: {elt: asked}}}));

        expect(document.activeElement).toBe(document.getElementById("eo-order-pick-input"));
    });

    it("leaves the focus alone after another request of the dialog", () => {
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div id="eo-order-pick" class="eo-order-pick" data-combo="${orderCombo("")}" hx-get="/partials/title/7/episode-compare?body=1"></div>
            <button id="clear">Clear My Choices</button></div></div>`;
        initComboboxAuto();
        const clear = /** @type {HTMLElement} */ (document.getElementById("clear"));
        clear.focus();

        document.getElementById("episode-compare-body")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {requestConfig: {elt: clear}}}));

        expect(document.activeElement).toBe(clear);
    });
});
