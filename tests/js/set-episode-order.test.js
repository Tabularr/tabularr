/**
 * The Set Episode Order in Plex dialog: what it reads, what it sends, and how its buttons follow.
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

const requestJson = vi.fn();
const followJob = vi.fn();
const toast = {success: vi.fn(), info: vi.fn(), error: vi.fn()};
const actions = {};

vi.mock("app/json-request", () => ({requestJson}));
vi.mock("app/restore-job", () => ({followJob}));
vi.mock("app/toast", () => ({toast}));
vi.mock("app/actions", () => ({registerActions: (map) => Object.assign(actions, map)}));

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const settle = async (steps = 12) => {
    for (let step = 0; step < steps; step++) {
        await flush();
    }
};
/**
 * Waits turn by turn until `ready` holds, so a test waits for the state it needs however slowly a
 * loaded machine runs, and no longer than that state takes. The test's own time limit ends a wait
 * for a state that never comes.
 *
 * @param {() => boolean} ready
 */
const until = async (ready) => {
    while (!ready()) {
        await flush();
    }
};

/** What Plex answers for a series, by its id. */
let answers = {};
/** What Tabularr kept of a series from an earlier open, by its id. */
let kept = {};
/** The series whose kept read Plex says changed. */
let changed = [];
/** @type {string[]} */
let asked = [];
/** @type {Array<{url: string, json: any}>} */
let posted = [];
/** The ids of a rows request that is refused. */
let refused = [];
/** What Plex answers for one series opened by its arrow, by its id. */
let views = {};

/** The combobox's own module, loaded again with the dialog's script so both share one registry. */
let combobox;

/**
 * The host of an order list, which the views draw as a combobox.
 *
 * @param {string} action @param {string} value @param {Array<[string, string]>} options @param {string} [extra]
 */
function list(action, value, options, extra = "") {
    const config = JSON.stringify({value, changeEvent: true, options: options.map(([optionValue, label]) => ({value: optionValue, label}))});
    return `<div${extra} data-action-change="${action}" data-combo='${config}'></div>`;
}

/** Picks a value in a list's combobox, as a click on its option does, and returns the list. @param {Element} host @param {string} value */
function choose(host, value) {
    combobox.initComboboxAuto();
    combobox.getComboboxFromElement(host).setValue(value, true);
    return host;
}

function row(order, {blocked = false, notRight = 0, mixes = 0, preserve = true, isKept = false, name = "Series"} = {}) {
    return `<tr data-set-order-read data-set-order-order="${order}" data-set-order-not-right="${notRight}" data-set-order-mixes="${mixes}"${preserve ? " data-set-order-preserve" : ""}${blocked ? " data-set-order-blocked" : ""}${isKept ? " data-set-order-kept" : ""}>
        <td><input type="checkbox" data-set-order-check${blocked ? " disabled" : ""}><template data-set-order-confirm><td class="so-name"><span class="so-name__text">${name}</span></td><td>${order}</td><td>TV Shows</td><td>No watch marks move</td></template></td>
        <td class="so-name"><button type="button" data-action="set-episode-order.open-series"></button><span class="so-name__text">${name}</span></td>
        <td>${list("set-episode-order.row-wish", order, [[order, order]])}</td></tr>`;
}

/** The view of one series that its arrow opens, as Plex answers it in an order. */
function view(order) {
    return `<div data-set-order-read data-set-order-order="${order}">${list("set-episode-order.series-wish", order, [[order, order], ["order:z", "Z"]])}<p data-episodes="${order}"></p></div>`;
}

function block(order, {isKept = false} = {}) {
    return `<div data-set-order-read data-set-order-order="${order}" data-set-order-preserve${isKept ? " data-set-order-kept" : ""}><button data-set-order-one></button></div>`;
}

function summary(order, {notRight = 0, blocked = false} = {}) {
    return `<tr data-set-order-read data-set-order-summary data-set-order-order="${order}" data-set-order-not-right="${notRight}" data-set-order-mixes="0" data-set-order-preserve${blocked ? " data-set-order-blocked" : ""}><td><input type="checkbox" data-set-order-check${blocked ? " disabled" : ""}></td><td><span data-set-order-waiting="Reading…">Kept from an earlier read.</span></td></tr>`;
}

function waiting() {
    return `<tr><td><input type="checkbox" data-set-order-check></td><td><span data-set-order-waiting="Reading…">Not read from Plex yet.</span></td></tr>`;
}

function several(ids, {mode = "set", wish = "best", writes = true, pageSize = 0, batch = 5, summaries = {}, pick = "", server = "Plex"} = {}) {
    document.body.innerHTML = `<div id="task-log-modal-anchor"><div id="set-episode-order-modal"><div data-set-order="${mode}"${pick === "" ? "" : ` data-set-order-pick="${pick}"`} data-set-order-server="${server}" data-set-order-connection="plex-1" data-set-order-group="" data-set-order-titles="${ids.join(",")}" data-set-order-page-size="${pageSize || ids.length}" data-set-order-read-batch="${batch}" data-set-order-allowed>
        <div class="modal-body">
        ${list("set-episode-order.wish", wish, [["best", "Best"], ["library", "Library"]], " data-set-order-all")}
        <input type="checkbox" role="switch" data-set-order-pick-several>
        <button data-action="set-episode-order.filter" data-set-order-filter="" aria-pressed="true" class="segmented-control__item"><span class="segmented-control__count">0</span></button>
        <button data-action="set-episode-order.filter" data-set-order-filter="not-right" aria-pressed="false" class="segmented-control__item"><span class="segmented-control__count">0</span></button>
        <button data-action="set-episode-order.filter" data-set-order-filter="blocked" aria-pressed="false" class="segmented-control__item"><span class="segmented-control__count">0</span></button>
        <button data-action="set-episode-order.filter" data-set-order-filter="unread" aria-pressed="false" class="segmented-control__item"><span class="segmented-control__count">0</span></button>
        <span data-set-order-progress></span>
        <table class="so-list"><thead><tr><th><input type="checkbox" data-set-order-check-all></th></tr></thead>${ids.map((id) => `<tbody data-set-order-series="${id}" data-set-order-wish="${wish}">${summaries[id] ?? waiting()}</tbody>`).join("")}</table>
        <div data-set-order-pager></div>
        <div data-set-order-detail data-set-order-on="detail" hidden><button data-action="set-episode-order.back">All Series</button><span data-set-order-crumb></span><div data-set-order-detail-body></div></div>
        <div data-set-order-on="confirm" hidden><p data-set-order-confirm-text></p><table><tbody data-set-order-confirm-rows></tbody></table></div>
        <div data-set-order-on="confirm" hidden>
        <div data-set-order-preserve-box hidden><input type="checkbox" id="set-episode-order-preserve" checked data-set-order-writes="${writes ? "1" : "0"}"></div>
        <p data-set-order-untouched hidden>Watch history stays as it is.</p>
        </div>
        <div data-set-order-status></div>
        </div>
        <div class="modal-footer"><button data-action="modal.remove" data-set-order-on="choose">Cancel</button><button data-action="set-episode-order.back" data-set-order-on="detail confirm" hidden>Back</button><button data-set-order-review data-set-order-on="choose detail">Review</button><button data-set-order-dry-run data-set-order-on="confirm" hidden>Dry Run</button><button data-set-order-commit data-set-order-label="Set Order" data-set-order-on="confirm" hidden>Set Order</button></div>
    </div></div></div>`;

    return document.querySelector("[data-set-order]");
}

function one(id, {wish = "best", server = "Plex"} = {}) {
    document.body.innerHTML = `<div id="task-log-modal-anchor"><div id="set-episode-order-modal"><div data-set-order="set" data-set-order-server="${server}" data-set-order-connection="plex-1" data-set-order-group="" data-set-order-titles="${id}" data-set-order-page-size="20" data-set-order-read-batch="5" data-set-order-allowed>
        <div data-set-order-series="${id}" data-set-order-wish="${wish}"><p data-set-order-waiting="Reading the series from Plex…">Reading the series from Plex…</p></div>
        <div data-set-order-status></div>
        <div class="modal-footer"><button data-action="modal.remove">Cancel</button><button data-set-order-commit data-set-order-label="Set Order">Set Order</button></div>
    </div></div></div>`;

    return document.querySelector("[data-set-order]");
}

const commit = () => document.querySelector("[data-set-order-commit]");
/** A button that opens the dialog for series in an order. @param {string} titles @param {string} wish */
const opener = (titles, wish) => {
    const button = document.createElement("button");
    button.dataset.setOrderTitles = titles;
    button.dataset.setOrderWish = wish;
    return button;
};
const master = () => document.querySelector("[data-set-order-check-all]");
/** Presses the box in the header, which checks every series the filter shows or unchecks them. */
const checkAll = (checked = true) => {
    master().checked = checked;
    actions["set-episode-order.check-all"](master());
};
/** Checks or unchecks the box of one series. @param {number} id @param {boolean} checked */
const check = (id, checked = true) => {
    const box = document.querySelector(`[data-set-order-series='${id}'] input[data-set-order-check]`);
    box.checked = checked;
    actions["set-episode-order.checked"](box);
};
const rowRequests = () => asked.filter((url) => url.startsWith("/partials/set-episode-order/rows"));
const seriesOf = (url) => new URLSearchParams(url.split("?")[1]).get("series");
const hidden = () => [...document.querySelectorAll("[data-set-order-series]")].map((part) => part.hidden);

beforeEach(async () => {
    vi.resetModules();
    asked = [];
    posted = [];
    answers = {};
    kept = {};
    changed = [];
    refused = [];
    views = {};
    requestJson.mockReset().mockImplementation((url, {json}) => {
        posted.push({url, json});
        if (url === "/ui/set-episode-order/check") {
            return Promise.resolve({ok: true, data: {data: {forgotten: json.titles.filter((id) => changed.includes(id))}}});
        }
        if (url === "/ui/set-episode-order/forget") {
            json.titles.forEach((id) => delete kept[id]);
            return Promise.resolve({ok: true, data: {data: {}}});
        }
        if (url.endsWith("/new-orders")) {
            return Promise.resolve({ok: true, data: {data: {job_id: 12}}});
        }
        return Promise.resolve({ok: true, data: {data: {job_id: 7}}});
    });
    followJob.mockReset();
    Object.values(toast).forEach((fn) => fn.mockReset());
    globalThis.fetch = vi.fn((url) => {
        asked.push(url);
        const query = new URLSearchParams(url.split("?")[1]);
        if (url.startsWith("/partials/set-episode-order/pager")) {
            return Promise.resolve({ok: true, text: () => Promise.resolve(`<nav data-page="${query.get("page")}" data-total="${query.get("total")}"></nav>`)});
        }
        const keptOnly = query.get("kept") === "1";
        const pairs = String(query.get("series")).split(",").map((pair) => pair.split("="));
        if (pairs.some(([id]) => refused.includes(id))) {
            return Promise.resolve({ok: false, text: () => Promise.resolve("")});
        }
        const html = pairs.map(([id, wish]) => {
            const body = keptOnly ? kept[id] : answers[id];
            return body === undefined ? "" : `<tbody data-set-order-series="${id}" data-set-order-wish="${wish}">${body}</tbody>`;
        }).join("");
        return Promise.resolve({ok: true, text: () => Promise.resolve(html)});
    });
    window.htmx = {ajax: vi.fn((method, url, options) => {
        asked.push(url);
        const id = url.match(/title\/(\d+)/)?.[1];
        const target = typeof options.target === "string" ? document.querySelector(options.target) : options.target;
        const body = url.includes("row=0") && id in views ? view(String(new URLSearchParams(url.split("?")[1]).get("wish"))) : kept[id] ?? answers[id];
        if (id && body !== undefined) {
            target.innerHTML = body;
            // htmx builds the comboboxes a swap brings at afterSwap.
            combobox.initComboboxAuto();
        }
        return Promise.resolve();
    })};
    combobox = await import("app/combobox");
    await import("../../web/assets/js/app/set-episode-order.js");
});

describe("set-episode-order", () => {
    it("reads the series a few at a time and counts what can be set", async () => {
        const root = several([1, 2, 3], {batch: 2});
        answers = {1: row("order:tvdbDvd", {notRight: 2}), 2: row("", {blocked: true}), 3: row("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(rowRequests().map(seriesOf)).toEqual(["1=best,2=best,3=best", "1=best,2=best", "3=best"]);
        expect(new URLSearchParams(rowRequests()[0].split("?")[1]).get("kept")).toBe("1");
        expect([commit().textContent, commit().disabled]).toEqual(["Set Order", true]);
        checkAll();
        expect(commit().textContent).toBe("Set Order for 2 Series");
        expect([...document.querySelectorAll(".segmented-control__count")].map((el) => el.textContent)).toEqual(["3", "1", "1", "0"]);
        expect(document.querySelector("[data-set-order-progress]").textContent).toBe("");
    });

    it("draws what was kept at once, asks Plex once whether it changed, and reads again only what changed", async () => {
        const root = several([1, 2, 3]);
        kept = {1: row("order:a", {isKept: true}), 2: row("order:b", {isKept: true})};
        answers = {1: row("order:a"), 2: row("order:c"), 3: row("order:d")};
        changed = ["2"];
        actions["set-episode-order.opened"](root);
        await settle();
        expect(posted.filter(({url}) => url === "/ui/set-episode-order/check").map(({json}) => json)).toEqual([{connection: "plex-1", titles: ["1", "2"]}]);
        expect(rowRequests().map(seriesOf)).toEqual(["1=best,2=best,3=best", "2=best,3=best"]);
        expect([...document.querySelectorAll("[data-set-order-read]")].map((read) => read.dataset.setOrderOrder)).toEqual(["order:a", "order:c", "order:d"]);
    });

    it("keeps what was kept when Plex cannot say whether it changed, and says so", async () => {
        const root = several([1, 2]);
        kept = {1: row("order:a", {isKept: true}), 2: row("order:b", {isKept: true})};
        requestJson.mockImplementation(() => Promise.resolve({ok: false, message: "Plex did not answer, so the dialog shows what Tabularr read before."}));
        actions["set-episode-order.opened"](root);
        await settle();
        expect(document.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:a");
        expect(rowRequests()).toHaveLength(1);
        expect(document.querySelector("[data-set-order-status]").textContent).toContain("shows what Tabularr read before");
    });

    it("sends what was read, what was kept of a page not shown, and the order asked for where nothing was read", async () => {
        const root = several([1, 2, 3], {pageSize: 1, summaries: {2: summary("order:kept")}});
        answers = {1: row("order:tvdbDvd")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(hidden()).toEqual([false, true, true]);
        expect(rowRequests().map(seriesOf)).toEqual(["1=best", "1=best"]);
        checkAll();
        actions["set-episode-order.start"](commit());
        await flush();
        expect(posted.at(-1)).toEqual({url: "/ui/set-episode-order", json: {connection: "plex-1", series: ["1=order:tvdbDvd", "2=order:kept", "3=best"], save_first: true, put_back: true, preserve: ["1", "2", "3"], dry_run: false}});
        expect(toast.info).toHaveBeenCalledWith("Set Episode Order in Media Servers is queued.");
    });

    it("keeps the card's Set in Plex pressed and busy while its run goes on, through a redraw of the card, says where the series is listed once it ends, and draws its card again in place", async () => {
        const card = () => `<div id="review-matches"><div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=orders&amp;group=switch"></div><article data-match-title="1">`
            + `<button type="button" class="btn btn--sm" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="">Set in Plex…</button>`
            + `<button type="button" class="btn btn--sm" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="best">Set in Plex…</button></article></div>`;
        const buttons = () => [...document.querySelectorAll("#review-matches .btn")].map((button) => [button.disabled, button.getAttribute("aria-busy"), button.getAttribute("aria-pressed"), button.querySelector(".spinner") !== null]);
        actions["set-episode-order.open-dialog"](opener("1", ""));
        const root = several([1]);
        document.body.insertAdjacentHTML("beforeend", card());
        answers = {1: row("order:tvdbDvd")};
        actions["set-episode-order.opened"](root);
        await settle();
        checkAll();
        actions["set-episode-order.start"](commit());
        await settle();

        expect(buttons()).toEqual([[true, "true", "true", true], [true, "true", "false", true]]);
        document.getElementById("review-matches").outerHTML = card();
        document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
        expect(buttons()).toEqual([[true, "true", "true", true], [true, "true", "false", true]]);

        requestJson.mockImplementation((url) => Promise.resolve(url.startsWith("/ui/episode-orders/listed")
            ? {ok: true, data: {data: {sentence: "It is listed under Matched and Set in Plex now."}}}
            : {ok: true, data: {data: {}}}));
        const redraws = vi.fn();
        document.body.addEventListener("episode-order-cards-redraw", redraws);
        followJob.mock.calls[0][1]({status: "completed", message: "The order of 1 series is set."});
        await settle();

        expect(buttons()).toEqual([[false, null, null, false], [false, null, null, false]]);
        expect(requestJson).toHaveBeenCalledWith("/ui/episode-orders/listed?titles=1", {method: "GET"});
        expect(toast.success).toHaveBeenCalledWith("The order of 1 series is set. It is listed under Matched and Set in Plex now.");
        expect(redraws).toHaveBeenCalledTimes(1);
        expect(redraws.mock.calls[0][0].detail).toEqual({titleIds: ["1"]}, "The cards of the series the run set are drawn again in their places.");
    });

    /**
     * 467-REVIEW: each media server's cell on a card with wrong files opens that server's Set
     * Episode Order, so a run on one server put its spinner into every other server's cell of the
     * series too, as if those servers were being set.
     */
    it("marks only the buttons of the server its run sets, and those that name no server", async () => {
        const card = `<div id="review-matches"><article data-match-title="1">`
            + `<button type="button" class="btn" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="now" data-set-order-connection="plex-1">1 wrong</button>`
            + `<button type="button" class="btn" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="now" data-set-order-connection="jellyfin-5">20 wrong</button>`
            + `<button type="button" class="btn" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="">Set Episode Order…</button></article></div>`;
        actions["set-episode-order.open-dialog"](opener("1", ""));
        const root = several([1]);
        document.body.insertAdjacentHTML("beforeend", card);
        answers = {1: row("order:tvdbDvd")};
        actions["set-episode-order.opened"](root);
        await settle();
        checkAll();
        actions["set-episode-order.start"](commit());
        await settle();

        expect([...document.querySelectorAll("#review-matches .btn")].map((button) => [button.textContent?.trim(), button.getAttribute("aria-busy"), button.querySelector(".spinner") !== null]))
            .toEqual([["1 wrong", "true", true], ["20 wrong", null, false], ["Set Episode Order…", "true", true]]);
    });

    it("makes the card's Set in Plex ready again when its run fails or is canceled", async () => {
        for (const [status, said] of [["failed", toast.error], ["canceled", toast.info]]) {
            actions["set-episode-order.open-dialog"](opener("1", ""));
            const root = several([1]);
            document.body.insertAdjacentHTML("beforeend", `<button type="button" class="btn" data-action="set-episode-order.open-dialog" data-set-order-titles="1" data-set-order-wish="">Set in Plex…</button>`);
            answers = {1: row("order:tvdbDvd")};
            actions["set-episode-order.opened"](root);
            await until(() => document.querySelector("[data-set-order-series='1'] [data-set-order-read]") !== null);
            checkAll();
            const followed = followJob.mock.calls.length;
            actions["set-episode-order.start"](commit());
            const button = /** @type {HTMLButtonElement} */ (document.querySelector("body > .btn"));
            await until(() => followJob.mock.calls.length > followed && button.disabled);

            followJob.mock.calls.at(-1)[1]({status, message: ""});
            await until(() => !button.disabled);

            expect([button.disabled, button.hasAttribute("aria-pressed"), status]).toEqual([false, false, status]);
            expect(said).toHaveBeenCalled();
        }
    });

    it("reads only the shown page, and reads another page when a person moves to it", async () => {
        const root = several([1, 2, 3, 4, 5], {pageSize: 2});
        answers = {1: row("order:a"), 2: row("order:b"), 3: row("order:c"), 4: row("order:d"), 5: row("order:e")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(rowRequests().map(seriesOf)).toEqual(["1=best,2=best", "1=best,2=best"]);
        expect(asked.filter((url) => url.startsWith("/partials/set-episode-order/pager"))).toEqual([]);
        const button = document.createElement("button");
        button.dataset.setOrderPage = "2";
        actions["set-episode-order.page"](button);
        await settle();
        expect(hidden()).toEqual([true, true, false, false, true]);
        expect(rowRequests().slice(2).map(seriesOf)).toEqual(["3=best,4=best", "3=best,4=best"]);
        expect(asked).toContain("/partials/set-episode-order/pager?page=2&total=5");
        expect(document.querySelector("[data-set-order-pager] nav").dataset.page).toBe("2");
    });

    it("keeps a box a person checked on one page when the series is drawn on another", async () => {
        const root = several([1, 2], {pageSize: 1});
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        check(1);
        const button = document.createElement("button");
        button.dataset.setOrderPage = "2";
        actions["set-episode-order.page"](button);
        await settle();
        expect(document.querySelector("[data-set-order-series='2'] [data-set-order-read]")).not.toBeNull();
        expect(document.querySelector("[data-set-order-series='1'] input").checked).toBe(true);
        expect(document.querySelector("[data-set-order-series='2'] input").checked).toBe(false);
        expect(commit().textContent).toBe("Set Order for 1 Series");
    });

    it("opens with every series unchecked and Set Order off until one is checked", async () => {
        const root = several([1, 2]);
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect([...document.querySelectorAll("input[data-set-order-check]")].map((box) => box.checked)).toEqual([false, false]);
        expect([commit().textContent, commit().disabled, document.querySelector("[data-set-order-dry-run]").disabled]).toEqual(["Set Order", true, true]);
        expect([master().checked, master().indeterminate]).toEqual([false, false]);
        check(2);
        expect([commit().textContent, commit().disabled]).toEqual(["Set Order for 1 Series", false]);
    });

    it("checks every series the filter shows on every page from the box in the header, and never one that cannot be set", async () => {
        const root = several([1, 2, 3, 4, 5], {pageSize: 2, summaries: {3: summary("order:c", {notRight: 1}), 4: summary("", {notRight: 1, blocked: true})}});
        answers = {1: row("order:a", {notRight: 1}), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        actions["set-episode-order.filter"](document.querySelector("[data-set-order-filter='not-right']"));
        await settle();
        checkAll();
        const checked = () => [...document.querySelectorAll("[data-set-order-series]")].filter((part) => "setOrderChecked" in part.dataset).map((part) => part.dataset.setOrderSeries);
        expect(checked()).toEqual(["1", "3"]);
        expect(document.querySelector("[data-set-order-series='4'] input").checked).toBe(false);
        expect([master().checked, master().indeterminate, master().getAttribute("aria-checked")]).toEqual([true, false, "true"]);
        expect(commit().textContent).toBe("Set Order for 2 Series");

        // The whole list shows the mixed state while only some of its series are checked.
        actions["set-episode-order.filter"](document.querySelector("[data-set-order-filter='']"));
        await settle();
        expect([master().checked, master().indeterminate, master().getAttribute("aria-checked")]).toEqual([false, true, "mixed"]);
        checkAll();
        expect(checked()).toEqual(["1", "2", "3", "5"]);
        checkAll(false);
        expect(checked()).toEqual([]);
        expect(commit().disabled).toBe(true);
    });

    it("turns the box in the header off when no series the filter shows can be set", async () => {
        const root = several([1, 2], {summaries: {2: summary("", {blocked: true})}});
        answers = {1: row("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        actions["set-episode-order.filter"](document.querySelector("[data-set-order-filter='blocked']"));
        await settle();
        expect(master().disabled).toBe(true);
    });

    it("counts the series not read yet, and shows them when that filter is pressed", async () => {
        const root = several([1, 2, 3], {pageSize: 1, summaries: {2: summary("order:b", {notRight: 1})}});
        answers = {1: row("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect([...document.querySelectorAll(".segmented-control__count")].map((el) => el.textContent)).toEqual(["3", "1", "0", "1"]);
        answers = {};
        actions["set-episode-order.filter"](document.querySelector("[data-set-order-filter='unread']"));
        await settle();
        expect(hidden()).toEqual([true, true, false]);
    });

    it("reads the shown page again from Plex, forgetting what was kept", async () => {
        const root = several([1, 2]);
        kept = {1: row("order:a", {isKept: true}), 2: row("order:b", {isKept: true})};
        actions["set-episode-order.opened"](root);
        await settle();
        answers = {1: row("order:x"), 2: row("order:y")};
        actions["set-episode-order.read-again"]();
        await settle();
        expect(posted.find(({url}) => url === "/ui/set-episode-order/forget").json).toEqual({connection: "plex-1", titles: ["1", "2"]});
        expect([...document.querySelectorAll("[data-set-order-read]")].map((read) => read.dataset.setOrderOrder)).toEqual(["order:x", "order:y"]);
    });

    it("adds a second line to the waiting line of one series once its read takes a few seconds", async () => {
        vi.useFakeTimers();
        try {
            const {serverWords, STILL_READING_AFTER_MS} = await import("../../web/assets/js/app/set-episode-order.js");
            const STILL_READING = serverWords("Plex").stillReading;
            const root = one(9);
            /** @type {(value?: unknown) => void} */
            let answer = () => {};
            window.htmx.ajax = vi.fn(() => new Promise((resolve) => {
                answer = resolve;
            }));
            actions["set-episode-order.opened"](root);
            await vi.advanceTimersByTimeAsync(STILL_READING_AFTER_MS - 1);
            expect(document.querySelector(".so-still-reading")).toBeNull();
            await vi.advanceTimersByTimeAsync(1);
            expect(document.querySelector("[data-set-order-waiting] .so-still-reading").textContent).toBe(STILL_READING);
            expect(STILL_READING).toBe("Tabularr is still reading the series from Plex. A series with many episodes takes longer to read.");
            document.querySelector("[data-set-order-series='9']").innerHTML = block("order:a");
            answer();
            await vi.advanceTimersByTimeAsync(STILL_READING_AFTER_MS);
            expect(document.querySelector(".so-still-reading")).toBeNull();
        } finally {
            vi.useRealTimers();
        }
    });

    it("keeps the waiting line of a row in the list to one line however long the read takes", async () => {
        vi.useFakeTimers();
        try {
            const root = several([1, 2]);
            globalThis.fetch = vi.fn((url) => url.includes("kept=1") ? Promise.resolve({ok: true, text: () => Promise.resolve("")}) : new Promise(() => {}));
            actions["set-episode-order.opened"](root);
            await vi.advanceTimersByTimeAsync(20_000);
            expect(document.querySelectorAll("[data-set-order-waiting] .spinner")).toHaveLength(2);
            expect(document.querySelector(".so-still-reading")).toBeNull();
        } finally {
            vi.useRealTimers();
        }
    });

    it("reads one series again from its own button", async () => {
        const root = one(9);
        kept = {9: block("order:a", {isKept: true})};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(posted.filter(({url}) => url === "/ui/set-episode-order/check")).toHaveLength(1);
        answers = {9: block("order:b")};
        actions["set-episode-order.read-one"](document.querySelector("[data-set-order-one]"));
        await settle();
        expect(posted.find(({url}) => url === "/ui/set-episode-order/forget").json).toEqual({connection: "plex-1", titles: ["9"]});
        expect(document.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:b");
    });

    it("shows that Read Again was pressed until the series is read", async () => {
        const root = one(9);
        answers = {9: `<div data-set-order-read data-set-order-order="order:a" data-set-order-preserve><span class="so-read"><span class="data-table__muted">Read from Plex just now</span><button data-set-order-again><i class="fa-solid fa-rotate"></i> Read Again from Plex</button></span></div>`};
        actions["set-episode-order.opened"](root);
        await settle();
        /** @type {(value?: unknown) => void} */
        let answer = () => {};
        const ajax = window.htmx.ajax;
        window.htmx.ajax = vi.fn((...args) => new Promise((resolve) => {
            answer = () => resolve(ajax(...args));
        }));
        answers = {9: block("order:b")};
        const button = document.querySelector("[data-set-order-again]");
        actions["set-episode-order.read-one"](button);
        await settle();
        const part = document.querySelector("[data-set-order-series]");
        expect(button.disabled).toBe(true);
        expect(button.querySelector("i").classList.contains("fa-spin")).toBe(true);
        expect(part.querySelector(".data-table__muted").textContent).toBe("Reading from Plex…");
        expect(part.getAttribute("aria-busy")).toBe("true");
        expect(part.querySelector(".so-loading").textContent).toBe("Reading the series from Plex again…");
        answer();
        await settle();
        expect(part.hasAttribute("aria-busy")).toBe(false);
        expect(part.querySelector(".so-loading")).toBeNull();
        expect(document.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:b");
    });

    it("says what the job said, as a warning, when Plex did not take the refresh", async () => {
        const root = one(9);
        answers = {9: block("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        actions["set-episode-order.new-orders"](document.createElement("button"));
        await settle();
        followJob.mock.calls.at(-1)[1]({status: "completed_with_errors", message: "Plex did not take the request to refresh the series. Plex did not answer."});
        await settle();
        const status = document.querySelector("[data-set-order-status]");
        expect(status.textContent).toContain("Plex did not take the request to refresh the series. Plex did not answer.");
        expect(posted.filter(({url}) => url.endsWith("/new-orders")).map(({json}) => json)).toEqual([{connection: "plex-1", titles: ["9"]}]);
    });

    it("looks for new orders of the checked series in a job, shows its progress, then reads them again", async () => {
        const root = several([1, 2, 3], {pageSize: 2});
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        check(1);
        check(2);
        const before = rowRequests().length;
        actions["set-episode-order.new-orders"](document.createElement("button"));
        await settle();
        expect(posted.filter(({url}) => url.endsWith("/new-orders")).map(({url, json}) => [url, json])).toEqual([["/ui/set-episode-order/new-orders", {connection: "plex-1", titles: ["1", "2"]}]]);
        expect(followJob.mock.calls.at(-1)[0]).toBe("12");
        const status = document.querySelector("[data-set-order-status]");
        expect(status.textContent).toContain("Looking for new orders of 2 series…");
        followJob.mock.calls.at(-1)[2]("Looking for new orders of 2 of 2 series…");
        expect(status.textContent).toContain("Looking for new orders of 2 of 2 series…");
        expect(rowRequests().length).toBe(before);
        // The series drawn again push the closing line down, so it is brought back into view once they are read.
        const shown = [];
        status.scrollIntoView = () => shown.push(rowRequests().length - before);
        followJob.mock.calls.at(-1)[1]({status: "completed", message: "Tabularr fetched the orders of 2 series from TMDB again. Tabularr asked Plex to refresh 2 series."});
        await settle();
        expect(rowRequests().slice(before).map(seriesOf)).toEqual(["1=best,2=best", "1=best,2=best"]);
        expect(shown.at(-1)).toBe(2);
        expect(status.textContent).toContain("Tabularr asked Plex to refresh 2 series.");
        expect(status.textContent).toContain("Tabularr fetched the orders of 2 series from TMDB again.");
    });

    it("leaves out an unchecked series and a blocked one", async () => {
        const root = several([1, 2, 3]);
        answers = {1: row("order:a"), 2: row("order:b"), 3: row("", {blocked: true})};
        actions["set-episode-order.opened"](root);
        await settle();
        checkAll();
        check(2, false);
        expect(commit().textContent).toBe("Set Order for 1 Series");
        actions["set-episode-order.start"](commit());
        await flush();
        expect(posted.at(-1).json.series).toEqual(["1=order:a"]);
    });

    it("draws the dialog again for another order of every series, keeping what was checked", async () => {
        const root = several([1, 2]);
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        check(2);
        const all = document.querySelector("[data-set-order-all]");
        actions["set-episode-order.wish"](choose(all, "library"));
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({values: {mode: "set", titles: "1,2", group: "", wish: "library", connection: "plex-1", checked: "2"}}));
    });

    it("opens the dialog again on the media server picked in its list, with the focus back on that list", async () => {
        const root = several([1, 2]);
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        root.insertAdjacentHTML("afterbegin", list("set-episode-order.connection", "plex-1", [["plex-1", "Plex"], ["jf-1", "Jellyfin"]], ' id="set-episode-order-connection"'));
        actions["set-episode-order.connection"](choose(document.getElementById("set-episode-order-connection"), "jf-1"));
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({values: expect.objectContaining({connection: "jf-1"})}));

        // The dialog drawn again on that server mounts, and the focus goes back to the list.
        /** @type {HTMLElement} */ (document.activeElement).blur?.();
        actions["set-episode-order.opened"](root);
        await new Promise((resolve) => requestAnimationFrame(resolve));
        expect(document.activeElement?.id).toBe("set-episode-order-connection-input");
    });

    it("reads one series by itself, with the series as the request's source", async () => {
        const root = one(9);
        answers = {9: block("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        const calls = window.htmx.ajax.mock.calls;
        expect(calls).toHaveLength(1);
        expect(calls[0][1]).toBe("/partials/title/9/set-episode-order?connection=plex-1&mode=set&wish=best&row=0");
        expect(calls[0][2].source).toBe(calls[0][2].target);
        expect(commit().disabled).toBe(false);
    });

    it("asks again when the order of one series was changed while it was being read", async () => {
        const root = one(9);
        /** @type {Array<() => void>} */
        const arrive = [];
        window.htmx.ajax = vi.fn((method, url, options) => new Promise((resolve) => {
            asked.push(url);
            const wish = new URLSearchParams(url.split("?")[1]).get("wish");
            arrive.push(() => {
                options.target.innerHTML = block(wish === "best" ? "order:best" : "order:other");
                resolve();
            });
        }));
        actions["set-episode-order.opened"](root);
        document.querySelector("[data-set-order-series]").insertAdjacentHTML("beforeend", list("set-episode-order.series-wish", "library", [["library", "Library"]]));
        actions["set-episode-order.series-wish"](choose(document.querySelector("[data-set-order-series] > [data-combo]"), "library"));
        arrive.shift()();
        await settle();
        arrive.shift()();
        await settle();
        expect(window.htmx.ajax.mock.calls.map(([, url]) => new URLSearchParams(url.split("?")[1]).get("wish"))).toEqual(["best", "library"]);
        expect(document.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:other");
    });

    /** F331 item 6: the busy spinner turns beside the line that says the series is being read, and goes when the read gets no answer. */
    it("turns the busy spinner beside the line that says the series is being read", async () => {
        const root = one(9);
        /** @type {Array<() => void>} */
        const arrive = [];
        window.htmx.ajax = vi.fn(() => new Promise((resolve) => arrive.push(resolve)));
        actions["set-episode-order.opened"](root);
        await settle();
        const waiting = document.querySelector("[data-set-order-waiting]");
        expect(waiting.querySelector(".spinner")).not.toBeNull();
        expect(waiting.textContent).toBe("Reading the series from Plex…");
        arrive.shift()();
        await settle();
        expect(waiting.querySelector(".spinner")).toBeNull();
        expect(waiting.textContent).toBe("Tabularr could not read this series.");
    });

    /** F331 item 6: while another order of a series is read, the table it replaces stays under a cover with the spinner, until the new one arrives. */
    it("covers the series with the spinner while another order of it is read", async () => {
        const root = one(9);
        answers = {9: block("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        /** @type {Array<() => void>} */
        const arrive = [];
        window.htmx.ajax = vi.fn((method, url, options) => new Promise((resolve) => arrive.push(() => {
            options.target.innerHTML = block("order:b");
            resolve();
        })));
        const part = document.querySelector("[data-set-order-series]");
        part.querySelector("[data-set-order-read]").insertAdjacentHTML("beforeend", list("set-episode-order.series-wish", "order:b", [["order:b", "B"]]));
        actions["set-episode-order.series-wish"](choose(part.querySelector("[data-set-order-read] > [data-combo]"), "order:b"));
        expect(part.getAttribute("aria-busy")).toBe("true");
        const cover = part.querySelector(".so-loading");
        expect(cover?.querySelector(".spinner")).not.toBeNull();
        expect(cover?.getAttribute("role")).toBe("status");
        expect(cover?.textContent).toBe("Reading the new order from Plex…");
        expect(cover?.querySelector(".so-loading__note .spinner")).not.toBeNull();
        arrive.shift()();
        await settle();
        expect(part.hasAttribute("aria-busy")).toBe(false);
        expect(part.querySelector(".so-loading")).toBeNull();
        expect(part.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:b");
    });

    /** F331 item 6: another order for every series covers the list while the dialog is drawn again. */
    it("covers the list with the spinner while the dialog is drawn again in another order", async () => {
        const root = several([1, 2]);
        root.querySelector("table").outerHTML = `<div data-set-order-table>${root.querySelector("table").outerHTML}</div>`;
        answers = {1: row("order:a"), 2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        window.htmx.ajax = vi.fn(() => new Promise(() => {}));
        const all = document.querySelector("[data-set-order-all]");
        actions["set-episode-order.wish"](choose(all, "library"));
        const table = document.querySelector("[data-set-order-table]");
        expect(table.getAttribute("aria-busy")).toBe("true");
        expect(table.querySelector(".so-loading .spinner")).not.toBeNull();
    });

    /** EPISODE-ORDER-MODAL-REVIEW 3: a series in two libraries counts the episodes of the library its toolbar shows. */
    it("counts the episodes of the library the toolbar shows in each filter", () => {
        const root = one(9);
        root.querySelector("[data-set-order-series]").innerHTML = `<div data-set-order-read>
            <button data-action="set-episode-order.library" data-set-order-library="900" aria-pressed="true" class="segmented-control__item">Series</button>
            <button data-action="set-episode-order.library" data-set-order-library="901" aria-pressed="false" class="segmented-control__item">TV Shows 4K</button>
            <button data-action="set-episode-order.episodes" data-set-order-filter="" aria-pressed="true" class="segmented-control__item">All <span class="segmented-control__count" data-set-order-counts='{"900":23,"901":2}'>23</span></button>
            <button data-action="set-episode-order.episodes" data-set-order-filter="change" aria-pressed="false" class="segmented-control__item">Changes <span class="segmented-control__count" data-set-order-counts='{"900":1200,"901":0}'>1,200</span></button>
            <div data-set-order-of="900"></div><div data-set-order-of="901" hidden></div></div>`;
        const counts = () => [...document.querySelectorAll("[data-set-order-counts]")].map((count) => count.textContent);

        actions["set-episode-order.library"](document.querySelector("[data-set-order-library='901']"));
        expect(counts()).toEqual(["2", "0"]);
        expect(document.querySelector("[data-set-order-of='901']").hidden).toBe(false);

        actions["set-episode-order.library"](document.querySelector("[data-set-order-library='900']"));
        expect(counts()).toEqual(["23", "1,200"]);
    });

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG item 1: an Episode Matching card's line opens the dialog on
     * the order the server shows now, with every episode listed and the first file the server shows
     * wrong scrolled into view, a filter that narrows the list to those files and back, and a button
     * that chooses the order that fixes them.
     */
    describe("on the order a server shows now", () => {
        const now = (order = "order:a") => `<div class="so-stack so-one" data-set-order-read data-set-order-order="${order}" data-set-order-blocked data-set-order-now>
            <button data-action="set-episode-order.choose-order" data-set-order-choose="order:b">Set in Plex…</button>
            ${list("set-episode-order.series-wish", "order:a", [["order:a", "A"], ["order:b", "B"]], ' class="so-new"')}
            <button data-action="set-episode-order.episodes" data-set-order-filter="" aria-pressed="true" class="segmented-control__item">All</button>
            <button data-action="set-episode-order.episodes" data-set-order-filter="shown" aria-pressed="false" class="segmented-control__item">Shown as Wrong</button>
            <table><tbody>
            <tr data-set-order-change="0" data-set-order-shown="0"><td>S01E01</td></tr>
            <tr class="is-warning" data-set-order-change="0" data-set-order-shown="1"><td>S01E02</td></tr>
            <tr class="is-warning" data-set-order-change="0" data-set-order-shown="1"><td>S02E05</td></tr>
            </tbody></table></div>`;

        it("opens from a card's line on the order the server shows now and scrolls the first file shown wrong into view", async () => {
            const scrolled = [];
            window.HTMLElement.prototype.scrollIntoView = function () {
                scrolled.push(this);
            };
            const button = opener("9", "now");
            button.dataset.setOrderMode = "set";
            button.dataset.setOrderConnection = "plex_main";
            actions["set-episode-order.open-dialog"](button);
            expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({values: {mode: "set", titles: "9", group: "", wish: "now", connection: "plex_main"}}));

            const root = one(9, {wish: "now"});
            answers = {9: now()};
            actions["set-episode-order.opened"](root);
            await settle();
            expect(window.htmx.ajax.mock.calls.at(-1)[1]).toContain("wish=now");
            const rows = [...document.querySelectorAll("tr[data-set-order-shown]")];
            expect(scrolled.filter((element) => element.tagName === "TR")).toEqual([rows[1]]);
            expect(rows.every((one) => !one.hidden)).toBe(true);
            delete window.HTMLElement.prototype.scrollIntoView;
        });

        it("narrows the list to the files the server shows wrong and back to every episode", async () => {
            const root = one(9, {wish: "now"});
            answers = {9: now()};
            actions["set-episode-order.opened"](root);
            await settle();
            const shownHidden = () => [...document.querySelectorAll("tr[data-set-order-shown]")].map((one) => one.hidden);

            actions["set-episode-order.episodes"](document.querySelector("[data-set-order-filter='shown']"));
            expect(shownHidden()).toEqual([true, false, false]);
            actions["set-episode-order.episodes"](document.querySelector("[data-set-order-filter='']"));
            expect(shownHidden()).toEqual([false, false, false]);
        });

        it("chooses the order that fixes the files as the New Order menu would", async () => {
            const root = one(9, {wish: "now"});
            answers = {9: now()};
            actions["set-episode-order.opened"](root);
            await settle();
            answers = {9: block("order:b")};

            const newOrder = document.querySelector(".so-new");
            actions["set-episode-order.choose-order"](document.querySelector("[data-set-order-choose]"));
            expect(combobox.getComboboxFromElement(newOrder)?.getValue(), "The New Order list shows the order chosen.").toBe("order:b");
            await settle();
            expect(window.htmx.ajax.mock.calls.at(-1)[1]).toBe("/partials/title/9/set-episode-order?connection=plex-1&mode=set&wish=order%3Ab&row=0");
            expect(document.querySelector("[data-set-order-read]").dataset.setOrderOrder).toBe("order:b");
            expect(commit().disabled).toBe(false);
        });
    });

    it("stays off without the connection's permission", async () => {
        const root = several([1]);
        root.removeAttribute("data-set-order-allowed");
        answers = {1: row("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        checkAll();
        expect(commit().disabled).toBe(true);
        expect(document.querySelector("[data-set-order-dry-run]").disabled).toBe(false);
    });

    describe("the box that preserves watch history", () => {
        const box = () => document.querySelector("[data-set-order-preserve-box]");
        const untouched = () => document.querySelector("[data-set-order-untouched]");

        it("offers the box while a series is not read yet", () => {
            const root = several([1]);
            fetch.mockImplementation(() => new Promise(() => {}));
            actions["set-episode-order.opened"](root);
            checkAll();
            expect([box().hidden, untouched().hidden]).toEqual([false, true]);
        });

        it("says watch history stays when no series can have its marks moved, and saves nothing", async () => {
            const root = several([1, 2]);
            answers = {1: row("order:a", {preserve: false}), 2: row("order:b", {preserve: false})};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            expect([box().hidden, untouched().hidden]).toEqual([true, false]);
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json).toMatchObject({save_first: false, put_back: false, preserve: []});
        });

        it("saves only the series that need it, a series not read yet among them", async () => {
            const root = several([1, 2, 3], {pageSize: 2});
            answers = {1: row("order:a", {preserve: false}), 2: row("order:b")};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            expect([box().hidden, untouched().hidden]).toEqual([false, true]);
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json).toMatchObject({series: ["1=order:a", "2=order:b", "3=best"], save_first: true, put_back: true, preserve: ["2", "3"]});
        });

        it("goes when the only series that needs it is unchecked", async () => {
            const root = several([1, 2]);
            answers = {1: row("order:a", {preserve: false}), 2: row("order:b")};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            expect(box().hidden).toBe(false);
            check(2, false);
            expect([box().hidden, untouched().hidden]).toEqual([true, false]);
        });

        it("saves without putting back where the connection may not write watch history, and nothing once unchecked", async () => {
            const root = several([1], {writes: false});
            answers = {1: row("order:a")};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json).toMatchObject({save_first: true, put_back: false, preserve: ["1"]});
            document.getElementById("set-episode-order-preserve").checked = false;
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json).toMatchObject({save_first: false, put_back: false, preserve: []});
        });
    });

    it("keeps the dialog open for a dry run and says its result", async () => {
        const root = several([1]);
        answers = {1: row("order:a")};
        actions["set-episode-order.opened"](root);
        await settle();
        checkAll();
        actions["set-episode-order.dry-run"](document.querySelector("[data-set-order-dry-run]"));
        await flush();
        expect(posted.at(-1).json.dry_run).toBe(true);
        followJob.mock.calls[0][1]({status: "completed", message: "The order of 1 series would be set."});
        expect(document.querySelector("[data-set-order-status]").textContent).toContain("would be set");
    });

    it("opens a dialog for the series named", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        openEpisodeOrder({titles: [4, 5], mode: "pin"});
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({values: {mode: "pin", titles: "4,5", group: "", wish: "", connection: ""}}));
    });

    // K2: Set in Jellyfin on a card names its connection, so the dialog opens on that server.
    it("opens the dialog on the connection a card's Set button names", () => {
        const button = opener("3", "library");
        button.dataset.setOrderConnection = "jellyfin_den";
        actions["set-episode-order.open-dialog"](button);
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({values: {mode: "set", titles: "3", group: "", wish: "library", connection: "jellyfin_den"}}));
    });

    /**
     * OWNER-COMPARE-THEN-SET: Compare Episodes opens the dialog on one order with the files that
     * change shown once the series is read, the sentence that says why it opened, and a Back that
     * returns to Compare Episodes on the same order.
     */
    it("opens from Compare Episodes with the changes shown, the reason, and a way back", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        void openEpisodeOrder({titles: [9], wish: "order:a", connection: "plex-1", filter: "change", note: "Setting <span class=\"order-name\">A</span> can move watch marks.", back: "/partials/title/9/episode-compare?service=tmdb&order=aired"});
        const root = one(9, {wish: "order:a"});
        root.insertAdjacentHTML("afterbegin", `<div class="callout" data-set-order-why hidden><svg></svg><span></span></div>`);
        root.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-action="set-episode-order.to-compare" data-set-order-to-compare hidden>Back</button>`);
        answers = {9: `<div data-set-order-read data-set-order-order="order:a"><button class="segmented-control__item" data-action="set-episode-order.episodes" data-set-order-filter="" aria-pressed="true"></button><button class="segmented-control__item" data-action="set-episode-order.episodes" data-set-order-filter="change" aria-pressed="false"></button><table><tr data-set-order-change="1"></tr><tr data-set-order-change="0"></tr></table></div>`};

        actions["set-episode-order.opened"](root);
        await settle();

        const why = root.querySelector("[data-set-order-why]");
        expect([why.hidden, why.lastElementChild.textContent]).toEqual([false, "Setting A can move watch marks."]);
        // OWNER-ORDER-NAMES-WEIGHT: the order's name in the note is its own element.
        expect(why.querySelector(".order-name")?.textContent).toBe("A");
        expect(root.querySelector("[data-set-order-filter='change']").getAttribute("aria-pressed")).toBe("true");
        expect([...root.querySelectorAll("tr[data-set-order-change]")].map((row) => row.hidden)).toEqual([false, true]);
        const back = root.querySelector("[data-set-order-to-compare]");
        expect(back.hidden).toBe(false);

        actions["set-episode-order.to-compare"](back);
        expect(window.htmx.ajax).toHaveBeenLastCalledWith("GET", "/partials/title/9/episode-compare?service=tmdb&order=aired", {target: "#task-log-modal-anchor", swap: "innerHTML"});
    });

    /**
     * ORDER-STAND-IN-AND-PICTURES 5 COMPARE-OPENERS: a Compare Episodes stacked over the Task
     * Monitor opens the dialog in its own layer, and Back draws Compare Episodes there again, so
     * the Task Monitor stays open under both.
     */
    it("opens in the layer of the Compare Episodes that opened it, and Back returns there", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        void openEpisodeOrder({titles: [9], wish: "order:a", connection: "plex-1", filter: "change", note: "Setting A can move watch marks.", back: "/partials/title/9/episode-compare?service=tmdb&order=aired", into: "#task-monitor-stack-anchor"});
        expect(window.htmx.ajax).toHaveBeenLastCalledWith("POST", "/partials/set-episode-order", expect.objectContaining({target: "#task-monitor-stack-anchor"}));
        const root = one(9, {wish: "order:a"});
        root.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-action="set-episode-order.to-compare" data-set-order-to-compare hidden>Back</button>`);
        answers = {};

        actions["set-episode-order.opened"](root);
        await settle();
        actions["set-episode-order.to-compare"](root.querySelector("[data-set-order-to-compare]"));

        expect(window.htmx.ajax).toHaveBeenLastCalledWith("GET", "/partials/title/9/episode-compare?service=tmdb&order=aired", {target: "#task-monitor-stack-anchor", swap: "innerHTML"});
    });

    /**
     * COMPARE-EPISODES-EVERY-SERVER-AND-ROWS 2 SET-DIALOG-CLOSES-PAST-COMPARE: the dialog Compare
     * Episodes opened closes back to Compare Episodes on the same order, by Set Order, Cancel,
     * Close, Escape, or a click beside it, with the focus on the button that opened it, or on
     * Compare Episodes itself while a run keeps that button disabled.
     */
    it("closes back to the Compare Episodes that opened it, with the focus on its button", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        const back = "/partials/title/9/episode-compare?service=tmdb&order=aired";
        const compare = (disabled) => `<div id="episode-compare-modal"><div role="dialog"><button data-action="episode-compare.set-in-server" data-set-order-connection="jf-1">Set in Jellyfin</button>`
            + `<button data-action="episode-compare.set-in-server" data-set-order-connection="plex-1" ${disabled ? "disabled aria-busy=\"true\"" : ""}>Set in Plex</button></div></div>`;
        for (const disabled of [false, true]) {
            window.htmx.ajax.mockClear();
            void openEpisodeOrder({titles: [9], wish: "order:a", connection: "plex-1", filter: "change", note: "Why.", back});
            const root = one(9, {wish: "order:a"});
            root.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-action="set-episode-order.to-compare" data-set-order-to-compare hidden>Back</button>`);
            answers = {};
            actions["set-episode-order.opened"](root);
            await settle();
            answers = {9: compare(disabled)};

            document.getElementById("set-episode-order-modal").remove();
            await settle();
            document.getElementById("task-log-modal-anchor").dispatchEvent(new Event("htmx:afterSettle", {bubbles: true}));

            expect(window.htmx.ajax).toHaveBeenLastCalledWith("GET", back, {target: "#task-log-modal-anchor", swap: "innerHTML"});
            expect(document.activeElement).toBe(disabled ? document.querySelector("#episode-compare-modal [role='dialog']") : document.querySelector("[data-set-order-connection='plex-1']"));
        }
    });

    it("draws Compare Episodes once when Back draws it, and not when another dialog takes the place", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        const back = "/partials/title/9/episode-compare?service=tmdb&order=aired";
        void openEpisodeOrder({titles: [9], wish: "order:a", connection: "plex-1", back});
        const root = one(9, {wish: "order:a"});
        root.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-action="set-episode-order.to-compare" data-set-order-to-compare hidden>Back</button>`);
        answers = {};
        actions["set-episode-order.opened"](root);
        await settle();
        window.htmx.ajax.mockClear();
        answers = {9: `<div id="episode-compare-modal"></div>`};

        actions["set-episode-order.to-compare"](root.querySelector("[data-set-order-to-compare]"));
        await settle();
        expect(window.htmx.ajax.mock.calls.filter(([method]) => method === "GET")).toHaveLength(1);

        void openEpisodeOrder({titles: [9], wish: "order:a", connection: "plex-1", back});
        const again = one(9, {wish: "order:a"});
        again.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-action="set-episode-order.to-compare" data-set-order-to-compare hidden>Back</button>`);
        answers = {};
        actions["set-episode-order.opened"](again);
        await settle();
        window.htmx.ajax.mockClear();
        document.getElementById("task-log-modal-anchor").innerHTML = `<div id="help-modal"></div>`;
        await settle();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it("closes without Compare Episodes when nothing opened it from there", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        void openEpisodeOrder({titles: [9], wish: "order:a"});
        const root = one(9, {wish: "order:a"});
        answers = {};
        actions["set-episode-order.opened"](root);
        await settle();
        window.htmx.ajax.mockClear();

        document.getElementById("set-episode-order-modal").remove();
        await settle();

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it("opens with no filter, reason, or Back when nothing else opened it", async () => {
        const {openEpisodeOrder} = await import("../../web/assets/js/app/set-episode-order.js");
        void openEpisodeOrder({titles: [9], wish: "order:a"});
        const root = one(9, {wish: "order:a"});
        root.insertAdjacentHTML("afterbegin", `<div class="callout" data-set-order-why hidden><svg></svg><span></span></div>`);
        root.querySelector(".modal-footer").insertAdjacentHTML("afterbegin", `<button data-set-order-to-compare hidden>Back</button>`);

        actions["set-episode-order.opened"](root);
        await settle();

        expect(root.querySelector("[data-set-order-why]").hidden).toBe(true);
        expect(root.querySelector("[data-set-order-to-compare]").hidden).toBe(true);
        expect(root.dataset.setOrderShowFirst).toBeUndefined();
    });

    /** Reads every series that can be read, though one request fails, and says what it could not read when it is done. */
    it("reads on past a request that got no answer and says so when it is done", async () => {
        const root = several([1, 2, 3, 4], {batch: 2});
        answers = {1: row("order:a"), 2: row("order:b"), 3: row("order:c"), 4: row("order:d")};
        refused = ["1"];
        actions["set-episode-order.opened"](root);
        await settle();
        refused = [];
        expect(document.querySelectorAll("[data-set-order-read]")).toHaveLength(2);
        expect(document.querySelector("[data-set-order-progress]").textContent).toBe("");
        expect(document.querySelector("[data-set-order-status]").textContent.trim())
            .toBe("Tabularr could not read the current order of 2 series from Plex. They are still set to the order you choose.");
        checkAll();
        expect(commit().textContent).toBe("Set Order for 4 Series");
        expect(document.querySelector('[data-set-order-series="1"] [data-set-order-waiting]').textContent).toBe("Tabularr could not read this series.");

        // Read Again reads the series that got no answer, and the sentence goes.
        actions["set-episode-order.read-again"]();
        await settle();
        expect(document.querySelectorAll("[data-set-order-read]")).toHaveLength(4);
        expect(document.querySelector("[data-set-order-status]").textContent.trim()).toBe("");
    });

    /** An answer that leaves a series out, such as an error page from a proxy, is no answer either. */
    it("counts a series the answer left out as one it could not read", async () => {
        const root = several([1, 2]);
        answers = {2: row("order:b")};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(document.querySelector("[data-set-order-status]").textContent.trim())
            .toBe("Tabularr could not read the current order of 1 series from Plex. It is still set to the order you choose.");
    });
    describe("the two steps", () => {
        const review = () => /** @type {HTMLButtonElement} */ (document.querySelector("[data-set-order-review]"));
        const shownSteps = () => [...document.querySelectorAll("[data-set-order-on]")].filter((one) => !(/** @type {HTMLElement} */ (one)).hidden).map((one) => one.getAttribute("data-set-order-on") ?? one.textContent);
        const confirmed = () => [...document.querySelectorAll("[data-set-order-confirm-rows] > tr")].map((one) => [...one.children].map((cell) => cell.textContent?.trim()));
        const arrow = (id) => /** @type {HTMLElement} */ (document.querySelector(`[data-set-order-series='${id}'] [data-action='set-episode-order.open-series']`));
        const body = () => /** @type {HTMLElement} */ (document.querySelector(".modal-body"));

        it("names how many series are checked on Review, and step two lists only those", async () => {
            const root = several([1, 2, 3]);
            answers = {1: row("order:a", {name: "One"}), 2: row("order:b", {name: "Two"}), 3: row("order:c", {name: "Three"})};
            actions["set-episode-order.opened"](root);
            await settle();
            expect(review().disabled).toBe(true);
            check(1);
            check(3);
            expect([review().disabled, review().textContent]).toEqual([false, "Review 2 Series"]);
            actions["set-episode-order.review"](review());
            await settle();
            expect(root.dataset.setOrderStep).toBe("confirm");
            expect(confirmed()).toEqual([["One", "order:a", "TV Shows", "No watch marks move"], ["Three", "order:c", "TV Shows", "No watch marks move"]]);
            expect(document.querySelector("[data-set-order-confirm-text]")?.textContent).toContain("2 series");
            expect(shownSteps()).toEqual(["confirm", "confirm", "detail confirm", "confirm", "confirm"]);
            expect(commit().textContent).toBe("Set Order for 2 Series");
        });

        it("says in step two which checked series is not read yet", async () => {
            const root = several([1, 2], {pageSize: 1});
            answers = {1: row("order:a", {name: "One"})};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            actions["set-episode-order.review"](review());
            await settle();
            expect(confirmed()[1][1]).toBe("Not read from Plex yet. The task reads it before it sets the order.");
        });

        it("goes back to step one with every check and choice kept", async () => {
            const root = several([1, 2, 3]);
            answers = {1: row("order:a"), 2: row("order:b"), 3: row("order:c")};
            actions["set-episode-order.opened"](root);
            await settle();
            check(2);
            body().scrollTop = 140;
            actions["set-episode-order.review"](review());
            await settle();
            body().scrollTop = 0;
            actions["set-episode-order.back"](document.querySelector("[data-action='set-episode-order.back']"));
            expect(root.dataset.setOrderStep).toBe("choose");
            expect(shownSteps()).toEqual(["choose", "choose detail"]);
            expect(body().scrollTop).toBe(140);
            expect([...document.querySelectorAll("input[data-set-order-check]")].map((box) => /** @type {HTMLInputElement} */ (box).checked)).toEqual([false, true, false]);
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json.series).toEqual(["2=order:b"]);
        });

        it("opens a series' episodes by its arrow in place of the list, under a crumb", async () => {
            const root = several([1, 2]);
            answers = {1: row("order:a", {name: "Bleach (2004)"}), 2: row("order:b")};
            views = {1: true};
            actions["set-episode-order.opened"](root);
            await settle();
            body().scrollTop = 300;
            actions["set-episode-order.open-series"](arrow(1));
            await settle();
            expect(root.dataset.setOrderStep).toBe("detail");
            expect(document.querySelector("[data-set-order-crumb]")?.textContent).toBe("Bleach (2004)");
            expect(document.querySelector("[data-set-order-detail-body] [data-episodes]")?.getAttribute("data-episodes")).toBe("order:a");
            expect(asked.some((url) => url.startsWith("/partials/title/1/set-episode-order?") && url.includes("row=0") && url.includes("wish=order%3Aa"))).toBe(true);
            expect(document.querySelector("table.so-list")?.closest("[hidden]")).toBe(null);
            actions["set-episode-order.back"](document.querySelector("[data-set-order-detail] [data-action='set-episode-order.back']"));
            expect(root.dataset.setOrderStep).toBe("choose");
            expect(body().scrollTop).toBe(300);
            expect(document.querySelector("[data-set-order-detail-body]")?.children.length).toBe(0);
        });

        it("makes an order tried among a series' episodes its new order in the list", async () => {
            const root = several([1, 2]);
            answers = {1: row("order:a"), 2: row("order:b")};
            views = {1: true};
            actions["set-episode-order.opened"](root);
            await settle();
            check(1);
            actions["set-episode-order.open-series"](arrow(1));
            await settle();
            const select = choose(document.querySelector("[data-set-order-detail-body] [data-combo]"), "order:z");
            answers[1] = row("order:z");
            actions["set-episode-order.series-wish"](select);
            await settle();
            expect(document.querySelector("[data-set-order-detail-body] [data-episodes]")?.getAttribute("data-episodes")).toBe("order:z");
            expect(document.querySelector("tbody[data-set-order-series='1']")?.getAttribute("data-set-order-wish")).toBe("order:z");
            actions["set-episode-order.start"](commit());
            await flush();
            expect(posted.at(-1).json.series).toEqual(["1=order:z"]);
        });
        describe("one series at a time", () => {
            const pickSeveral = (on) => {
                const box = /** @type {HTMLInputElement} */ (document.querySelector("[data-set-order-pick-several]"));
                box.checked = on;
                actions["set-episode-order.pick-several"](box);
            };

            it("shows Review only on a series' page, and reviews and sets that series alone", async () => {
                const root = several([1, 2, 3], {pick: "one"});
                answers = {1: row("order:a", {name: "One"}), 2: row("order:b", {name: "Two"}), 3: row("order:c", {name: "Three"})};
                views = {2: true};
                actions["set-episode-order.opened"](root);
                await settle();
                expect(review().hidden).toBe(true);
                actions["set-episode-order.open-series"](arrow(2));
                await settle();
                expect([review().hidden, review().disabled, review().textContent]).toEqual([false, false, "Review"]);
                actions["set-episode-order.review"](review());
                await settle();
                expect(confirmed()).toEqual([["Two", "order:b", "TV Shows", "No watch marks move"]]);
                expect(commit().textContent).toBe("Set Order");
                actions["set-episode-order.start"](commit());
                await flush();
                expect(posted.at(-1).json.series).toEqual(["2=order:b"]);
            });

            it("goes back from the review to the series' page, and from the page to the list", async () => {
                const root = several([1, 2], {pick: "one"});
                answers = {1: row("order:a", {name: "One"}), 2: row("order:b", {name: "Two"})};
                views = {1: true, 2: true};
                actions["set-episode-order.opened"](root);
                await settle();
                actions["set-episode-order.open-series"](arrow(2));
                await settle();
                actions["set-episode-order.review"](review());
                await settle();
                actions["set-episode-order.back"](document.querySelector(".modal-footer [data-action='set-episode-order.back']"));
                await settle();
                expect([root.dataset.setOrderStep, document.querySelector("[data-set-order-crumb]")?.textContent]).toEqual(["detail", "Two"]);
                actions["set-episode-order.back"](document.querySelector("[data-set-order-detail] [data-action='set-episode-order.back']"));
                expect([root.dataset.setOrderStep, review().hidden]).toEqual(["choose", true]);
                expect(review().disabled).toBe(true);
            });

            it("sends the checked series with Choose Several on, and one series again once it is off", async () => {
                const root = several([1, 2, 3], {pick: "one"});
                answers = {1: row("order:a"), 2: row("order:b"), 3: row("order:c")};
                actions["set-episode-order.opened"](root);
                await settle();
                pickSeveral(true);
                expect([root.dataset.setOrderPick, review().hidden]).toEqual(["several", false]);
                check(1);
                check(3);
                expect(review().textContent).toBe("Review 2 Series");
                pickSeveral(false);
                expect([root.dataset.setOrderPick, review().hidden, review().disabled]).toEqual(["one", true, true]);
            });

            it("opens with Choose Several on when the dialog is drawn again with series checked", async () => {
                const root = several([1, 2], {pick: "one"});
                document.querySelector("tbody[data-set-order-series='2']")?.setAttribute("data-set-order-checked", "");
                answers = {1: row("order:a"), 2: row("order:b")};
                actions["set-episode-order.opened"](root);
                await settle();
                expect(root.dataset.setOrderPick).toBe("several");
                expect(/** @type {HTMLInputElement} */ (document.querySelector("[data-set-order-pick-several]")).checked).toBe(true);
                expect(review().textContent).toBe("Review 1 Series");
            });
        });
    });

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 2: a series whose other orders were never fetched offers Fetch
     * Other Orders. Opening the dialog fetches nothing; the button fetches that one series' orders,
     * spins while it waits, and the series is then read again in its place with its marks.
     */
    it("fetches a series' other orders only when its button is pressed, and reads the series again in place", async () => {
        const root = one(9, {server: "Jellyfin"});
        answers = {9: `<div data-set-order-read data-set-order-order="now" data-set-order-blocked><div class="callout" data-set-order-unfetched><button type="button" class="btn btn--holds-press" data-action="set-episode-order.fetch-orders">Fetch Other Orders</button></div></div>`};
        actions["set-episode-order.opened"](root);
        await settle();
        expect(posted.filter(({url}) => url.endsWith("/fetch-orders"))).toEqual([]);

        /** @type {(value: unknown) => void} */
        let answer = () => {};
        requestJson.mockImplementationOnce((url, {json}) => {
            posted.push({url, json});
            return new Promise((resolve) => {
                answer = resolve;
            });
        });
        const button = /** @type {HTMLButtonElement} */ (document.querySelector("[data-action='set-episode-order.fetch-orders']"));
        actions["set-episode-order.fetch-orders"](button);
        await settle();
        expect(posted.at(-1)).toEqual({url: "/ui/title/9/set-episode-order/fetch-orders", json: {connection: "plex-1"}});
        expect([button.disabled, button.classList.contains("htmx-request"), button.closest("[data-set-order-unfetched]")?.classList.contains("htmx-request")]).toEqual([true, true, true]);

        answers = {9: `<div data-set-order-read data-set-order-order="now" data-set-order-now><table><tbody><tr data-set-order-shown="1"></tr></tbody></table></div>`};
        asked = [];
        answer({ok: true, data: {data: {message: "Tabularr fetched the other orders of this series from TMDB and TVDB."}}});
        await settle();
        expect(posted.map(({url}) => url).slice(-2)).toEqual(["/ui/title/9/set-episode-order/fetch-orders", "/ui/set-episode-order/forget"]);
        expect(asked.filter((url) => url.startsWith("/partials/title/9/set-episode-order"))).toHaveLength(1);
        expect(document.querySelector("[data-set-order-shown='1']")).not.toBeNull();
        expect(document.querySelector("[data-set-order-unfetched]")).toBeNull();
        expect(document.querySelector("[data-set-order-status]")?.textContent).toContain("fetched the other orders");
    });

    it("leaves the button to press again when the fetch fails, and says why", async () => {
        const root = one(9);
        answers = {9: `<div data-set-order-read data-set-order-order="now"><div data-set-order-unfetched><button type="button" data-action="set-episode-order.fetch-orders">Fetch Other Orders</button></div></div>`};
        actions["set-episode-order.opened"](root);
        await settle();
        requestJson.mockImplementationOnce(() => Promise.resolve({ok: false, message: "TMDB did not answer."}));
        const button = /** @type {HTMLButtonElement} */ (document.querySelector("[data-action='set-episode-order.fetch-orders']"));

        actions["set-episode-order.fetch-orders"](button);
        await settle();

        expect([button.disabled, button.classList.contains("htmx-request")]).toEqual([false, false]);
        expect(document.querySelector("[data-set-order-status]")?.textContent).toContain("TMDB did not answer.");
    });

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 3: every sentence of the script that names a media server names
     * the one the dialog is for, which the view puts on the dialog's root, and never another.
     */
    describe.each(["Plex", "Jellyfin", "Emby"])("names %s where the dialog is for it", (server) => {
        const others = ["Plex", "Jellyfin", "Emby"].filter((name) => name !== server);
        const namesOnly = (text) => {
            expect(text).toContain(server);
            for (const other of others) {
                expect(text).not.toContain(other);
            }
        };

        it("in each sentence the script writes", async () => {
            const {serverWords} = await import("../../web/assets/js/app/set-episode-order.js");
            const words = serverWords(server);
            const sentences = Object.values(words).map((one) => typeof one === "function" ? one(one === words.unanswered ? 2 : "these 2 series") : one);
            expect(sentences).toHaveLength(10);
            sentences.forEach(namesOnly);
            expect(words.unanswered(1)).toBe("Tabularr could not read the current order of 1 series from " + server + ". It is still set to the order you choose.");
            expect(words.sets("this series")).toBe(server + " sets this series to the new order.");
        });

        it("in the waiting line of a long read", async () => {
            vi.useFakeTimers();
            try {
                const {STILL_READING_AFTER_MS} = await import("../../web/assets/js/app/set-episode-order.js");
                const root = one(9, {server});
                window.htmx.ajax = vi.fn(() => new Promise(() => {}));
                actions["set-episode-order.opened"](root);
                await vi.advanceTimersByTimeAsync(STILL_READING_AFTER_MS);
                expect(document.querySelector(".so-still-reading").textContent)
                    .toBe("Tabularr is still reading the series from " + server + ". A series with many episodes takes longer to read.");
            } finally {
                vi.useRealTimers();
            }
        });

        it("in what it could not read", async () => {
            const root = several([1, 2], {server});
            answers = {2: row("order:b")};
            actions["set-episode-order.opened"](root);
            await settle();
            namesOnly(document.querySelector("[data-set-order-status]").textContent.trim());
        });

        it("in step two", async () => {
            const root = several([1, 2], {pageSize: 1, server});
            answers = {1: row("order:a", {name: "One"})};
            actions["set-episode-order.opened"](root);
            await settle();
            checkAll();
            actions["set-episode-order.review"](document.querySelector("[data-set-order-review]"));
            await settle();
            const notRead = [...document.querySelectorAll("[data-set-order-confirm-rows] > tr")][1].children[1].textContent.trim();
            expect(notRead).toBe("Not read from " + server + " yet. The task reads it before it sets the order.");
            expect(document.querySelector("[data-set-order-confirm-text]").textContent).toBe(server + " sets these 2 series to the new order. No file on your disks changes.");
        });

        it("while Read Again reads one series", async () => {
            const root = one(9, {server});
            answers = {9: `<div data-set-order-read data-set-order-order="order:a" data-set-order-preserve><span class="so-read"><span class="data-table__muted">Read just now</span><button data-set-order-again><i class="fa-solid fa-rotate"></i></button></span></div>`};
            actions["set-episode-order.opened"](root);
            await settle();
            window.htmx.ajax = vi.fn(() => new Promise(() => {}));
            actions["set-episode-order.read-one"](document.querySelector("[data-set-order-again]"));
            await settle();
            const part = document.querySelector("[data-set-order-series]");
            expect(part.querySelector(".data-table__muted").textContent).toBe("Reading from " + server + "…");
            expect(part.querySelector(".so-loading").textContent).toBe("Reading the series from " + server + " again…");
        });
    });
});
