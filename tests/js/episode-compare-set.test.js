/**
 * Tests for Set in Plex in the footer of Compare Episodes: it sets the order at once when Plex
 * shows nothing the list cannot, and otherwise opens Set Episode Order in Plex on the order with
 * the files that change shown, the reason, and a way back.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {beforeEach, describe, expect, it, vi} from "vitest";

const requestJson = vi.fn();
const openEpisodeOrder = vi.fn(() => Promise.resolve());
/** @type {Array<{jobId: string, title: string, wish: string, then: (status: string, message: string) => void}>} */
const followed = [];
vi.mock("app/json-request", () => ({requestJson}));
vi.mock("app/set-episode-order", () => ({
    openEpisodeOrder,
    followRun: (jobId, title, wish, then) => followed.push({jobId, title, wish, then}),
}));

const {setInPlex} = await import("app/episode-compare");

/**
 * The footer's Set in Plex, in a Compare Episodes opened in the modal anchor named.
 *
 * @param {string} anchor @returns {HTMLButtonElement}
 */
function footer(anchor = "task-log-modal-anchor") {
    document.body.innerHTML = `<div id="${anchor}"><div class="modal-backdrop" id="episode-compare-modal">
        <div class="modal-footer" id="episode-compare-footer">
            <div class="inline-status" id="episode-compare-footer-status" data-compare-footer-status></div>
            <button type="button" class="btn btn--primary" data-action="episode-compare.set-in-plex" data-compare-title="7" data-compare-wish="order:tmdbAiring"
                    data-compare-name="TMDB Aired" data-compare-back="/partials/title/7/episode-compare?service=tmdb&amp;order=aired">Set in Plex</button>
        </div></div></div>`;
    return /** @type {HTMLButtonElement} */ (document.querySelector("button"));
}

const said = () => document.querySelector("[data-compare-footer-status]")?.textContent?.trim();

describe("Set in Plex in Compare Episodes", () => {
    beforeEach(() => {
        requestJson.mockReset();
        openEpisodeOrder.mockClear();
        followed.length = 0;
    });

    it("sets the order at once, shows its work, and then says it is set with Undo in the button's place", async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {job_id: 41, connection: "plex-1"}}});
        const button = footer();

        await setInPlex(button);

        expect(requestJson).toHaveBeenCalledWith("/ui/title/7/set-episode-order/direct", {json: {wish: "order:tmdbAiring", name: "TMDB Aired"}});
        expect(button.disabled).toBe(true);
        expect([button.getAttribute("aria-busy"), button.getAttribute("aria-pressed")]).toEqual(["true", "true"]);
        expect(button.querySelector(".spinner")).not.toBeNull();
        expect(said()).toBe("Setting TMDB Aired in Plex…");
        expect(followed.map(({jobId, title, wish}) => [jobId, title, wish])).toEqual([["41", "7", "order:tmdbAiring"]]);

        followed[0].then("completed", "");

        expect(said()).toBe("TMDB Aired is set in Plex.");
        const undo = document.querySelector("#episode-compare-footer .btn--primary");
        expect(undo?.textContent).toBe("Undo…");
        expect(undo?.getAttribute("data-action")).toBe("set-episode-order.open-dialog");
        expect(undo?.getAttribute("data-set-order-mode")).toBe("undo");
        expect(undo?.getAttribute("data-set-order-titles")).toBe("7");
    });

    it("opens Set Episode Order in Plex on the order with the changes shown, the reason, and a way back", async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {review: "Setting TMDB Aired can move watch marks, so Set Episode Order in Plex lists the files that change and saves the watch history before you set it.", connection: "plex-1"}}});
        const button = footer();

        await setInPlex(button);

        expect(openEpisodeOrder).toHaveBeenCalledWith({
            titles: ["7"],
            wish: "order:tmdbAiring",
            connection: "plex-1",
            filter: "change",
            note: "Setting TMDB Aired can move watch marks, so Set Episode Order in Plex lists the files that change and saves the watch history before you set it.",
            back: "/partials/title/7/episode-compare?service=tmdb&order=aired",
            into: "#task-log-modal-anchor",
        });
        expect(button.disabled).toBe(false);
        expect(button.textContent).toBe("Set in Plex");
        expect(followed).toEqual([]);
    });

    /**
     * ORDER-STAND-IN-AND-PICTURES 5 COMPARE-OPENERS: the Task Monitor opens Compare Episodes in the
     * anchor stacked over it, so Set Episode Order in Plex opens there too and leaves the Task
     * Monitor open under it, rather than replace the Task Monitor and open under Compare Episodes.
     */
    it("opens Set Episode Order in Plex in the layer Compare Episodes is in", async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {review: "Plex would not show 21 files as the right episode.", connection: "plex-1"}}});

        await setInPlex(footer("task-monitor-stack-anchor"));

        expect(openEpisodeOrder).toHaveBeenCalledWith(expect.objectContaining({into: "#task-monitor-stack-anchor"}));
    });

    /**
     * OWNER-ORDER-NAMES-WEIGHT: the order's name in each sentence of the footer, and in the note Set
     * Episode Order in Plex opens with, is an element of its own, drawn at a medium weight.
     */
    it("draws the order's name in each sentence as its own element", async () => {
        const name = () => document.querySelector("[data-compare-footer-status] .order-name")?.textContent;
        requestJson.mockResolvedValue({ok: true, data: {data: {job_id: 41, connection: "plex-1"}}});
        await setInPlex(footer());
        expect(name()).toBe("TMDB Aired");
        followed[0].then("completed", "");
        expect(name()).toBe("TMDB Aired");

        requestJson.mockResolvedValue({ok: true, data: {data: {nothing: "Plex shows this series in TMDB Aired already.", nothing_html: "Plex shows this series in <span class=\"order-name\">TMDB Aired</span> already."}}});
        await setInPlex(footer());
        expect([said(), name()]).toEqual(["Plex shows this series in TMDB Aired already.", "TMDB Aired"]);

        const note = "Setting <span class=\"order-name\">TMDB Aired</span> can move watch marks.";
        requestJson.mockResolvedValue({ok: true, data: {data: {review: "Setting TMDB Aired can move watch marks.", review_html: note, connection: "plex-1"}}});
        await setInPlex(footer());
        expect(openEpisodeOrder).toHaveBeenCalledWith(expect.objectContaining({note}));
    });

    it("says why nothing is set, and a failure leaves the button ready", async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {nothing: "Plex shows this series in TMDB Aired already."}}});
        const button = footer();
        await setInPlex(button);
        expect(said()).toBe("Plex shows this series in TMDB Aired already.");
        expect(openEpisodeOrder).not.toHaveBeenCalled();

        requestJson.mockResolvedValue({ok: false, message: "Plex did not answer."});
        await setInPlex(button);
        expect(said()).toBe("Plex did not answer.");
        expect(button.disabled).toBe(false);
    });

    it("leaves the button ready again when the run fails", async () => {
        requestJson.mockResolvedValue({ok: true, data: {data: {job_id: 42}}});
        const button = footer();
        await setInPlex(button);

        followed[0].then("failed", "Plex refused the change.");

        expect(said()).toBe("Plex refused the change.");
        expect(button.disabled).toBe(false);
        expect(button.textContent).toBe("Set in Plex");
    });
});
