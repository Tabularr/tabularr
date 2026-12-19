import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/context-menus", () => ({loadCtxDialog: vi.fn()}));
vi.mock("app/mercure-stream", () => ({addMercureTopicsFromUrl: vi.fn(), onMercureEvent: vi.fn(() => vi.fn()), removeMercureTopics: vi.fn()}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/combobox", () => ({getComboboxFromElement: vi.fn()}));
vi.mock("app/restore-job", () => ({followJob: vi.fn()}));

const {installActionDelegation} = await import("app/actions");

let delegated = false;

/** Installs the page's action delegation once, because each install adds its own listeners to the document. */
function delegateActions() {
    if (!delegated) {
        delegated = true;
        installActionDelegation();
    }
}

const {FACTS_BATCH, REVIEW_MOST, STORAGE_KEYS, drawRequestsEnded, followCount, followDownloadReads, followMarkRun, openReviewOnArrival, rememberedFilters, resetFactsForTests, reviewAddress, settleLanguages, syncSelection, trashSelection} = await import("../../web/assets/js/app/new-subtitles.js");
const {requestJson} = await import("app/json-request");
const {getComboboxFromElement} = await import("app/combobox");
const {loadCtxDialog} = await import("app/context-menus");
const {addMercureTopicsFromUrl, onMercureEvent, removeMercureTopics} = await import("app/mercure-stream");
const {followJob} = await import("app/restore-job");

describe("new-subtitles", () => {
    beforeEach(() => {
        window.localStorage.clear();
        vi.mocked(loadCtxDialog).mockClear();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        window.history.replaceState(null, "", "/");
    });

    describe("the place of Delete and Blacklist", () => {
        /**
         * A page whose list was drawn with a subtitle manager connected, so every waiting row
         * shows Delete and Blacklist first, turned off where it does not apply.
         *
         * @param {string} rows
         */
        function drawList(rows) {
            document.body.innerHTML = `<div id="new-subtitles"><div class="ns-list" data-new-subtitles-list>${rows}</div><div id="new-subtitles-sink"></div></div>`;
            return /** @type {HTMLElement} */ (document.querySelector("[data-new-subtitles-list]"));
        }

        /**
         * A row's buttons in m517d's order, with Delete and Blacklist on or off.
         *
         * @param {number} id
         * @param {boolean} offers whether a subtitle manager offers Delete and Blacklist for the row
         */
        const row = (id, offers) => `<div id="new-subtitle-${id}" data-new-subtitle-row data-id="${id}"><span class="ns-actions">`
            + `<button data-row-action="blacklist"${offers ? "" : ' aria-disabled="true"'}></button><button data-action="new-subtitles.review"></button>`
            + '<button data-row-action="trash"></button><button data-row-action="check"></button></span></div>';
        /** @param {Element | null} element */
        const buttons = (element) => Array.from(element?.querySelectorAll(".ns-actions > button") ?? [])
            .map((button) => /** @type {HTMLElement} */ (button).dataset.rowAction || /** @type {HTMLElement} */ (button).dataset.action);

        it("leaves a row drawn again with Delete and Blacklist in the places of every other row, and keeps no empty place for it", () => {
            const listed = drawList(row(1, false) + row(2, false));
            const sink = document.getElementById("new-subtitles-sink");

            /** @type {HTMLElement} */ (document.getElementById("new-subtitle-2")).outerHTML = row(2, true);
            sink?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: sink}}));

            expect(buttons(document.getElementById("new-subtitle-2"))).toEqual(buttons(document.getElementById("new-subtitle-1")));
            expect(buttons(document.getElementById("new-subtitle-2"))).toEqual(["blacklist", "new-subtitles.review", "trash", "check"]);
            expect(listed.className).toBe("ns-list");
        });
    });

    describe("drawRequestsEnded", () => {
        /** @param {string} requests */
        const notice = (requests) => {
            document.body.innerHTML = `<div id="new-subtitles"><div id="new-subtitles-notice" data-subtitle-requests="${requests}">`
                + `<div class="inline-status inline-status--info">Tabularr is asking Lab Bazarr to delete and blacklist 2 subtitles and to search for others.</div></div></div>`;
            return /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice"));
        };

        it("writes what happened into the line that waits for the run's requests, by the run's own sentence", () => {
            const line = notice("4 5");

            drawRequestsEnded({id: "e1", requests: [5, 4], message: "Lab Bazarr did not delete and blacklist 2 subtitles. The row of each subtitle says why.", done: false});

            expect(line.textContent?.trim()).toBe("Lab Bazarr did not delete and blacklist 2 subtitles. The row of each subtitle says why.");
            expect(line.querySelector(".inline-status--error")).not.toBeNull();
            expect(line.hasAttribute("data-subtitle-requests")).toBe(false);
        });

        it("says a run that did what it asked in the success tone, and escapes the sentence", () => {
            const line = notice("6");

            drawRequestsEnded({id: "e2", requests: [6], message: "Lab <Bazarr> deleted the subtitle.", done: true});

            expect(line.querySelector(".inline-status--success")?.textContent?.trim()).toBe("Lab <Bazarr> deleted the subtitle.");
            expect(line.querySelector("Bazarr")).toBeNull();
        });

        it("leaves a line that waits for other requests as it is", () => {
            const line = notice("8 9");

            drawRequestsEnded({id: "e3", requests: [8], message: "Lab Bazarr deleted the subtitle.", done: true});

            expect(line.textContent).toContain("Tabularr is asking Lab Bazarr");
            expect(line.getAttribute("data-subtitle-requests")).toBe("8 9");
        });

        it("draws again in place the rows whose requests the run ended, also while the list holds a selection", () => {
            notice("4 5");
            document.getElementById("new-subtitles")?.insertAdjacentHTML("beforeend",
                '<div class="ns-row" data-new-subtitle-row data-id="11" data-subtitle-request="4"><input type="checkbox" class="ns-select" value="11" checked></div>'
                + '<div class="ns-row" data-new-subtitle-row data-id="12" data-subtitle-request="5"></div>'
                + '<div class="ns-row" data-new-subtitle-row data-id="13" data-subtitle-request="9"></div>'
                + '<div class="ns-row" data-new-subtitle-row data-id="14"></div>');
            const htmx = {ajax: vi.fn(() => Promise.resolve())};
            /** @type {any} */ (window).htmx = htmx;

            drawRequestsEnded({id: "e5", requests: [4, 5], message: "Lab Bazarr did not answer.", done: false});

            expect(htmx.ajax).toHaveBeenCalledOnce();
            expect(htmx.ajax.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles/rows"]);
            expect(htmx.ajax.mock.calls[0][2]).toMatchObject({swap: "none", values: {"ids[]": ["11", "12"]}});
        });

        it("writes a run that ended before its line was drawn into the line once it is drawn", () => {
            drawRequestsEnded({id: "e4", requests: [7], message: "Lab Bazarr deleted the subtitle.", done: true});
            const line = notice("7");

            document.dispatchEvent(new CustomEvent("htmx:afterSettle", {detail: {target: line}}));

            expect(line.textContent?.trim()).toBe("Lab Bazarr deleted the subtitle.");
        });

        it("empties the line when the run says nothing, because the toast of its one failed request said why", () => {
            const line = notice("10");

            drawRequestsEnded({id: "e7", requests: [10], message: "", done: false});

            expect(line.textContent?.trim()).toBe("");
            expect(line.querySelector(".inline-status--error")).toBeNull();
            expect(line.hasAttribute("data-subtitle-requests")).toBe(false);
        });

        it("empties a line drawn after its run ended without a sentence", () => {
            drawRequestsEnded({id: "e8", requests: [11], message: "", done: false});
            const line = notice("11");

            document.dispatchEvent(new CustomEvent("htmx:afterSettle", {detail: {target: line}}));

            expect(line.textContent?.trim()).toBe("");
            expect(line.hasAttribute("data-subtitle-requests")).toBe(false);
        });
    });

    describe("rememberedFilters", () => {
        it("sends the remembered Show, Origin, and languages, and leaves an empty one out", () => {
            window.localStorage.setItem(STORAGE_KEYS.show, "shows");
            window.localStorage.setItem(STORAGE_KEYS.origin, "");
            window.localStorage.setItem(STORAGE_KEYS.languages, "en,none,fr");

            expect(rememberedFilters()).toEqual({show: "shows", "languages[]": ["en", "none", "fr"]});
        });

        it("sends the remembered order, unless the address names one", () => {
            window.localStorage.setItem(STORAGE_KEYS.sort, "newest");
            expect(rememberedFilters()).toEqual({sort: "newest"});

            window.history.replaceState(null, "", "/new-subtitles?sort=title");
            expect(rememberedFilters()).toEqual({});
        });

        it("remembers the order the person picks in the Sort menu, and the filters beside it", () => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters">
                <input type="radio" name="show" value="movies" checked>
                <div id="ns-sort"><input type="hidden" name="sort" value="newest"></div></form></div>`;
            document.querySelector('input[name="sort"]')?.dispatchEvent(new Event("change", {bubbles: true}));

            expect(window.localStorage.getItem(STORAGE_KEYS.sort)).toBe("newest");
            expect(window.localStorage.getItem(STORAGE_KEYS.show)).toBe("movies");
        });

        it("drops a remembered language that is no code", () => {
            window.localStorage.setItem(STORAGE_KEYS.languages, "en,<b>,english");

            expect(rememberedFilters()).toEqual({"languages[]": ["en"]});
        });

        it("leaves out a filter the address names, so the address keeps what it names", () => {
            window.localStorage.setItem(STORAGE_KEYS.show, "shows");
            window.localStorage.setItem(STORAGE_KEYS.origin, "external");
            window.localStorage.setItem(STORAGE_KEYS.languages, "en");
            window.history.replaceState(null, "", "/new-subtitles?show=movies&alert=reads_as");

            expect(rememberedFilters()).toEqual({origin: "external", "languages[]": ["en"]});

            window.history.replaceState(null, "", "/new-subtitles?origin=&languages[]=fr");
            expect(rememberedFilters()).toEqual({show: "shows"});
        });
    });

    describe("the page size menu", () => {
        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
        });

        it("puts the size the person picks into the toolbar and draws the list again from its first page", () => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters">
                <input type="hidden" name="per_page" value="25" data-new-subtitles-page-size></form>
                <nav id="new-subtitles-pager"><div id="new-subtitles-pager-page-size"><input type="hidden" name="per_page" value="50"></div></nav></div>`;
            const htmx = {trigger: vi.fn(), ajax: vi.fn()};
            /** @type {any} */ (window).htmx = htmx;
            const form = document.getElementById("new-subtitles-filters");
            const picked = /** @type {HTMLInputElement} */ (document.querySelector("#new-subtitles-pager input"));

            picked.dispatchEvent(new Event("change", {bubbles: true}));

            expect(/** @type {HTMLInputElement} */ (form?.querySelector("[data-new-subtitles-page-size]")).value).toBe("50");
            expect(htmx.trigger).toHaveBeenCalledWith(form, "submit");
        });
    });

    describe("settleLanguages", () => {
        /** @returns {{form: HTMLFormElement, boxes: Record<string, HTMLInputElement>}} */
        const languageForm = () => {
            document.body.innerHTML = `<form id="f">
                <input type="checkbox" name="languages[]" value="" checked>
                <input type="checkbox" name="languages[]" value="en">
                <input type="checkbox" name="languages[]" value="fr">
            </form>`;
            const form = /** @type {HTMLFormElement} */ (document.getElementById("f"));
            const boxes = Object.fromEntries(Array.from(form.querySelectorAll("input")).map((box) => [box.value || "all", box]));
            return {form, boxes};
        };

        it("turns All off when a language turns on", () => {
            const {form, boxes} = languageForm();
            boxes.en.checked = true;
            settleLanguages(boxes.en, form);

            expect([boxes.all.checked, boxes.en.checked]).toEqual([false, true]);
        });

        it("turns All on when the last language turns off", () => {
            const {form, boxes} = languageForm();
            boxes.all.checked = false;
            settleLanguages(boxes.en, form);

            expect(boxes.all.checked).toBe(true);
        });

        it("turns every language off when All turns on", () => {
            const {form, boxes} = languageForm();
            boxes.all.checked = true;
            boxes.fr.checked = true;
            settleLanguages(boxes.all, form);

            expect([boxes.all.checked, boxes.fr.checked]).toEqual([true, false]);
        });
    });

    describe("a scan that ends", () => {
        /** @param {string} rowsHtml */
        const waitingPage = (rowsHtml = "") => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters">
                <input type="hidden" name="status" value="waiting"><input type="hidden" name="all" id="ns-all" value="">
            </form>${rowsHtml}</div>`;
            const draw = vi.fn();
            /** @type {any} */ (window).htmx = {ajax: draw};
            return {draw};
        };
        /** @param {boolean} finished */
        const scanEnds = (finished) => document.body.dispatchEvent(new CustomEvent("scan-state-changed", {bubbles: true, detail: {finished}}));

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
        });

        it("draws the waiting list again, so the subtitles the scan listed show without a reload", () => {
            const {draw} = waitingPage();
            scanEnds(true);

            expect(draw).toHaveBeenCalledOnce();
            expect(draw.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles"]);
            expect(draw.mock.calls[0][2].values).toMatchObject({status: "waiting", page: "1"});
        });

        it("leaves the list alone while the scan still runs", () => {
            const {draw} = waitingPage();
            scanEnds(false);

            expect(draw).not.toHaveBeenCalled();
        });

        it("leaves a list with a selection as it is, because drawing it again would lose it", () => {
            const {draw} = waitingPage('<div class="ns-row"><input type="checkbox" class="ns-select" name="ids[]" value="1" checked></div>');
            scanEnds(true);

            expect(draw).not.toHaveBeenCalled();
        });
    });

    describe("Select All Shown", () => {
        /**
         * @param {string} status the status the toolbar shows
         * @param {number} total how many rows the list holds on every page
         * @param {number} selectable how many of them wait
         */
        const selectedPage = (status, total, selectable) => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters"><input type="hidden" name="status" value="${status}"></form>
                <div id="new-subtitles-notice"></div>
                <div data-new-subtitles-list data-total="${total}" data-selectable="${selectable}" data-page="1"><input type="checkbox" id="ns-select-all" checked></div>
                <div data-new-subtitles-bulk hidden><input type="hidden" id="ns-all" value=""><strong data-bulk-count></strong><button data-bulk-trash></button></div></div>`;
            vi.mocked(requestJson).mockResolvedValue({ok: true, data: {tracks: 0}});
            syncSelection();
            return {
                bar: document.querySelector("[data-bulk-count]")?.textContent,
                line: document.getElementById("new-subtitles-notice")?.textContent?.trim(),
            };
        };

        it("counts the rows that wait on All, where the list also holds checked and ignored rows it cannot take", () => {
            expect(selectedPage("all", 19, 17)).toEqual({
                bar: "17 subtitles selected",
                line: "All 17 waiting subtitles that match the filters are selected, on every page.",
            });
        });

        it("counts every row on Waiting", () => {
            expect(selectedPage("waiting", 17, 17)).toEqual({
                bar: "17 subtitles selected",
                line: "All 17 subtitles that match the filters are selected, on every page.",
            });
        });
    });

    describe("Move to Trash from the bar", () => {
        const trackPage = () => {
            document.body.innerHTML = `<div id="new-subtitles"><div id="new-subtitles-notice"></div>
                <div class="ns-row" data-new-subtitle-row data-id="3" data-track="1"><input type="checkbox" class="ns-select" value="3" checked></div></div>`;
        };

        it("says why no dialog opens when the selection holds tracks alone", async () => {
            trackPage();
            vi.mocked(requestJson).mockResolvedValue({ok: true, data: {url: "", message: "The selection holds no subtitle file, and a track inside a video stays in its video."}});

            await trashSelection();

            expect(loadCtxDialog).not.toHaveBeenCalled();
            expect(document.getElementById("new-subtitles-notice")?.textContent).toContain("The selection holds no subtitle file, and a track inside a video stays in its video.");
        });

        describe("once the Delete dialog sent the files to the trash", () => {
            /** The page with a season of two rows and another of one, both rows of the first season selected. */
            const seasonPage = () => {
                document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters"><input type="hidden" name="status" value="waiting"></form>
                    <div id="new-subtitles-notice"></div>
                    <div data-new-subtitles-list data-total="3" data-selectable="3" data-page="1">
                    <section data-new-subtitle-group="1:9"><input type="checkbox" class="ns-select-group" checked><span class="ns-group-count">2 subtitles</span>
                        <div class="ns-row" data-new-subtitle-row data-id="1" data-track="0" data-file="41"><input type="checkbox" class="ns-select" value="1" checked></div>
                        <div class="ns-row" data-new-subtitle-row data-id="2" data-track="0" data-file="42"><input type="checkbox" class="ns-select" value="2" checked></div></section>
                    <section data-new-subtitle-group="1:10"><input type="checkbox" class="ns-select-group"><span class="ns-group-count">2 subtitles</span>
                        <div class="ns-row" data-new-subtitle-row data-id="3" data-track="0" data-file="43"><input type="checkbox" class="ns-select" value="3"></div>
                        <div class="ns-row" data-new-subtitle-row data-id="4" data-track="1"><input type="checkbox" class="ns-select" value="4" checked></div></section></div>
                    <div data-new-subtitles-bulk><strong data-bulk-count></strong></div><div id="ns-status"></div></div>`;
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {}});
                vi.mocked(getComboboxFromElement).mockReturnValue(/** @type {any} */ ({getOptions: () => [], setOptions: vi.fn()}));
            };
            /** @param {Record<string, unknown>} detail */
            const trashed = (detail) => document.body.dispatchEvent(new CustomEvent("ctx:selectionTrashed", {bubbles: true, detail}));

            it("takes the rows of the trashed files off the list, with a season left with no row, and clears the selection", () => {
                seasonPage();

                trashed({mode: "files", fileIds: [41, 42], fileCount: 2, jobId: 9});

                expect(Array.from(document.querySelectorAll("[data-new-subtitle-row]")).map((row) => /** @type {HTMLElement} */ (row).dataset.id)).toEqual(["3", "4"]);
                expect(document.querySelector('[data-new-subtitle-group="1:9"]')).toBeNull();
                expect(document.querySelectorAll(".ns-select:checked, .ns-select-group:checked")).toHaveLength(0);
                expect(/** @type {HTMLElement} */ (document.querySelector("[data-new-subtitles-bulk]")).hidden).toBe(true);
            });

            it("counts again the rows a season keeps, and asks for the counts of the status menu", () => {
                seasonPage();

                trashed({mode: "files", fileIds: [43], fileCount: 1, jobId: 9});

                expect(document.querySelector('[data-new-subtitle-group="1:10"] .ns-group-count')?.textContent).toBe("1 subtitle");
                expect(requestJson).toHaveBeenCalledWith("/ui/new-subtitles/counts", expect.anything());
            });

            it("draws the list again when the run ends, also a run that moved nothing and so tells no page", () => {
                seasonPage();
                const draw = vi.fn();
                /** @type {any} */ (window).htmx = {ajax: draw};
                vi.mocked(followJob).mockClear();

                trashed({mode: "files", fileIds: [41, 42], fileCount: 2, jobId: 974});
                expect(followJob).toHaveBeenCalledWith("974", expect.any(Function));
                expect(draw).not.toHaveBeenCalled();

                vi.mocked(followJob).mock.calls[0][1]({status: "completed", message: "Nothing was processed."});
                delete (/** @type {any} */ (window)).htmx;

                expect(draw).toHaveBeenCalledOnce();
                expect(draw.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles"]);
            });

            it("leaves the page as it is when nothing went to the trash", () => {
                seasonPage();

                trashed({mode: "files", fileIds: [], fileCount: 0, jobId: 0});

                expect(document.querySelectorAll("[data-new-subtitle-row]")).toHaveLength(4);
                expect(document.querySelectorAll(".ns-select:checked")).toHaveLength(3);
            });
        });

        it("opens the Delete dialog on the files of the selection", async () => {
            trackPage();
            vi.mocked(requestJson).mockResolvedValue({ok: true, data: {url: "/partials/ctx-dialog/trash?files%5B0%5D=4&files_locked=1"}});

            await trashSelection();

            expect(loadCtxDialog).toHaveBeenCalledWith("/partials/ctx-dialog/trash?files%5B0%5D=4&files_locked=1");
        });
    });

    describe("Review of a selection", () => {
        /** @param {Array<[string, string]>} rows each row's id and its Review address */
        const selected = (rows) => {
            document.body.innerHTML = `<div id="new-subtitles"><div data-new-subtitles-list>${rows.map(([id, url]) => `<div class="ns-row" data-new-subtitle-row data-id="${id}" data-review-url="${url}"><input type="checkbox" class="ns-select" value="${id}" checked></div>`).join("")}</div></div>`;
        };

        it("opens Edit Subtitles on the videos of every selected row once, naming the rows in the order the page lists them", () => {
            selected([
                ["7", "/partials/subtitles?file_ids[]=40&opened_ids[]=41&new_subtitle=7"],
                ["8", "/partials/subtitles?file_ids[]=40&opened_ids[]=42&new_subtitle=8"],
                ["9", "/partials/subtitles?file_ids[]=50&opened_keys[]=embedded%3A50%3Aorder%3A2&new_subtitle=9"],
            ]);

            const url = new URL(reviewAddress(), "http://tabularr.test");

            expect(url.pathname).toBe("/partials/subtitles");
            expect(url.searchParams.getAll("file_ids[]")).toEqual(["40", "50"]);
            expect(url.searchParams.getAll("new_subtitles[]")).toEqual(["7", "8", "9"]);
            expect(url.searchParams.has("opened_ids[]")).toBe(false);
        });

        it("names the folder of a subtitle file with no video among the folders, beside the videos", () => {
            selected([
                ["7", "/partials/subtitles?file_ids[]=40&opened_ids[]=41&new_subtitle=7"],
                ["8", "/partials/subtitles?folder_path=%2Fmedia%2FShow&opened_ids[]=42&new_subtitle=8"],
            ]);

            const url = new URL(reviewAddress(), "http://tabularr.test");

            expect(url.searchParams.getAll("file_ids[]")).toEqual(["40"]);
            expect(url.searchParams.getAll("folder_paths[]")).toEqual(["/media/Show"]);
        });

        it("takes at most as many rows as one page of the list shows", () => {
            selected(Array.from({length: REVIEW_MOST + 5}, (_, index) => [String(index + 1), `/partials/subtitles?file_ids[]=${index + 100}&new_subtitle=${index + 1}`]));

            expect(new URL(reviewAddress(), "http://tabularr.test").searchParams.getAll("new_subtitles[]")).toHaveLength(REVIEW_MOST);
        });
    });

    describe("a change of the count", () => {
        /**
         * @param {number} shownPage the page of the list that is drawn
         * @param {string} [show] the Show filter
         * @param {string} [status] the status the list shows
         */
        const listPage = (shownPage, show = "", status = "waiting") => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters">
                <input type="hidden" name="status" value="${status}"><input type="hidden" name="show" value="${show}"><div id="ns-status"></div></form>
                <div data-new-subtitles-list data-total="250" data-selectable="250" data-page="${shownPage}"></div><div id="new-subtitles-sink"></div></div>`;
            const htmx = {trigger: vi.fn(), ajax: vi.fn()};
            /** @type {any} */ (window).htmx = htmx;
            const combo = {
                options: [{value: "all", badge: "9"}, {value: "waiting", badge: "5"}, {value: "checked", badge: "3"}, {value: "ignored", badge: "1"}],
                getOptions() {
                    return this.options;
                },
                /** @param {Array<{value: string, badge: string}>} options */
                setOptions(options) {
                    this.options = options;
                },
            };
            vi.mocked(getComboboxFromElement).mockReturnValue(/** @type {any} */ (combo));
            vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 9, waiting: 4, checked: 4, ignored: 1}});
            return {htmx, combo, form: document.getElementById("new-subtitles-filters")};
        };

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
        });

        it("draws the page that is shown again, and not the first one", async () => {
            const {htmx} = listPage(3);

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            expect(htmx.trigger).not.toHaveBeenCalled();
            expect(htmx.ajax).toHaveBeenCalledOnce();
            expect(htmx.ajax.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles"]);
            expect(htmx.ajax.mock.calls[0][2].values).toMatchObject({status: "waiting", page: "3"});
        });

        it("draws the first page from the page itself, because the answer replaces the toolbar and a request that waits on it is lost", async () => {
            const {htmx} = listPage(1, "movies");

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            expect(htmx.trigger).not.toHaveBeenCalled();
            expect(htmx.ajax).toHaveBeenCalledOnce();
            expect(htmx.ajax.mock.calls[0][2]).toMatchObject({source: "#new-subtitles", target: "#new-subtitles"});
            expect(htmx.ajax.mock.calls[0][2].values).toMatchObject({status: "waiting", show: "movies", page: "1"});
        });

        it("draws the list once more when a change arrives while it is being drawn, as two downloads of one burst do", async () => {
            const {htmx} = listPage(1);
            /** @type {Array<() => void>} */
            const answers = [];
            htmx.ajax.mockImplementation(() => new Promise((resolve) => answers.push(() => resolve(undefined))));

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 5}}));
            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 6}}));
            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));
            expect(htmx.ajax).toHaveBeenCalledOnce();

            answers[0]();
            await vi.waitFor(() => expect(htmx.ajax).toHaveBeenCalledTimes(2));
            answers[1]();
            await new Promise((resolve) => setTimeout(resolve, 0));
            expect(htmx.ajax).toHaveBeenCalledTimes(2);
        });

        it("takes the status menu's counts under the filters shown, and not the count of every subtitle that waits", async () => {
            const {combo} = listPage(1, "movies");
            vi.mocked(requestJson).mockClear();

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            expect(requestJson).toHaveBeenCalledOnce();
            const [url, options] = vi.mocked(requestJson).mock.calls[0];
            expect(url).toBe("/ui/new-subtitles/counts");
            expect(/** @type {URLSearchParams} */ (options?.form).get("show")).toBe("movies");
            expect(combo.options.map((option) => option.badge)).toEqual(["9", "4", "4", "1"]);
        });

        it("counts again what Select All Shown holds, because the action takes the subtitles that wait when it runs", async () => {
            const {htmx} = listPage(1);
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            root.insertAdjacentHTML("beforeend", `<input type="checkbox" id="ns-select-all" checked><div id="new-subtitles-notice" data-select-all-line></div>
                <div data-new-subtitles-bulk><span data-bulk-count></span></div>`);
            vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 9, waiting: 251, checked: 4, ignored: 1}});

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 251}}));

            expect(htmx.ajax).not.toHaveBeenCalled();
            expect(root.querySelector("[data-bulk-count]")?.textContent).toBe("251 subtitles selected");
            expect(document.getElementById("new-subtitles-notice")?.textContent).toContain("All 251 subtitles that match the filters are selected, on every page.");
        });

        it.each(["all", "checked", "ignored"])("draws a list on %s again while nothing is selected", async (status) => {
            const {htmx} = listPage(2, "", status);

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            expect(htmx.ajax).toHaveBeenCalledOnce();
            expect(htmx.ajax.mock.calls[0][2].values).toMatchObject({status, page: "2"});
        });

        it("draws a list on Checked again, whose rows are all drawn checked, and not one with a row just marked in this tab", async () => {
            const {htmx} = listPage(1, "", "checked");
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            root.insertAdjacentHTML("beforeend", '<div class="ns-row is-checked" data-new-subtitle-row data-id="5"></div>');

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));
            expect(htmx.ajax).toHaveBeenCalledOnce();

            root.insertAdjacentHTML("beforeend", '<div class="ns-row is-checked" data-new-subtitle-row data-id="6" data-just-marked></div>');
            await new Promise((resolve) => setTimeout(resolve, 0));
            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248}}));
            expect(htmx.ajax).toHaveBeenCalledOnce();
        });

        it("waits while a mark of this tab is on its way, whose answer draws the rows it marked", async () => {
            const {htmx} = listPage(1);
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            const config = {path: "/ui/new-subtitles/check"};
            root.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {requestConfig: config}}));

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));
            expect(htmx.ajax).not.toHaveBeenCalled();

            root.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {requestConfig: config}}));
            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248}}));
            expect(htmx.ajax).toHaveBeenCalledOnce();
        });

        it("keeps the line an action wrote above the list when the list is drawn again", async () => {
            const {htmx} = listPage(1);
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            root.insertAdjacentHTML("beforeend", '<div id="new-subtitles-notice"><div class="inline-status">17 subtitles are ignored, and New Subtitles lists them on Ignored.</div></div>');
            htmx.ajax.mockImplementation(() => {
                /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).innerHTML = "";
                return Promise.resolve();
            });

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            await vi.waitFor(() => expect(document.getElementById("new-subtitles-notice")?.textContent).toBe("17 subtitles are ignored, and New Subtitles lists them on Ignored."));
        });

        it("keeps the requests a line waits for when the list is drawn again, so the line still says how they ended", async () => {
            const {htmx} = listPage(1);
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            root.insertAdjacentHTML("beforeend", '<div id="new-subtitles-notice" data-subtitle-requests="31"><div class="inline-status">Tabularr is asking Lab Bazarr to delete and blacklist 1 subtitle and to search for another.</div></div>');
            htmx.ajax.mockImplementation(() => {
                /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).outerHTML = '<div id="new-subtitles-notice"></div>';
                return Promise.resolve();
            });

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));
            await vi.waitFor(() => expect(document.getElementById("new-subtitles-notice")?.textContent).toContain("Tabularr is asking Lab Bazarr"));
            drawRequestsEnded({id: "e5", requests: [31], message: "Lab Bazarr blacklisted the subtitle but did not delete its file, so the file is still beside the video.", done: false});

            expect(document.getElementById("new-subtitles-notice")?.textContent).toBe("Lab Bazarr blacklisted the subtitle but did not delete its file, so the file is still beside the video.");
        });

        it("says how the requests ended when they end while the list is being drawn again", async () => {
            const {htmx} = listPage(1);
            const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
            root.insertAdjacentHTML("beforeend", '<div id="new-subtitles-notice" data-subtitle-requests="32"><div class="inline-status">Tabularr is asking Lab Bazarr to sync 1 subtitle with the sound of its video, which takes about a minute.</div></div>');
            htmx.ajax.mockImplementation(() => {
                /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).outerHTML = '<div id="new-subtitles-notice"></div>';
                drawRequestsEnded({id: "e6", requests: [32], message: "Lab Bazarr synced the subtitle.", done: true});
                return Promise.resolve();
            });

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            await vi.waitFor(() => expect(document.getElementById("new-subtitles-notice")?.textContent).toBe("Lab Bazarr synced the subtitle."));
        });

        describe("subtitles that arrive while the list is held", () => {
            /** A list drawn at noon whose row 1 is checked, so a change does not draw it again. */
            const heldList = () => {
                const setup = listPage(1);
                const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
                root.querySelector("[data-new-subtitles-list]")?.setAttribute("data-drawn-at", "2026-12-03 12:00:00");
                root.insertAdjacentHTML("afterbegin", '<div id="new-subtitles-arrivals"></div>');
                root.querySelector("[data-new-subtitles-list]")?.insertAdjacentHTML("beforeend", `
                    <div class="ns-row" data-new-subtitle-row data-id="1"><input type="checkbox" class="ns-select" value="1" checked></div>
                    <div class="ns-row" data-new-subtitle-row data-id="2"><input type="checkbox" class="ns-select" value="2"></div>`);
                return {...setup, root, line: /** @type {HTMLElement} */ (document.getElementById("new-subtitles-arrivals"))};
            };

            it("asks how many arrived since the list was drawn, leaving out the rows it shows, and says so above the list", async () => {
                const {htmx, line} = heldList();
                vi.mocked(requestJson).mockClear().mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 3}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));

                expect(htmx.ajax).not.toHaveBeenCalled();
                const form = /** @type {URLSearchParams} */ (vi.mocked(requestJson).mock.calls[0][1]?.form);
                expect(form.get("since")).toBe("2026-12-03 12:00:00");
                expect(form.getAll("shown[]")).toEqual(["1", "2"]);
                expect(line.textContent).toContain("3 more subtitles arrived after this list was drawn, and they wait for a check.");
                expect(line.querySelector('button[data-action="new-subtitles.show-arrivals"]')?.textContent).toBe("Show Them");
            });

            it("keeps the count of the latest change when an earlier change's counts arrive later", async () => {
                const {line} = heldList();
                /** @type {Array<(value: unknown) => void>} */
                const answers = [];
                vi.mocked(requestJson).mockImplementation(() => new Promise((resolve) => {
                    answers.push(resolve);
                }));

                const first = followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 6}}));
                const second = followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));
                answers[1]({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 3}});
                await second;
                answers[0]({ok: true, data: {all: 11, waiting: 6, checked: 4, ignored: 1, arrived: 2}});
                await first;

                expect(line.textContent).toContain("3 more subtitles arrived");
            });

            it("says one arrival in the singular", async () => {
                const {line} = heldList();
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 10, waiting: 5, checked: 4, ignored: 1, arrived: 1}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 5}}));

                expect(line.textContent).toContain("1 more subtitle arrived after this list was drawn, and it waits for a check.");
            });

            it("takes the line away once none of them waits any more", async () => {
                const {line} = heldList();
                line.innerHTML = "<div class=\"inline-status\">2 more subtitles arrived</div>";
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 9, waiting: 4, checked: 4, ignored: 1, arrived: 0}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 4}}));

                expect(line.textContent).toBe("");
            });

            it("asks for no arrival while the list is drawn again, which shows them", async () => {
                listPage(1);
                document.querySelector("[data-new-subtitles-list]")?.setAttribute("data-drawn-at", "2026-12-03 12:00:00");
                vi.mocked(requestJson).mockClear();

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));

                expect(/** @type {URLSearchParams} */ (vi.mocked(requestJson).mock.calls[0][1]?.form).has("since")).toBe(false);
            });

            it("counts them after a scan ends too, which the list follows without an event of New Subtitles", async () => {
                const {htmx, line} = heldList();
                vi.mocked(requestJson).mockClear().mockResolvedValue({ok: true, data: {all: 14, waiting: 9, checked: 4, ignored: 1, arrived: 5}});

                document.dispatchEvent(new CustomEvent("scan-state-changed", {detail: {finished: true}}));

                await vi.waitFor(() => expect(line.textContent).toContain("5 more subtitles arrived"));
                expect(htmx.ajax).not.toHaveBeenCalled();
            });

            /** A held list on page 2 of 3, whose rows 1 and 2 are checked. */
            const heldPageOfMany = () => {
                const held = heldList();
                const list = held.root.querySelector("[data-new-subtitles-list]");
                list?.setAttribute("data-page", "2");
                list?.setAttribute("data-pages", "3");
                /** @type {HTMLInputElement} */ (held.root.querySelector('.ns-select[value="2"]')).checked = true;
                return held;
            };

            it("asks how many of them land on the page that is shown", async () => {
                const {line} = heldPageOfMany();
                vi.mocked(requestJson).mockClear().mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 3, arrivedHere: 1}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));

                expect(/** @type {URLSearchParams} */ (vi.mocked(requestJson).mock.calls[0][1]?.form).get("page")).toBe("2");
                expect(line.textContent).toContain("3 more subtitles arrived after this list was drawn, and they wait for a check. 1 of them lands on this page, which Show Them draws again, and the other 2 land on other pages.");
                expect(line.querySelector('button[data-action="new-subtitles.show-arrivals"]')).not.toBeNull();
            });

            it("says the arrivals all land on this page when they do", async () => {
                const {line} = heldPageOfMany();
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 2, arrivedHere: 2}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));

                expect(line.textContent).toContain("2 more subtitles arrived after this list was drawn, and they wait for a check on this page.");
            });

            it("offers no Show Them when none of them lands on this page", async () => {
                const {line} = heldPageOfMany();
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 1, arrivedHere: 0}});

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));

                expect(line.textContent).toContain("1 more subtitle arrived after this list was drawn, and it waits for a check on another page of the list.");
                expect(line.querySelector('button[data-action="new-subtitles.show-arrivals"]')).toBeNull();
            });

            it("Show Them says so when a checked row moved off the page", async () => {
                delegateActions();
                const {htmx, root} = heldPageOfMany();
                root.insertAdjacentHTML("afterbegin", '<div id="new-subtitles-notice"></div>');
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 3, arrivedHere: 1}});
                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));
                htmx.ajax.mockImplementation(() => {
                    const list = root.querySelector("[data-new-subtitles-list]");
                    if (list) {
                        list.innerHTML = `<div class="ns-row" data-new-subtitle-row data-id="9"><input type="checkbox" class="ns-select" value="9"></div>
                            <div class="ns-row" data-new-subtitle-row data-id="1"><input type="checkbox" class="ns-select" value="1"></div>`;
                    }
                    return Promise.resolve();
                });

                /** @type {HTMLElement} */ (root.querySelector('[data-action="new-subtitles.show-arrivals"]')).click();

                await vi.waitFor(() => expect(/** @type {HTMLInputElement} */ (root.querySelector('.ns-select[value="1"]')).checked).toBe(true));
                expect(document.getElementById("new-subtitles-notice")?.textContent).toContain("1 selected subtitle moved off this page when Show Them drew it again, so it is no longer selected.");
            });

            it("Show Them draws the list again and keeps the check marks of the rows it still shows", async () => {
                delegateActions();
                const {htmx, root} = heldList();
                vi.mocked(requestJson).mockResolvedValue({ok: true, data: {all: 12, waiting: 7, checked: 4, ignored: 1, arrived: 3}});
                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 7}}));
                htmx.ajax.mockImplementation(() => {
                    const list = root.querySelector("[data-new-subtitles-list]");
                    if (list) {
                        list.innerHTML = `<div class="ns-row" data-new-subtitle-row data-id="9"><input type="checkbox" class="ns-select" value="9"></div>
                            <div class="ns-row" data-new-subtitle-row data-id="1"><input type="checkbox" class="ns-select" value="1"></div>`;
                    }
                    return Promise.resolve();
                });

                /** @type {HTMLElement} */ (root.querySelector('[data-action="new-subtitles.show-arrivals"]')).click();

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles"]);
                expect(htmx.ajax.mock.calls[0][2].values).toMatchObject({status: "waiting", page: "1"});
                await vi.waitFor(() => expect(/** @type {HTMLInputElement} */ (root.querySelector('.ns-select[value="1"]')).checked).toBe(true));
                expect(/** @type {HTMLInputElement} */ (root.querySelector('.ns-select[value="9"]')).checked).toBe(false);
            });
        });

        it("leaves a list on All with a selection as it is, with its page", async () => {
            const {htmx} = listPage(2, "", "all");
            document.getElementById("new-subtitles")?.insertAdjacentHTML("beforeend", '<div class="ns-row"><input type="checkbox" class="ns-select" value="1" checked></div>');

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

            expect(htmx.ajax).not.toHaveBeenCalled();
        });

        describe("the keyboard focus after a redraw", () => {
            /** @param {number[]} ids the rows the list draws, each with a Review and a Mark as Checked button */
            const rows = (ids) => ids.map((id) => `<div class="ns-row" data-new-subtitle-row data-id="${id}" id="new-subtitle-${id}">
                <button type="button" data-row-action="review">Review</button><button type="button" data-row-action="mark-checked">Mark as Checked</button></div>`).join("");

            /**
             * Draws the list with these rows, then answers a redraw with the rows of `after`.
             *
             * @param {number[]} before
             * @param {number[]} after
             */
            const redrawn = (before, after) => {
                const {htmx} = listPage(1);
                const root = /** @type {HTMLElement} */ (document.getElementById("new-subtitles"));
                root.insertAdjacentHTML("beforeend", rows(before));
                htmx.ajax.mockImplementation(() => {
                    root.innerHTML = root.innerHTML.replace(/<div class="ns-row"[\s\S]*$/, "") + rows(after);
                    return Promise.resolve();
                });
                return root;
            };

            it("stays on the same control of the same row", async () => {
                const root = redrawn([1, 2, 3], [4, 1, 2, 3]);
                /** @type {HTMLElement} */ (root.querySelector('#new-subtitle-2 [data-row-action="mark-checked"]')).focus();

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 4}}));
                await vi.waitFor(() => expect(document.activeElement?.closest("[data-new-subtitle-row]")?.id).toBe("new-subtitle-2"));

                expect(document.activeElement?.getAttribute("data-row-action")).toBe("mark-checked");
            });

            it("goes to the row that took its place when the row left the list", async () => {
                const root = redrawn([1, 2, 3], [1, 3]);
                /** @type {HTMLElement} */ (root.querySelector('#new-subtitle-2 [data-row-action="review"]')).focus();

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 2}}));
                await vi.waitFor(() => expect(document.activeElement?.closest("[data-new-subtitle-row]")?.id).toBe("new-subtitle-3"));

                expect(document.activeElement?.getAttribute("data-row-action")).toBe("review");
            });

            it("goes to the last row when the last row left the list", async () => {
                const root = redrawn([1, 2], [1]);
                /** @type {HTMLElement} */ (root.querySelector('#new-subtitle-2 [data-row-action="review"]')).focus();

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 1}}));
                await vi.waitFor(() => expect(document.activeElement?.closest("[data-new-subtitle-row]")?.id).toBe("new-subtitle-1"));
            });
        });

        describe("a subtitle marked as checked elsewhere, such as in Edit Subtitles or in another tab", () => {
            /** @param {string} rows the rows of the list */
            const withRows = (rows) => {
                const drawn = listPage(1);
                document.querySelector("[data-new-subtitles-list]")?.insertAdjacentHTML("beforeend", rows);
                return drawn;
            };

            it("draws each of its rows on this page again in its place, and not the whole list", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="7"></div><div class="ns-row" data-new-subtitle-row data-id="8"></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248, checked: [7, 99]}}));

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles/rows"]);
                expect(htmx.ajax.mock.calls[0][2]).toMatchObject({source: "#new-subtitles", target: "#new-subtitles", swap: "none", values: {"ids[]": ["7"]}});
            });

            it("draws the row again when the mark came from this tab's Edit Subtitles, whose event carries no count", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="7"></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {checked: [7]}}));

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0][2].values).toEqual({"ids[]": ["7"]});
            });

            it("asks for no row that is already drawn checked, as one this tab's own Checked drew", async () => {
                const {htmx} = withRows('<div class="ns-row is-checked" data-new-subtitle-row data-id="7" data-just-marked></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248, checked: [7]}}));

                expect(htmx.ajax).not.toHaveBeenCalled();
            });

            it("draws the list again as before when none of its rows is on this page", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="8"></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248, checked: [7]}}));

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0][1]).toBe("/partials/new-subtitles");
            });

            it("draws the row again in a list that holds a selection, which is never drawn again whole", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="7"><input type="checkbox" class="ns-select" value="7" checked></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248, checked: [7]}}));

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0][1]).toBe("/partials/new-subtitles/rows");
            });

            it("draws the list again on a later change, because a row a mark elsewhere drew was not marked in this tab", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="7"></div>');
                // The rows' answer draws row 7 crossed out, as "Checked just now".
                htmx.ajax.mockImplementationOnce(() => {
                    const row = document.querySelector('[data-new-subtitle-row][data-id="7"]');
                    if (row) {
                        row.outerHTML = '<div class="ns-row is-checked" data-new-subtitle-row data-id="7" data-just-marked></div>';
                    }
                    return Promise.resolve();
                });

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 248, checked: [7]}}));
                await new Promise((resolve) => setTimeout(resolve, 0));
                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 249}}));

                expect(htmx.ajax).toHaveBeenCalledTimes(2);
                expect(htmx.ajax.mock.calls[1].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles"]);
            });

            it("draws a row ignored in Edit Subtitles or in another tab in its place too, while rows are checked", async () => {
                const {htmx} = withRows('<div class="ns-row" data-new-subtitle-row data-id="7"></div>'
                    + '<div class="ns-row" data-new-subtitle-row data-id="8"><input type="checkbox" class="ns-select" value="8" checked></div>');

                await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 247, checked: [], ignored: [7]}}));

                expect(htmx.ajax).toHaveBeenCalledOnce();
                expect(htmx.ajax.mock.calls[0].slice(0, 2)).toEqual(["GET", "/partials/new-subtitles/rows"]);
                expect(htmx.ajax.mock.calls[0][2].values).toEqual({"ids[]": ["7"]});
            });
        });

        it("follows a mark made in this tab, whose event carries no count, without drawing the list again", async () => {
            const {combo, htmx} = listPage(1);

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {}}));

            expect(combo.options.map((option) => option.badge)).toEqual(["9", "4", "4", "1"]);
            expect(htmx.trigger).not.toHaveBeenCalled();
            expect(htmx.ajax).not.toHaveBeenCalled();
        });
    });

    describe("the bar's buttons", () => {
        /** @param {string} url the button's action */
        const press = (url) => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters"><input type="hidden" name="status" value="waiting"></form>
                <div class="ns-row" data-new-subtitle-row data-id="7"><input type="checkbox" class="ns-select" value="7" checked></div>
                <div data-new-subtitles-bulk><button type="button" data-bulk-post="${url}">Go</button></div><div id="new-subtitles-sink"></div></div>`;
            const htmx = {ajax: vi.fn()};
            /** @type {any} */ (window).htmx = htmx;
            /** @type {HTMLElement} */ (document.querySelector("[data-bulk-post]")).click();
            delete (/** @type {any} */ (window)).htmx;
            return htmx.ajax.mock.calls[0][2].values;
        };

        it("asks Mark as Checked for the line that says how many it marked", () => {
            expect(press("/ui/new-subtitles/check")).toMatchObject({"ids[]": "7", bar: "1"});
        });

        it("asks Ignore for nothing more, because its answer always says how many", () => {
            expect(press("/ui/new-subtitles/ignore")).not.toHaveProperty("bar");
        });
    });

    describe("Mark as Checked that runs as a task", () => {
        /** @param {string} jobId */
        const runPage = (jobId) => {
            document.body.innerHTML = `<div id="new-subtitles"><form id="new-subtitles-filters"><input type="hidden" name="status" value="waiting"></form>
                <div id="new-subtitles-notice"><div class="inline-status" data-new-subtitles-job="${jobId}"><span class="inline-status__text">Mark as Checked runs as a task for 335,000 subtitles.</span></div></div>
                <div data-new-subtitles-list data-total="335000" data-selectable="335000" data-page="1"></div></div>`;
            const htmx = {ajax: vi.fn()};
            /** @type {any} */ (window).htmx = htmx;
            vi.mocked(followJob).mockClear();
            followMarkRun();
            return htmx;
        };
        /** @param {Record<string, unknown>} payload */
        const progress = (payload) => window.dispatchEvent(new CustomEvent("task-progress-event", {detail: JSON.stringify(payload)}));
        const line = () => document.getElementById("new-subtitles-notice")?.textContent?.trim();

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
        });

        it("follows the run the answer names, shows how far it is, and keeps the line in a list drawn again meanwhile", () => {
            runPage("41");
            expect(followJob).toHaveBeenCalledWith("41", expect.any(Function));

            progress({task_job_id: 41, status: "running", message: "Marked 120,000 of 335,000 subtitles as checked"});
            progress({task_job_id: 7, status: "running", message: "Another run"});
            expect(line()).toBe("Mark as Checked runs as a task. Marked 120,000 of 335,000 subtitles as checked.");

            /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).innerHTML = "";
            followMarkRun();
            expect(line()).toBe("Mark as Checked runs as a task. Marked 120,000 of 335,000 subtitles as checked.");
        });

        it("says how the run ended when the end arrives while the list is being drawn for the run's last change", async () => {
            const htmx = runPage("43");
            const done = vi.mocked(followJob).mock.calls[0][1];
            /** @type {Array<() => void>} */
            const answers = [];
            htmx.ajax.mockImplementation(() => new Promise((resolve) => answers.push(() => {
                /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).innerHTML = "";
                resolve(undefined);
            })));
            progress({task_job_id: 43, status: "running", message: "Marked 325,000 of 335,000 subtitles as checked"});

            await followCount(new CustomEvent("new-subtitles-changed", {detail: {count: 613}}));
            done({status: "completed", message: "335,000 subtitles are marked as checked, and New Subtitles lists them on Checked."});
            answers[0]();
            await vi.waitFor(() => expect(answers.length).toBe(2));
            answers[1]();
            await new Promise((resolve) => setTimeout(resolve, 0));
            followMarkRun();

            expect(line()).toBe("335,000 subtitles are marked as checked, and New Subtitles lists them on Checked.");
        });

        it("shows only the run's own count of how far it is, and not the engine's words", () => {
            runPage("44");

            progress({task_job_id: 44, status: "running", message: "Worker started for Mark New Subtitles as Checked."});

            expect(line()).toBe("Mark as Checked runs as a task for 335,000 subtitles.");
        });

        it("draws the list again when the run ends, and says how many it marked in the list drawn", () => {
            const htmx = runPage("42");
            const done = vi.mocked(followJob).mock.calls[0][1];

            done({status: "completed", message: "335,000 subtitles are marked as checked, and New Subtitles lists them on Checked."});

            expect(htmx.ajax).toHaveBeenCalledOnce();
            /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).innerHTML = "";
            followMarkRun();
            expect(line()).toBe("335,000 subtitles are marked as checked, and New Subtitles lists them on Checked.");
            /** @type {HTMLElement} */ (document.getElementById("new-subtitles-notice")).innerHTML = "";
            followMarkRun();
            expect(line()).toBe("", "The line is shown once, in the first list drawn after the end.");
        });
    });

    describe("the counts of the Alerts menu", () => {
        /** The menu the server draws with its counts, as `GET /partials/new-subtitles/alerts` answers. */
        const answered = (count) => `<div id="ns-alerts" data-combo="${JSON.stringify({options: [
            {value: "", label: "All", badge: "1"},
            {value: "audio_not_checked", label: "Audio Not Checked", badge: String(count)},
        ]}).replaceAll('"', "&quot;")}" data-counts-url="/partials/new-subtitles/alerts?status=waiting"></div>`;

        /** @type {ReturnType<typeof vi.fn>} */
        let setOptions;
        /** @type {Array<(html: string) => void>} */
        let replies;

        beforeEach(() => {
            replies = [];
            setOptions = vi.fn();
            vi.mocked(getComboboxFromElement).mockReturnValue(/** @type {any} */ ({setOptions}));
            vi.stubGlobal("fetch", vi.fn(() => new Promise((resolve) => {
                replies.push((html) => resolve({ok: true, text: () => Promise.resolve(html)}));
            })));
            document.body.innerHTML = answered(1);
        });

        afterEach(() => {
            vi.unstubAllGlobals();
            vi.mocked(getComboboxFromElement).mockReset();
        });

        const open = () => document.getElementById("ns-alerts")?.dispatchEvent(new CustomEvent("combobox-open", {bubbles: true}));
        const settle = async () => {
            for (let i = 0; i < 5; i++) {
                await Promise.resolve();
            }
        };

        it("reads the counts again each time the menu opens and shows them in the open menu", async () => {
            open();
            expect(fetch).toHaveBeenCalledTimes(1);
            expect(vi.mocked(fetch).mock.calls[0][0]).toBe("/partials/new-subtitles/alerts?status=waiting");

            replies.shift()?.(answered(0));
            await settle();
            expect(setOptions).toHaveBeenCalledTimes(1);
            expect(setOptions.mock.calls[0][0][1]).toMatchObject({value: "audio_not_checked", badge: "0"});

            open();
            expect(fetch).toHaveBeenCalledTimes(2);
            replies.shift()?.(answered(0));
            await settle();
        });

        it("asks once while a read of the counts is on its way", async () => {
            open();
            open();
            expect(fetch).toHaveBeenCalledTimes(1);
            replies.shift()?.(answered(0));
            await settle();
            open();
            expect(fetch).toHaveBeenCalledTimes(2);
            replies.shift()?.(answered(0));
            await settle();
        });

        it("leaves a menu another list replaced meanwhile as it is", async () => {
            open();
            document.body.innerHTML = answered(3);
            replies.shift()?.(answered(0));
            await settle();
            expect(setOptions).not.toHaveBeenCalled();
        });
    });

    describe("the rows not read yet", () => {
        /** @type {Array<() => void>} */
        let answers = [];
        /** @type {ReturnType<typeof vi.fn>} */
        let ajax;

        /** Lets the oldest request that is on its way end, and the page act on its end. */
        const answer = async () => {
            answers.shift()?.();
            await Promise.resolve();
            await Promise.resolve();
        };

        /** @param {number} count @param {string} [extra] */
        const draw = (count, extra = "") => {
            const rows = Array.from({length: count}, (_, i) => `<div class="ns-row" data-new-subtitle-row data-id="${i + 101}" data-unread>
                <input type="checkbox" class="ns-select" value="${i + 101}"></div>`).join("");
            document.body.innerHTML = `<div id="new-subtitles">${rows}<div id="new-subtitles-sink"></div></div>${extra}`;
        };

        beforeEach(() => {
            resetFactsForTests();
            answers = [];
            // HTMX says a request was answered with the values object it was given, and then settles.
            ajax = vi.fn((method, path, {values}) => new Promise((resolve) => {
                answers.push(() => {
                    document.dispatchEvent(new CustomEvent("htmx:afterRequest", {detail: {etc: {values}, xhr: {status: 200}}}));
                    resolve(undefined);
                });
            }));
            /** @type {any} */ (window).htmx = {ajax};
        });

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
            resetFactsForTests();
        });

        it("asks for a few rows at a time, and for the next few once the request has ended", async () => {
            expect(FACTS_BATCH).toBe(5);
            draw(12);

            document.dispatchEvent(new Event("htmx:afterSettle"));
            expect(ajax).toHaveBeenCalledTimes(1);
            expect(ajax.mock.calls[0][2].values["ids[]"]).toEqual(["101", "102", "103", "104", "105"]);
            expect(ajax.mock.calls[0][2].source).toBe("#new-subtitles", "The page sends it, so a dialog the body loads does not wait behind it.");

            await answer();
            expect(ajax).toHaveBeenCalledTimes(2);
            await answer();
            expect(ajax).toHaveBeenCalledTimes(3);
            expect(ajax.mock.calls[2][2].values["ids[]"]).toEqual(["111", "112"]);

            await answer();
            document.dispatchEvent(new Event("htmx:afterSettle"));
            expect(ajax).toHaveBeenCalledTimes(3, "Each row is asked for once.");
        });

        it("starts no second request while one is on its way, however often the page settles", async () => {
            draw(45);

            document.dispatchEvent(new Event("htmx:afterSettle"));
            document.dispatchEvent(new Event("htmx:afterSettle"));
            document.dispatchEvent(new Event("htmx:afterSettle"));
            document.dispatchEvent(new Event("htmx:afterSettle"));
            expect(ajax).toHaveBeenCalledTimes(1);

            await answer();
            expect(ajax).toHaveBeenCalledTimes(2, "The next rows are asked for when the request ends.");
            expect(ajax.mock.calls[1][2].values["ids[]"][0]).toBe("106");
        });

        it("asks for nothing when a dialog beside the list settles, such as Edit Subtitles after Review", () => {
            draw(5, '<div id="ctx-dialog-anchor"><div id="subtitle-manager"></div></div>');
            const dialog = document.getElementById("ctx-dialog-anchor");

            dialog?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: dialog}}));
            expect(ajax).not.toHaveBeenCalled();

            const sink = document.getElementById("new-subtitles-sink");
            sink?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: sink}}));
            expect(ajax).toHaveBeenCalledTimes(1);
        });

        it("keeps a row checked that the request draws again", async () => {
            draw(2);
            document.dispatchEvent(new Event("htmx:afterSettle"));
            const box = /** @type {HTMLInputElement} */ (document.querySelector('input.ns-select[value="101"]'));
            box.checked = true;

            // The answer replaces each row in its place, with its box unchecked.
            document.dispatchEvent(new Event("htmx:beforeSwap"));
            box.closest("[data-new-subtitle-row]")?.replaceWith(Object.assign(document.createElement("div"), {
                className: "ns-row",
                innerHTML: '<input type="checkbox" class="ns-select" value="101">',
            }));
            document.querySelector(".ns-row")?.setAttribute("data-new-subtitle-row", "");
            await answer();

            expect(/** @type {HTMLInputElement} */ (document.querySelector('input.ns-select[value="101"]')).checked).toBe(true);
            expect(/** @type {HTMLInputElement} */ (document.querySelector('input.ns-select[value="102"]')).checked).toBe(false);
        });

        it("asks again for the rows whose subtitle manager's history the background has read, and for no other", async () => {
            draw(3);
            document.dispatchEvent(new Event("htmx:afterSettle"));
            await answer();
            expect(ajax).toHaveBeenCalledTimes(1);

            followDownloadReads(new CustomEvent("subtitle-downloads-read", {detail: {rows: [102, 103, 999]}}));
            expect(ajax).toHaveBeenCalledTimes(2);
            expect(ajax.mock.calls[1][2].values["ids[]"]).toEqual(["102", "103"]);
            await answer();

            followDownloadReads(new CustomEvent("subtitle-downloads-read", {detail: {rows: [999]}}));
            expect(ajax).toHaveBeenCalledTimes(2, "A read of a row this page does not show asks for nothing.");
        });

        it("draws again a row whose check against the speech ended, though the page had read it", async () => {
            document.body.innerHTML = `<div id="new-subtitles">
                <div class="ns-row" data-new-subtitle-row data-id="101" data-speech-wait><input type="checkbox" class="ns-select" value="101"></div>
                <div class="ns-row" data-new-subtitle-row data-id="102"><input type="checkbox" class="ns-select" value="102"></div>
                <div id="new-subtitles-sink"></div></div>`;

            followDownloadReads(new CustomEvent("new-subtitles-read", {detail: {rows: [101, 102]}}));

            expect(ajax).toHaveBeenCalledTimes(1);
            expect(ajax.mock.calls[0][2].values["ids[]"]).toEqual(["101"]);
        });

        it("draws again every row a check's end names, the other rows of its video included, and no other row", async () => {
            document.body.innerHTML = `<div id="new-subtitles">
                <div class="ns-row" data-new-subtitle-row data-id="101" data-speech-wait><input type="checkbox" class="ns-select" value="101"></div>
                <div class="ns-row" data-new-subtitle-row data-id="102"><input type="checkbox" class="ns-select" value="102"></div>
                <div class="ns-row" data-new-subtitle-row data-id="103"><input type="checkbox" class="ns-select" value="103"></div>
                <div id="new-subtitles-sink"></div></div>`;

            followDownloadReads(new CustomEvent("new-subtitles-read", {detail: {rows: [101, 102], checked: true}}));

            expect(ajax).toHaveBeenCalledTimes(1);
            expect(ajax.mock.calls[0][2].values["ids[]"]).toEqual(["101", "102"]);
        });

        it("draws again the rows Read New Subtitles read, so each shows its alerts without a reload", async () => {
            draw(3);
            document.dispatchEvent(new Event("htmx:afterSettle"));
            await answer();
            expect(ajax).toHaveBeenCalledTimes(1);

            document.body.dispatchEvent(new CustomEvent("new-subtitles-read", {bubbles: true, detail: {rows: [101, 999]}}));
            expect(ajax).toHaveBeenCalledTimes(2);
            expect(ajax.mock.calls[1][2].values["ids[]"]).toEqual(["101"]);
        });

        it("asks for a row read while a request is on its way once that request has ended", async () => {
            draw(1);
            document.dispatchEvent(new Event("htmx:afterSettle"));

            document.body.dispatchEvent(new CustomEvent("subtitle-downloads-read", {bubbles: true, detail: {rows: [101]}}));
            expect(ajax).toHaveBeenCalledTimes(1);

            await answer();
            expect(ajax).toHaveBeenCalledTimes(2);
            expect(ajax.mock.calls[1][2].values["ids[]"]).toEqual(["101"]);
        });
    });

    describe("a track whose video is being extracted", () => {
        const url = "/.well-known/mercure?topic=%2Fsubtitles%2Fembedded%2F12";

        beforeEach(() => resetFactsForTests());

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
            resetFactsForTests();
        });

        it("asks for the track's row again when the extraction of its video ends, and not before", async () => {
            document.body.innerHTML = `<div id="new-subtitles"><div class="ns-row" data-new-subtitle-row data-id="7" data-unread
                data-facts-wait="${url}" data-facts-video="12"></div><div id="new-subtitles-sink"></div></div>`;
            const ajax = vi.fn();
            /** @type {any} */ (window).htmx = {ajax};
            /** @type {Array<(frame: {data: unknown}) => void>} */
            const handlers = [];
            const off = vi.fn();
            vi.mocked(onMercureEvent).mockImplementation((_name, handler) => {
                handlers.push(handler);
                return off;
            });

            document.dispatchEvent(new Event("htmx:afterSettle"));
            document.dispatchEvent(new Event("htmx:afterSettle"));
            // The first request ends before the extraction does.
            await Promise.resolve();
            await Promise.resolve();
            expect(ajax).toHaveBeenCalledTimes(1);
            expect(addMercureTopicsFromUrl).toHaveBeenCalledWith("new-subtitles-extraction:12", url);
            expect(handlers).toHaveLength(1);

            handlers[0]({data: JSON.stringify({media_file_id: 13})});
            expect(ajax).toHaveBeenCalledTimes(1);

            handlers[0]({data: JSON.stringify({media_file_id: 12})});
            expect(ajax).toHaveBeenCalledTimes(2);
            expect(ajax.mock.calls[1][2].values).toEqual({"ids[]": ["7"]});
            expect(off).toHaveBeenCalledOnce();
            expect(removeMercureTopics).toHaveBeenCalledWith("new-subtitles-extraction:12");
        });
    });

    describe("a movie's video named by its file name", () => {
        const url = "/.well-known/mercure?topic=%2Fmediainfo%2Fread";

        beforeEach(() => resetFactsForTests());

        afterEach(() => {
            delete (/** @type {any} */ (window)).htmx;
            resetFactsForTests();
        });

        it("draws the row again when its video's MediaInfo is stored, and stops listening once no row waits", async () => {
            document.body.innerHTML = `<div id="new-subtitles"><div class="ns-row" data-new-subtitle-row data-id="7"
                data-label-video="12" data-label-wait="${url}"></div><div id="new-subtitles-sink"></div></div>`;
            const ajax = vi.fn();
            /** @type {any} */ (window).htmx = {ajax};
            /** @type {Array<(frame: {data: unknown}) => void>} */
            const handlers = [];
            const off = vi.fn();
            vi.mocked(onMercureEvent).mockImplementation((_name, handler) => {
                handlers.push(handler);
                return off;
            });

            document.dispatchEvent(new Event("htmx:afterSettle"));
            document.dispatchEvent(new Event("htmx:afterSettle"));
            expect(addMercureTopicsFromUrl).toHaveBeenCalledWith("new-subtitles-video-labels", url);
            expect(handlers).toHaveLength(1);
            expect(ajax).not.toHaveBeenCalled();

            handlers[0]({data: JSON.stringify({media_file_ids: [13, 14]})});
            expect(ajax).not.toHaveBeenCalled();

            handlers[0]({data: JSON.stringify({media_file_ids: [11, 12]})});
            expect(ajax).toHaveBeenCalledOnce();
            expect(ajax.mock.calls[0][2].values).toEqual({"ids[]": ["7"]});

            await Promise.resolve();
            await Promise.resolve();
            document.querySelector("[data-new-subtitle-row]")?.removeAttribute("data-label-wait");
            document.dispatchEvent(new Event("htmx:afterSettle"));
            expect(off).toHaveBeenCalledOnce();
            expect(removeMercureTopics).toHaveBeenCalledWith("new-subtitles-video-labels");
        });
    });

    describe("openReviewOnArrival", () => {
        it("opens Edit Subtitles on the row a toast's Review named, once, and drops review from the address", () => {
            window.history.replaceState(null, "", "/new-subtitles?review=7");
            document.body.innerHTML = '<div id="new-subtitles" data-open-review="/partials/subtitles?file_ids[]=3&amp;opened_ids[]=4&amp;new_subtitle=7"></div>';

            expect(openReviewOnArrival()).toBe(true);
            expect(loadCtxDialog).toHaveBeenCalledWith("/partials/subtitles?file_ids[]=3&opened_ids[]=4&new_subtitle=7");
            expect(window.location.search).toBe("");

            expect(openReviewOnArrival()).toBe(false);
            expect(loadCtxDialog).toHaveBeenCalledTimes(1);
        });

        it("opens nothing on a plain visit", () => {
            document.body.innerHTML = '<div id="new-subtitles"></div>';

            expect(openReviewOnArrival()).toBe(false);
            expect(loadCtxDialog).not.toHaveBeenCalled();
        });
    });
});
