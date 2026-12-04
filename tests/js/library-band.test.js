/**
 * Tests for library-band.js: the drawer, which the panel's sheet holds, its sections and the
 * panel's Keep Open pin, the peek's hover intent and cache, and opening a title from the shelf.
 *
 * Mirrors: web/assets/js/app/library-band.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {postForm} from "app/csrf";
import {closePeek, setDrawer} from "app/library-band";
import {pathNavOpenTitle} from "app/path-nav";
import {INTENT_FIGURES} from "app/peek-intent";
import {toast} from "app/toast";

vi.mock("app/csrf", () => ({
    csrfToken: () => "test-csrf",
    postForm: vi.fn(() => Promise.resolve({ok: true})),
    postFormBeacon: vi.fn(() => true),
}));

vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn()}}));

vi.mock("app/path-nav", () => ({pathNavOpenTitle: vi.fn()}));

const SHELL = `<section id="media-panel-shell" data-sheet="closed" data-keep-open="0">
    <div class="media-panel-frame" data-view="idle">
        <div id="library-stats-panel"><div id="library-stats-panel-loader"></div></div>
    </div>
</section>`;

const BAND = `<section class="library-stats-panel" data-on-mount="library-band.mount">
    <button type="button" data-action="library-band.toggle-drawer" aria-expanded="false">Explore Library</button>
    <div class="library-stats-shelf__strip">
    <span class="library-stats-shelf__step library-stats-shelf__step--back" hidden><button type="button" data-action="library-band.shelf-step" data-step="-1">Newer</button></span>
    <div class="library-stats-shelf__row">
    <button type="button" class="library-stats-shelf__item" data-action="library-band.open-title"
            data-action-enter="library-band.peek-enter" data-action-leave="library-band.peek-leave"
            data-title-id="5" data-title-path="/media/Series/Frieren">Frieren</button>
    <button type="button" class="library-stats-shelf__item" data-action="library-band.open-title"
            data-action-enter="library-band.peek-enter" data-action-leave="library-band.peek-leave"
            data-title-id="6" data-title-path="/media/Movies/Dune" data-title-name="Dune">Dune</button>
    </div>
    <span class="library-stats-shelf__step library-stats-shelf__step--next" hidden><button type="button" data-action="library-band.shelf-step" data-step="1">Older</button></span>
    </div>
    <div id="library-stats-peek" data-action-enter="library-band.peek-enter" data-action-leave="library-band.peek-leave" hidden></div>
    <div id="library-stats-drawer" hidden>
        <nav class="library-stats-drawer__nav">
            <button type="button" class="is-active" data-action="library-band.section" data-section="titles" aria-current="true">Titles</button>
            <button type="button" data-action="library-band.section" data-section="files" aria-current="false">Files and Storage</button>
        </nav>
        <button type="button" data-action="media-panel.toggle-keep-open" aria-pressed="false">Keep Open</button>
        <button type="button" data-action="library-band.close-drawer">Close</button>
        <section data-library-section="titles">
            <button type="button" class="btn btn--link" data-action="library-band.section" data-section="files">All</button>
        </section>
        <section data-library-section="files" hidden></section>
    </div>
</section>`;

/** Swaps a fresh band into the loader, as htmx does, and lets its mount action run. */
function renderBand() {
    const loader = /** @type {HTMLElement} */ (document.getElementById("library-stats-panel-loader"));
    loader.innerHTML = BAND;
    loader.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: loader}}));
}

/** @param {string} selector */
function element(selector) {
    return /** @type {HTMLElement} */ (document.querySelector(selector));
}

function shell() {
    return element("#media-panel-shell");
}

/**
 * Shows another view of the panel, as app/panel-layout does.
 *
 * @param {string} layout
 */
function showLayout(layout) {
    element(".media-panel-frame").dataset.view = layout;
    document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout}}));
}

/** @param {HTMLElement} target */
function hover(target) {
    target.dispatchEvent(new MouseEvent("mouseover", {bubbles: true, relatedTarget: document.body}));
}

/** @param {HTMLElement} target */
function unhover(target) {
    target.dispatchEvent(new MouseEvent("mouseout", {bubbles: true, relatedTarget: document.body}));
}

/**
 * Sends a pointer event as the browser does, with the poster under it, its kind, and its time.
 * jsdom has no PointerEvent, so a MouseEvent carries the two fields the shelf reads.
 *
 * @param {HTMLElement} target
 * @param {string} type
 * @param {{x: number, y: number, t: number, kind?: string}} at
 */
function point(target, type, {x, y, t, kind = "mouse"}) {
    const event = new MouseEvent(type, {bubbles: type !== "pointerleave", clientX: x, clientY: y});
    Object.defineProperty(event, "pointerType", {value: kind});
    Object.defineProperty(event, "timeStamp", {value: t});
    target.dispatchEvent(event);
}

/** Lays the shelf's row out at y 100 to 180, which jsdom does not. */
function layRow() {
    const row = element(".library-stats-shelf__row");
    row.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 100, bottom: 180, left: 0, right: 600, width: 600, height: 80, x: 0, y: 100, toJSON: () => ({})});
    return row;
}

/**
 * A mouse that comes down onto a poster and stays on it: it enters, and its last moves stay
 * within a pixel or two.
 *
 * @param {HTMLElement} poster
 */
function restOn(poster) {
    layRow();
    hover(poster);
    point(poster, "pointerover", {x: 40, y: 110, t: 1000});
    point(poster, "pointermove", {x: 40, y: 130, t: 1016});
    point(poster, "pointermove", {x: 41, y: 140, t: 1032});
    point(poster, "pointermove", {x: 41, y: 141, t: 1048});
}

async function flush() {
    for (let index = 0; index < 5; index += 1) {
        await Promise.resolve();
    }
}

beforeAll(() => {
    installActionDelegation();
});

beforeEach(() => {
    window.sessionStorage.clear();
    window.localStorage.clear();
    document.body.innerHTML = SHELL;
    renderBand();
    setDrawer(false);
    globalThis.fetch = vi.fn((url) => Promise.resolve({ok: true, text: () => Promise.resolve(`<p>card ${url}</p>`)}));
});

afterEach(() => {
    closePeek();
    setDrawer(false);
    vi.useRealTimers();
    document.body.innerHTML = "";
    vi.mocked(postForm).mockClear();
    vi.mocked(pathNavOpenTitle).mockClear();
    vi.mocked(toast.error).mockClear();
});

describe("the drawer", () => {
    it("opens under the header as the panel's sheet, which sizes the frame", () => {
        element('[data-action="library-band.toggle-drawer"]').click();

        expect(shell().dataset.sheet).toBe("open");
        expect(element("#library-stats-drawer").hidden).toBe(false);
        expect(element('[data-action="library-band.toggle-drawer"]').getAttribute("aria-expanded")).toBe("true");

        element('[data-action="library-band.close-drawer"]').click();

        expect(shell().dataset.sheet).toBe("closed");
        expect(element("#library-stats-drawer").hidden).toBe(true);
    });

    it("shows the section its nav names, and marks that nav item", () => {
        element('[data-section="files"]').click();

        expect(element('[data-library-section="files"]').hidden).toBe(false);
        expect(element('[data-library-section="titles"]').hidden).toBe(true);
        expect(element('nav [data-section="files"]').getAttribute("aria-current")).toBe("true");
        expect(element('[data-section="files"]').getAttribute("aria-current")).toBe("true");
        expect(element('[data-section="titles"]').classList.contains("is-active")).toBe(false);
    });

    it("keeps its state and its section across a new render of the band", () => {
        element('[data-action="library-band.toggle-drawer"]').click();
        element('[data-section="files"]').click();

        renderBand();

        expect(shell().dataset.sheet).toBe("open");
        expect(element("#library-stats-drawer").hidden).toBe(false);
        expect(element('[data-library-section="files"]').hidden).toBe(false);
        expect(element('nav [data-section="files"]').getAttribute("aria-current")).toBe("true");
    });

    it("opens a section from an Overview list's All, and marks only the nav item current", () => {
        element('.btn--link[data-section="files"]').click();

        expect(element('[data-library-section="files"]').hidden).toBe(false);
        expect(element('nav [data-section="files"]').getAttribute("aria-current")).toBe("true");
        expect(element('.btn--link[data-section="files"]').hasAttribute("aria-current")).toBe(false);
    });

    it("stays open on Escape", () => {
        element('[data-action="library-band.toggle-drawer"]').click();

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(shell().dataset.sheet).toBe("open");
    });

    it("closes on a row click unless Keep Open is on", () => {
        element('[data-action="library-band.toggle-drawer"]').click();
        showLayout("details");
        expect(shell().dataset.sheet).toBe("closed");
        expect(element("#library-stats-drawer").hidden).toBe(true);

        showLayout("idle");
        shell().dataset.keepOpen = "1";
        element('[data-action="library-band.toggle-drawer"]').click();
        showLayout("details");
        expect(shell().dataset.sheet).toBe("open");
        expect(element("#library-stats-drawer").hidden).toBe(true);
    });

    it("shows a sheet kept open under another band when the library band comes back", () => {
        shell().dataset.keepOpen = "1";
        element('[data-action="library-band.toggle-drawer"]').click();
        showLayout("details");

        showLayout("idle");

        expect(shell().dataset.sheet).toBe("open");
        expect(element("#library-stats-drawer").hidden).toBe(false);
        expect(element('[data-action="library-band.toggle-drawer"]').getAttribute("aria-expanded")).toBe("true");
    });

    it("remembers its section for the browser, and a band opens at the one last shown", () => {
        element('nav [data-section="files"]').click();
        expect(window.localStorage.getItem("mediaPanel.drawerSection")).toBe("files");

        window.sessionStorage.clear();
        renderBand();

        expect(element('[data-library-section="files"]').hidden).toBe(false);
        expect(element('nav [data-section="files"]').getAttribute("aria-current")).toBe("true");
    });

    it("never opens by itself on a new render, with Keep Open on", () => {
        shell().dataset.keepOpen = "1";

        renderBand();

        expect(shell().dataset.sheet).toBe("closed");
        expect(element("#library-stats-drawer").hidden).toBe(true);
    });
});

describe("Keep Open", () => {
    it("is the panel's one pin, saved and mirrored onto the shell and its button", async () => {
        const button = element('[data-action="media-panel.toggle-keep-open"]');
        button.click();
        await flush();

        expect(shell().dataset.keepOpen).toBe("1");
        expect(button.getAttribute("aria-pressed")).toBe("true");
        expect(postForm).toHaveBeenCalledWith("/settings/save", {key: "ui.media_panel_sheet_keep_open", value: "1"});
    });

    it("shows as pressed in a band rendered while it is on", () => {
        shell().dataset.keepOpen = "1";

        renderBand();

        expect(element('[data-action="media-panel.toggle-keep-open"]').getAttribute("aria-pressed")).toBe("true");
    });
});

describe("the peek", () => {
    it("opens on a touch after 280 ms and closes once the pointer has left", async () => {
        vi.useFakeTimers();
        const poster = element('[data-title-id="5"]');
        layRow();
        point(poster, "pointerover", {x: 40, y: 140, t: 1000, kind: "touch"});
        hover(poster);

        vi.advanceTimersByTime(279);
        expect(fetch).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        await flush();

        expect(fetch).toHaveBeenCalledWith("/partials/title/5/peek", expect.anything());
        expect(element("#library-stats-peek").hidden).toBe(false);
        expect(element("#library-stats-peek").innerHTML).toContain("card /partials/title/5/peek");
        expect(poster.classList.contains("is-active")).toBe(true);

        unhover(poster);
        hover(element("#library-stats-peek"));
        vi.advanceTimersByTime(500);
        expect(element("#library-stats-peek").hidden).toBe(false);

        unhover(element("#library-stats-peek"));
        vi.advanceTimersByTime(220);
        expect(element("#library-stats-peek").hidden).toBe(true);
        expect(poster.classList.contains("is-active")).toBe(false);
    });

    it("opens for a mouse that comes to rest on a poster, sooner than 280 ms", async () => {
        vi.useFakeTimers();
        const poster = element('[data-title-id="5"]');
        restOn(poster);

        // The last move that left the rest radius was at 1032 and the last sample at 1048, and
        // the timer waits out the rest and its slack from there.
        vi.advanceTimersByTime(1032 + INTENT_FIGURES.restMs + INTENT_FIGURES.restSlackMs - 1048 - 1);
        await flush();
        expect(element("#library-stats-peek").hidden).toBe(true);
        vi.advanceTimersByTime(1);
        await flush();

        expect(element("#library-stats-peek").hidden).toBe(false);
        expect(element("#library-stats-peek").innerHTML).toContain("/partials/title/5/peek");
    });

    it("opens nothing for a mouse that passes down over a poster, however long it takes", async () => {
        vi.useFakeTimers();
        const poster = element('[data-title-id="5"]');
        layRow();
        hover(poster);
        for (let step = 0; step <= 40; step += 1) {
            // 80 px in 640 ms, 125 px/s, over twice the time today's peek waited.
            point(poster, step === 0 ? "pointerover" : "pointermove", {x: 40, y: 100 + step * 2, t: 1000 + step * 16});
            vi.advanceTimersByTime(16);
            await flush();
            expect(element("#library-stats-peek").hidden).toBe(true);
        }
        point(element(".library-stats-shelf__row"), "pointerleave", {x: 40, y: 190, t: 1660});
        unhover(poster);
        vi.advanceTimersByTime(1000);
        await flush();

        expect(element("#library-stats-peek").hidden).toBe(true);
    });

    it("switches posters quickly while open and fetches each card once", async () => {
        vi.useFakeTimers();
        restOn(element('[data-title-id="5"]'));
        vi.advanceTimersByTime(100);
        await flush();

        unhover(element('[data-title-id="5"]'));
        hover(element('[data-title-id="6"]'));
        vi.advanceTimersByTime(60);
        await flush();
        expect(element("#library-stats-peek").innerHTML).toContain("/partials/title/6/peek");

        const fetched = vi.mocked(fetch).mock.calls.length;
        unhover(element('[data-title-id="6"]'));
        hover(element('[data-title-id="5"]'));
        vi.advanceTimersByTime(60);
        await flush();
        expect(element("#library-stats-peek").innerHTML).toContain("/partials/title/5/peek");
        expect(fetch).toHaveBeenCalledTimes(fetched);
    });
});

describe("the shelf", () => {
    /**
     * Gives the shelf's row a width and a scroll position, which jsdom does not lay out, and
     * lets it mark its ends again.
     *
     * @param {number} scrollLeft
     */
    function lay(scrollLeft) {
        const row = element(".library-stats-shelf__row");
        Object.defineProperty(row, "clientWidth", {configurable: true, value: 600});
        Object.defineProperty(row, "scrollWidth", {configurable: true, value: 1500});
        row.scrollLeft = scrollLeft;
        row.dispatchEvent(new Event("scroll"));
        return row;
    }

    it("marks the ends with more past them and shows their step buttons", () => {
        lay(0);

        const strip = element(".library-stats-shelf__strip");
        expect(strip.hasAttribute("data-more-start")).toBe(false);
        expect(strip.hasAttribute("data-more-end")).toBe(true);
        expect(element(".library-stats-shelf__step--back").hidden).toBe(true);
        expect(element(".library-stats-shelf__step--next").hidden).toBe(false);

        lay(900);

        expect(strip.hasAttribute("data-more-start")).toBe(true);
        expect(strip.hasAttribute("data-more-end")).toBe(false);
    });

    it("turns a wheel into a sideways scroll while there is further to go", () => {
        const row = lay(0);
        const down = new WheelEvent("wheel", {deltaY: 120, cancelable: true});
        row.dispatchEvent(down);

        expect(down.defaultPrevented).toBe(true);
        expect(row.scrollLeft).toBe(120);

        // Back at the start, a wheel up has nowhere to go and scrolls the page instead.
        lay(0);
        const up = new WheelEvent("wheel", {deltaY: -120, cancelable: true});
        row.dispatchEvent(up);

        expect(up.defaultPrevented).toBe(false);
    });

    it("closes the peek when it scrolls, since its poster has moved", async () => {
        vi.useFakeTimers();
        restOn(element('[data-title-id="5"]'));
        await vi.advanceTimersByTimeAsync(300);
        await flush();
        expect(element("#library-stats-peek").hidden).toBe(false);

        lay(100);

        expect(element("#library-stats-peek").hidden).toBe(true);
    });
});

describe("opening a title", () => {
    it("opens the poster's title", () => {
        element('[data-title-id="6"]').click();

        expect(pathNavOpenTitle).toHaveBeenCalledWith(6, "Dune", "/media/Movies/Dune");
    });
});
