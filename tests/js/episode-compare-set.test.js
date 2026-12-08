/**
 * Tests for the media servers' buttons in the footer of Compare Episodes: Set in Plex, Set in
 * Jellyfin, and Set in Emby open Set Episode Order in Media Servers on their server with the order
 * chosen, as the series' Episode Matching card opens it, in the layer Compare Episodes is in and
 * with a way back to the list.
 *
 * A press on the marks in the order's box opens the box's list, as a press on the box does.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {beforeEach, describe, expect, it, vi} from "vitest";

const openEpisodeOrder = vi.fn(() => Promise.resolve());
vi.mock("app/set-episode-order", () => ({openEpisodeOrder}));

const {openOrder, setInServer} = await import("app/episode-compare");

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
    const answered = `<div class="list-toolbar eo-toolbar"><div class="eo-order-pick eo-order-pick--one">
            <select name="pick" aria-describedby="eo-order-users"><option value="themoviedb|aired:" selected>TMDB Aired</option></select>
            <span class="eo-order-pick__users" id="eo-order-users"><span class="pm-users"><span class="pm-users__app">Den</span></span></span>
        </div></div>
        <div class="modal-footer" id="episode-compare-footer" hx-swap-oob="true">
            <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status>Lab Jellyfin shows this series in TMDB Aired already.</div>
            <button type="button" class="btn btn--primary" disabled aria-pressed="true">Set in Jellyfin…</button>
        </div>`;

    /** A Compare Episodes of title 7 on TMDB Aired, its Set in Jellyfin busy. */
    function openCompare() {
        document.body.innerHTML = `<div id="task-log-modal-anchor"><div class="modal-backdrop" id="episode-compare-modal">
            <div class="modal-body" id="episode-compare-body">
                <div class="eo-order-pick eo-order-pick--one">
                    <select name="pick" hx-get="/partials/title/7/episode-compare?body=1" aria-describedby="eo-order-users"><option value="themoviedb|aired:" selected>TMDB Aired</option></select>
                    <span class="eo-order-pick__users" id="eo-order-users"><span class="pm-users"><span class="pm-users__app">spinner</span></span></span>
                </div>
                <div id="eo-table">the list</div>
            </div>
            <div class="modal-footer" id="episode-compare-footer">
                <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status>Tabularr sets this order in Jellyfin.</div>
                <button type="button" class="btn btn--primary" disabled aria-busy="true">Set in Jellyfin…</button>
            </div></div></div>`;
    }

    beforeEach(() => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve(new Response(answered, {status: 200}))));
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

    it("draws the marks in the order's box again and keeps the box itself", async () => {
        openCompare();
        const pick = document.querySelector("select[name='pick']");

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.getElementById("eo-order-users")?.textContent).toBe("Den"));

        expect(document.querySelector("select[name='pick']")).toBe(pick);
        expect(pick?.getAttribute("aria-describedby")).toBe("eo-order-users");
        expect(document.querySelector(".eo-order-pick")?.className).toBe("eo-order-pick eo-order-pick--one");
    });

    it("takes the marks away when no app uses the order any more", async () => {
        openCompare();
        vi.mocked(fetch).mockResolvedValueOnce(new Response(answered.replace(/<span class="eo-order-pick__users[\s\S]*?<\/span><\/span><\/span>/, "").replace(" eo-order-pick--one", "").replace(' aria-describedby="eo-order-users"', ""), {status: 200}));

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["7"]}}));
        await vi.waitFor(() => expect(document.getElementById("eo-order-users")).toBeNull());

        expect(document.querySelector(".eo-order-pick")?.className).toBe("eo-order-pick");
        expect(document.querySelector("select[name='pick']")?.hasAttribute("aria-describedby")).toBe(false);
    });

    it("leaves the footer of another series as it is", async () => {
        openCompare();

        document.body.dispatchEvent(new CustomEvent("episode-order-cards-redraw", {bubbles: true, detail: {titleIds: ["8"]}}));
        await Promise.resolve();

        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector("#episode-compare-footer [aria-busy]")).not.toBeNull();
    });
});

describe("The marks in the order's box", () => {
    it("open the box's list when pressed", () => {
        document.body.innerHTML = `<div class="eo-order-pick eo-order-pick--one"><select name="pick"><option>TMDB Aired</option></select>
            <span class="eo-order-pick__users" data-action="episode-compare.open-order"><span class="pm-users"><span class="pm-users__app"></span></span></span></div>`;
        const pick = /** @type {HTMLSelectElement} */ (document.querySelector("select"));
        pick.showPicker = vi.fn();

        openOrder(/** @type {HTMLElement} */ (document.querySelector(".eo-order-pick__users")));

        expect(pick.showPicker).toHaveBeenCalledOnce();
        expect(document.activeElement).toBe(pick);
    });

    it("put the focus on the box when the browser cannot open its list", () => {
        document.body.innerHTML = `<div class="eo-order-pick eo-order-pick--one"><select name="pick"><option>TMDB Aired</option></select>
            <span class="eo-order-pick__users" data-action="episode-compare.open-order"><span class="pm-users"><span class="pm-users__app"></span></span></span></div>`;
        const pick = /** @type {HTMLSelectElement} */ (document.querySelector("select"));
        pick.showPicker = vi.fn(() => {
            throw new DOMException("Not allowed", "NotAllowedError");
        });

        expect(() => openOrder(/** @type {HTMLElement} */ (document.querySelector(".eo-order-pick__users")))).not.toThrow();
        expect(document.activeElement).toBe(pick);
    });
});
