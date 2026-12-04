import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=posters")}));
vi.mock("app/detail-panel", () => ({openDetailForFile: vi.fn()}));
vi.mock("app/tree-view", () => ({navigateToFolderPath: vi.fn()}));
vi.mock("app/temp-filter", () => ({applyTempFilterFromUrl: vi.fn(() => false), setTempFilterRules: vi.fn()}));
vi.mock("app/json-request", () => ({requestJson: vi.fn(() => new Promise(() => {}))}));
vi.mock("app/filters", () => ({submitFilters: vi.fn(), chooseView: vi.fn(), setAdditionalFiles: vi.fn()}));
vi.mock("app/csrf", () => ({postForm: vi.fn(() => Promise.resolve({ok: true}))}));

const {initMediaGrid, getMediaGrid} = await import("app/media-grid");
const {clearRowFocus, focusRowKey, getFocusedKey} = await import("app/row-focus");
const {POSTER_MIN_WIDTHS, breakName, factsOf, filesOf, installPostersGrid, postersAhead} = await import("app/posters-grid");
const {hoverTextFor} = await import("app/grid-tooltips");
const {forgetShownPosters} = await import("app/poster-queue");
const {keepPostersPlace, restorePostersPlace, returnToPostersPlace, postersPlace} = await import("app/posters-view");
installPostersGrid();
const {installActionDelegation} = await import("app/actions");
const {chooseView, setAdditionalFiles} = await import("app/filters");
const {setTempFilterRules} = await import("app/temp-filter");
installActionDelegation();

/** @type {Array<FrameRequestCallback>} */
let frames = [];
const runFrames = () => {
    const due = frames;
    frames = [];
    due.forEach((callback) => callback(performance.now()));
};

/**
 * @param {number} index
 * @param {Record<string, unknown>} [attrs]
 */
function title(index, attrs = {}) {
    return {
        id: "/m/Title " + index, kind: "folder",
        attrs: {path: "/m/Title " + index, label: "Title " + index, file_count: 4, match_count: 4, title_kind: "movie", year: 2001, artist: "", poster: "", initials: "T", hue: 10, display_path: "/m/Title " + index, ...attrs},
        cells: [""],
    };
}

/**
 * The Posters view in jsdom, with every title of a small list in its first block.
 *
 * @param {number} total
 * @param {{width?: number, size?: string, checkboxes?: boolean, make?: (index: number) => object}} [options]
 */
function mount(total, {width = 1000, size = "medium", checkboxes = false, make = title} = {}) {
    const rows = Array.from({length: Math.min(200, total)}, (_, index) => make(index));
    document.body.innerHTML = `<div id="media-table-wrapper" data-row-checkboxes="${checkboxes ? "1" : "0"}"><div class="virtual-table-shell media-grid-shell" data-grid="canvas" data-row-height="36" data-view="posters" data-card-size="${size}">`
        + "<table class=\"media-table\"><thead><tr><th class=\"col-select\"></th></tr></thead></table>"
        + "<div class=\"media-grid-body\"><div class=\"media-grid-canvas posters-grid\"></div></div>"
        + "<script type=\"application/json\" class=\"media-grid-block\"></script></div></div>";
    const shell = /** @type {HTMLElement} */ (document.querySelector(".virtual-table-shell"));
    /** @type {HTMLElement} */ (shell.querySelector(".media-grid-block")).textContent = JSON.stringify({total_rows: total, total_files: total * 4, total_matches: null, page: 1, per_page: 200, column_keys: [], rows});
    Object.defineProperty(shell, "clientHeight", {value: 700});
    Object.defineProperty(shell, "clientWidth", {value: width, configurable: true});
    Object.defineProperty(shell.querySelector("table"), "offsetHeight", {value: 36});
    initMediaGrid();
    runFrames();
    return {shell, grid: /** @type {any} */ (getMediaGrid())};
}

beforeEach(() => {
    frames = [];
    vi.stubGlobal("requestAnimationFrame", (/** @type {FrameRequestCallback} */ callback) => frames.push(callback));
    vi.stubGlobal("cancelAnimationFrame", () => {});
    vi.stubGlobal("requestIdleCallback", () => 0);
    vi.stubGlobal("ResizeObserver", class {
        observe() {}
        disconnect() {}
    });
    vi.stubGlobal("matchMedia", () => ({matches: false, addEventListener() {}, removeEventListener() {}}));
});

afterEach(() => {
    clearRowFocus();
    history.replaceState(null, "");
    vi.unstubAllGlobals();
    document.body.innerHTML = "";
});

/** @returns {HTMLElement[]} */
const tiles = () => [...document.querySelectorAll(".title-tile:not([hidden])")].map((element) => /** @type {HTMLElement} */ (element));

describe("the Posters view's layout", () => {
    it("fits as many cards in a line as the size leaves room for, and no card wider than the room", () => {
        for (const [size, least] of Object.entries(POSTER_MIN_WIDTHS)) {
            for (const width of [320, 720, 950, 1440]) {
                const {grid} = mount(50, {width, size});
                expect(grid.perLine).toBeGreaterThanOrEqual(1);
                expect(grid.cardWidth - 14).toBeGreaterThanOrEqual(least);
                expect(grid.perLine * grid.cardWidth + (grid.perLine - 1) * 10 + 24).toBeLessThanOrEqual(width);
            }
        }
    });

    it("keeps a few lines of 14,000 titles in the page", () => {
        const {grid} = mount(14000);
        expect(grid.rowCount).toBe(14000);
        expect(document.querySelectorAll(".title-tile").length).toBeLessThan(80);
        const last = grid.topOf(13999);
        expect(last + grid.rowHeight).toBe(Math.ceil(14000 / grid.perLine) * grid.rowHeight);
    });

    it("finds the card under a point, and nothing between two cards or past the last", () => {
        const {grid} = mount(3);
        expect(grid.hit(20, 20)?.index).toBe(0);
        expect(grid.hit(12 + grid.cardWidth + 10 + 5, 20)?.index).toBe(1);
        expect(grid.hit(12 + grid.cardWidth + 5, 20)).toBeNull();
        expect(grid.hit(12 + 3 * (grid.cardWidth + 10) + 5, 20)).toBeNull();
        expect(grid.hit(20, 12 + grid.rowHeight + 20)).toBeNull();
    });

    it("has a checkbox in the poster's corner only while checkboxes show, lower on an album's square", () => {
        expect(mount(3).grid.hit(20, 25)?.part).toBeNull();
        const {grid} = mount(3, {checkboxes: true, make: (index) => title(index, index === 1 ? {title_kind: "album"} : {})});
        expect(grid.hit(20, 25)?.part).toBe("checkbox");
        const album = 12 + grid.cardWidth + 10 + 8;
        expect(grid.hit(album, 25), 'the room above an album among movies is empty').toBeNull();
        expect(grid.hit(album, 12 + grid.posterHeight - (grid.cardWidth - 14) + 7 + 10)?.part).toBe("checkbox");
    });
});

describe("a card", () => {
    it("shows its name, year, files, initials, and folder", () => {
        mount(1, {make: (index) => title(index, {match_count: 2, folder_part: "Films 4K", display_path: "/library/Films 4K/Title 0"})});
        const [tile] = tiles();
        expect(tile.querySelector(".title-tile__name")?.textContent).toBe("Title 0");
        expect([...tile.querySelectorAll(".title-tile__line")].map((line) => line.textContent)).toEqual(["2001", "2 of 4 files"]);
        expect(tile.querySelector(".title-tile__line b")?.textContent).toBe("2");
        expect(tile.querySelector(".media-panel-poster__initials")?.textContent).toBe("T");
        expect(tile.querySelector(".title-tile__badges")?.textContent).toBe("Films 4K");
    });

    it("shows an artist that may shorten and a year that never does", () => {
        mount(2, {make: (index) => title(index, index === 0 ? {artist: "Lee Morgan", year: 1963} : {artist: "Lee Morgan", year: null})});
        expect(tiles().map((tile) => [tile.querySelector(".title-tile__artist")?.textContent, tile.querySelector(".title-tile__year")?.textContent])).toEqual([["Lee Morgan", ", 1963"], ["Lee Morgan", ""]]);
    });

    it("breaks a word too wide for a line where its case changes, and never leaves a letter or two", () => {
        const measure = (/** @type {string} */ text) => [...text].length * 10;
        const lines = (/** @type {string} */ name, /** @type {number} */ width) => breakName(name, width, measure).split("\u200b");
        expect(lines("#AldubIsForever", 140)).toEqual(["#AldubIs", "Forever"]);
        expect(lines("Forever", 140)).toEqual(["Forever"]);
        expect(lines("The Quick Fox", 140)).toEqual(["The Quick Fox"]);
        expect(lines("Supercalifragil", 140)).toEqual(["Supercalifr", "agil"]);
        expect(lines("pneumonoultramicroscopicsilicovolcanoconiosis", 100).every((part) => part.length >= 4)).toBe(true);
        expect(lines("魔法少女まどかマギカ", 80)).toEqual(["魔法少女まど", "かマギカ"]);
        expect(breakName("A Supercalifragil", 140, measure).replace(/\u200b/g, "")).toBe("A Supercalifragil");
    });

    it("writes text and never markup from a title's values", () => {
        mount(1, {make: (index) => title(index, {label: "<img id=x>", artist: "<b id=x>", initials: "<i id=x>", folder_part: "<u id=x>"})});
        expect(document.getElementById("x")).toBeNull();
    });

    it("always shows how much of a title a run did", () => {
        const {grid} = mount(1);
        grid.store.set("/m/Title 0", {badge: "<span class=\"badge\" data-folder-task-total data-count=\"3 of 12\" data-label=\"Check Video Integrity\"><i class=\"fa\"></i> Check Video Integrity 3 of 12</span>"});
        runFrames();
        const [tile] = tiles();
        expect([tile.querySelector(".title-tile__task")?.textContent, tile.querySelector(".title-tile__count")?.textContent]).toEqual(["Check Video Integrity", "3 of 12"]);
        expect(tile.querySelector(".title-tile__total")?.textContent).toBe("Check Video Integrity3 of 12");
    });

    it("shows its selection and focus", () => {
        const {grid} = mount(3);
        grid.store.set("/m/Title 1", {selected: true});
        focusRowKey("path:/m/Title 2");
        runFrames();
        expect(tiles().map((tile) => [tile.hasAttribute("data-selected"), tile.hasAttribute("data-focused")])).toEqual([[false, false], [true, false], [false, true]]);
    });

    it("says what its lines read", () => {
        const row = /** @type {any} */ (title(1, {artist: "An Artist", year: 1999, match_count: 1, file_count: 1}));
        expect(factsOf(row)).toBe("An Artist, 1999");
        expect(filesOf(row)).toBe("1 file");
        expect(factsOf(/** @type {any} */ (title(1, {year: null})))).toBe("");
    });

    it("shows no hover text of the browser's own, and keeps its name", () => {
        const {grid} = mount(3);
        const hit = grid.hit(20, 20);
        expect(hit?.index).toBe(0);
        expect(hit?.tip).toBeNull();
        expect(hoverTextFor(grid, hit)).toBeNull();
        expect(tiles()[0].querySelector(".title-tile__name")?.textContent).toBe("Title 0");
    });

    it("says how many of its files a run found removed", () => {
        expect(filesOf(/** @type {any} */ (title(1, {match_count: 8, file_count: 8, removed_count: 8})))).toBe("8 files, 8 removed");
        expect(filesOf(/** @type {any} */ (title(1, {match_count: 2, file_count: 6, removed_count: 1})))).toBe("2 of 6 files, 1 removed");
        expect(filesOf(/** @type {any} */ (title(1, {match_count: 6, file_count: 6, removed_count: 0})))).toBe("6 files");
    });
});

describe("a poster the page has shown", () => {
    /** @type {string[]} the posters cards on screen asked for */
    let fetched = [];
    /** @type {string[]} the posters asked for ahead of their cards, at a low priority */
    let fetchedAhead = [];

    /** @param {number} index */
    const withPoster = (index) => title(index, {poster: `/media/${index}/artwork?type=poster&v=1`, poster_held: true});

    /** Lets the cards rest, and the queue ask for their posters and show them. */
    const settle = async () => {
        vi.advanceTimersByTime(100);
        for (let i = 0; i < 12; i++) {
            await Promise.resolve();
        }
    };

    /** @param {number} index */
    const imageOf = (index) => tiles().find((tile) => tile.querySelector(".title-tile__name")?.textContent === "Title " + index)?.querySelector("img");

    beforeEach(() => {
        fetched = [];
        fetchedAhead = [];
        vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "performance"]});
        vi.stubGlobal("fetch", (/** @type {string} */ url, /** @type {RequestInit} */ init) => {
            (init?.priority === "low" ? fetchedAhead : fetched).push(url);
            return Promise.resolve({status: 200, ok: true, blob: () => Promise.resolve(new Blob(["x"]))});
        });
        let made = 0;
        URL.createObjectURL = vi.fn(() => "blob:" + ++made);
        URL.revokeObjectURL = vi.fn();
        HTMLImageElement.prototype.decode = () => Promise.resolve();
    });

    afterEach(() => {
        forgetShownPosters();
        vi.useRealTimers();
        // @ts-expect-error jsdom has no decode() of its own
        delete HTMLImageElement.prototype.decode;
    });

    it("shows at once, with no request, when its card scrolls away and comes back", async () => {
        const {shell, grid} = mount(200, {make: withPoster});
        await settle();
        expect(imageOf(0)?.hidden).toBe(false);
        const shown = imageOf(0)?.getAttribute("src");
        const asked = fetched.length;
        expect(fetched).toContain("/media/0/artwork?type=poster&v=1");

        shell.scrollTop = grid.topOf(150);
        grid.onScroll();
        runFrames();
        expect(imageOf(0)).toBeUndefined();
        shell.scrollTop = 0;
        grid.onScroll();
        runFrames();

        expect(imageOf(0)?.hidden).toBe(false);
        expect(imageOf(0)?.getAttribute("src")).toBe(shown);
        await settle();
        expect(fetched).toHaveLength(asked);
        expect(URL.revokeObjectURL).not.toHaveBeenCalledWith(shown);
    });

    it("asks at a low priority for the next screen's posters once the screen's own show, and the next screen shows them with no request", async () => {
        const {shell, grid} = mount(200, {make: withPoster});
        for (let i = 0; i < 6; i++) {
            await settle();
        }
        const below = grid.frame.first + grid.frame.count;
        const poster = `/media/${below}/artwork?type=poster&v=1`;
        expect(fetchedAhead).toContain(poster);
        expect(fetchedAhead.some((url) => fetched.includes(url))).toBe(false);

        shell.scrollTop = grid.topOf(below);
        grid.onScroll();
        runFrames();
        await settle();
        expect(imageOf(below)?.hidden).toBe(false);
        expect(fetched).not.toContain(poster);
    });

    it("shows at once in the grid built after its own, as for another filter or sort", async () => {
        mount(20, {make: withPoster});
        await settle();
        const asked = fetched.length;
        /** @returns {string[]} the names of the cards that show their poster */
        const showing = () => tiles().filter((tile) => tile.querySelector("img")?.hidden === false).map((tile) => String(tile.querySelector(".title-tile__name")?.textContent));
        const shown = showing();
        expect(shown.length).toBeGreaterThan(5);
        expect(asked).toBe(shown.length);

        mount(20, {make: withPoster});
        expect(showing()).toEqual(shown);
        await settle();
        expect(fetched).toHaveLength(asked);
    });
});

describe("a poster whose address names no version", () => {
    /** @type {string[]} */
    let fetched = [];

    /** A poster the server holds and asks its source about at the next look. @param {number} index */
    const due = (index) => title(index, {poster: `/media/${index}/artwork?type=poster`, poster_held: true});

    const settle = async () => {
        vi.advanceTimersByTime(100);
        for (let i = 0; i < 12; i++) {
            await Promise.resolve();
        }
    };

    /** @param {number} index */
    const imageOf = (index) => tiles().find((tile) => tile.querySelector(".title-tile__name")?.textContent === "Title " + index)?.querySelector("img");

    beforeEach(() => {
        fetched = [];
        vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "performance"]});
        vi.stubGlobal("fetch", (/** @type {string} */ url) => {
            fetched.push(url);
            return Promise.resolve({status: 200, ok: true, blob: () => Promise.resolve(new Blob(["x"]))});
        });
        let made = 0;
        URL.createObjectURL = vi.fn(() => "blob:" + ++made);
        URL.revokeObjectURL = vi.fn();
        HTMLImageElement.prototype.decode = () => Promise.resolve();
    });

    afterEach(() => {
        forgetShownPosters();
        vi.useRealTimers();
        // @ts-expect-error jsdom has no decode() of its own
        delete HTMLImageElement.prototype.decode;
    });

    it("shows at once when its card scrolls away and comes back, because the rows are the same look", async () => {
        const {shell, grid} = mount(200, {make: due});
        await settle();
        expect(imageOf(0)?.hidden).toBe(false);
        const asked = fetched.length;

        shell.scrollTop = grid.topOf(150);
        grid.onScroll();
        runFrames();
        shell.scrollTop = 0;
        grid.onScroll();
        runFrames();

        expect(imageOf(0)?.hidden).toBe(false);
        await settle();
        expect(fetched.filter((url) => url === "/media/0/artwork?type=poster")).toHaveLength(1);
        expect(fetched.length).toBeGreaterThanOrEqual(asked);
    });

    it("is asked for again by the grid built after its own, so its source is asked at that look", async () => {
        mount(20, {make: due});
        await settle();
        expect(imageOf(0)?.hidden).toBe(false);
        const asked = fetched.length;
        expect(asked).toBeGreaterThan(0);

        mount(20, {make: due});
        // The card waits with its initials for the answer of this look.
        expect(imageOf(0)?.hidden).toBe(true);
        await settle();
        expect(fetched.filter((url) => url === "/media/0/artwork?type=poster")).toHaveLength(2);
        expect(imageOf(0)?.hidden).toBe(false);
    });
});

describe("the place a step into a title comes back to", () => {
    it("is the line it left and the title it entered", () => {
        const {shell, grid} = mount(14000);
        shell.scrollTop = grid.topOf(40) + 33;
        grid.onScroll();
        runFrames();
        keepPostersPlace(postersPlace("/m/Title 42"));
        clearRowFocus();
        shell.scrollTop = 0;
        returnToPostersPlace();
        restorePostersPlace();
        expect(shell.scrollTop).toBe(grid.topOf(40) + 33);
        expect(getFocusedKey()).toBe("path:/m/Title 42");
    });

    it("is kept by no other view, and an entry that holds none moves nothing", () => {
        const {shell} = mount(500);
        shell.scrollTop = 120;
        returnToPostersPlace();
        restorePostersPlace();
        expect(shell.scrollTop).toBe(120);
        shell.dataset.view = "folder";
        expect(postersPlace()).toBeNull();
    });

    it("is the last title where the list is shorter than it was", () => {
        const {shell, grid} = mount(50);
        history.replaceState({postersPlace: {first: 9000, offset: 0, focus: ""}}, "");
        returnToPostersPlace();
        restorePostersPlace();
        expect(shell.scrollTop).toBeLessThanOrEqual(grid.topOf(49));
    });
});

describe("the footer's link to the files in no title", () => {
    const rules = [{source: "title", field: "title_path", operator: "is_null", values: []}];

    /** @param {MouseEventInit} init */
    const click = (init) => {
        mount(1);
        const link = document.createElement("a");
        link.dataset.action = "posters-view.untitled";
        link.href = "/media?" + new URLSearchParams({view: "flat", temp_filters: JSON.stringify(rules)}).toString();
        document.body.append(link);
        const event = new MouseEvent("click", {bubbles: true, cancelable: true, ...init});
        link.dispatchEvent(event);
        return event.defaultPrevented;
    };

    beforeEach(() => {
        vi.mocked(chooseView).mockClear();
        vi.mocked(setTempFilterRules).mockClear();
    });

    it("shows them in Flat view in place, the matches alone", () => {
        expect(click({})).toBe(true);
        expect(setTempFilterRules).toHaveBeenCalledWith(rules, {silent: true});
        expect(setAdditionalFiles).toHaveBeenCalledWith("");
        expect(chooseView).toHaveBeenCalledWith("flat");
    });

    it("leaves a click that opens a tab to the browser", () => {
        for (const init of [{ctrlKey: true}, {metaKey: true}, {shiftKey: true}]) {
            expect(click(init)).toBe(false);
        }
        expect(chooseView).not.toHaveBeenCalled();
    });
});

describe("postersAhead", () => {
    const rows = Array.from({length: 40}, (_, index) => title(index, {poster: `/media/${index}/artwork?type=poster&v=1`, poster_held: index % 5 !== 0}));
    const rowAt = (/** @type {number} */ index) => rows[index] ?? null;

    it("names the held posters of the next screen below while the view scrolls down or rests", () => {
        expect(postersAhead(rowAt, 10, 6, 1, 40)).toEqual([16, 17, 18, 19, 21].map((index) => `/media/${index}/artwork?type=poster&v=1`));
        expect(postersAhead(rowAt, 10, 6, 0, 40)).toEqual(postersAhead(rowAt, 10, 6, 1, 40));
    });

    it("names the screen above, nearest first, while the view scrolls up", () => {
        expect(postersAhead(rowAt, 10, 6, -1, 40)).toEqual([9, 8, 7, 6, 4].map((index) => `/media/${index}/artwork?type=poster&v=1`));
    });

    it("skips a card whose row has not arrived and stops at the end of the list", () => {
        expect(postersAhead((index) => (index === 37 ? null : rowAt(index)), 30, 6, 1, 40)).toEqual([36, 38, 39].map((index) => `/media/${index}/artwork?type=poster&v=1`));
    });
});
