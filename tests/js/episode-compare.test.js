/**
 * Tests for episode-compare.js, the side by side list: the filter by fit and a list's choices.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {afterEach, describe, expect, it, vi} from "vitest";
import {addEpisode, exportList, failureText, fillChoices, filterRows, showChoices, showFailure} from "app/episode-compare";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {toast} from "app/toast";

/**
 * A file's list as the view draws it: Tabularr's combo box, configured in its `data-combo`.
 *
 * @param {string} value @param {Array<{value: string, label: string}>} options @param {string} [extra]
 * @returns {string}
 */
function choice(value, options, extra = "") {
    const config = {name: "provider_ids[]", value, className: "combobox--sm", ariaLabel: "What S01E01 is", searchable: true, searchAbove: 10, options};
    return `<div class="eo-choice" data-combo="${attribute(config)}"${extra}></div>`;
}

/**
 * The order's episodes no list holds yet, as the view draws them.
 *
 * @param {Array<{value: string, label: string, group?: string}>} episodes
 * @returns {string}
 */
function free(episodes) {
    return `<div id="eo-free" hidden data-episodes="${attribute(episodes)}"></div>`;
}

/** @param {unknown} value @returns {string} the value as JSON in an attribute */
function attribute(value) {
    return JSON.stringify(value).replace(/&/g, "&amp;").replace(/"/g, "&quot;");
}

/** @param {Element | null | undefined} list @returns {string[]} the values the list offers */
function offered(list) {
    return getComboboxFromElement(/** @type {HTMLElement} */ (list))?.getOptions().map((option) => option.value) ?? [];
}

describe("episode compare", () => {
    afterEach(() => vi.unstubAllGlobals());

    it("shows the rows of the fit picked, and every row again", () => {
        document.body.innerHTML = `
            <div class="modal-body">
                <div>
                    <button data-fit="" aria-pressed="true">All</button>
                    <button data-fit="other" aria-pressed="false">Different</button>
                </div>
                <table><tbody><tr data-fit="same"></tr><tr data-fit="other"></tr><tr data-fit=""></tr></tbody></table>
            </div>`;
        const [all, other] = [...document.querySelectorAll("button")];
        const hidden = () => [...document.querySelectorAll("tr")].map((row) => row.hidden);

        filterRows(other);
        expect(hidden()).toEqual([true, false, true]);
        expect([all, other].map((button) => button.getAttribute("aria-pressed"))).toEqual(["false", "true"]);

        filterRows(all);
        expect(hidden()).toEqual([false, false, false]);
    });

    it("switches the dialog of the files a server shows wrong between the files with a problem and every file", () => {
        document.body.innerHTML = `
            <div class="modal-body">
                <div>
                    <button data-fit="problem" aria-pressed="true">Files with a Problem</button>
                    <button data-fit="" aria-pressed="false">All Files</button>
                </div>
                <table><tbody><tr data-fit="problem"></tr><tr data-fit="right" hidden></tr></tbody></table>
            </div>`;
        const [problems, all] = [...document.querySelectorAll("button")];
        const hidden = () => [...document.querySelectorAll("tr")].map((row) => row.hidden);

        filterRows(all);
        expect(hidden()).toEqual([false, false]);
        expect([problems, all].map((button) => button.getAttribute("aria-pressed"))).toEqual(["false", "true"]);

        filterRows(problems);
        expect(hidden()).toEqual([false, true]);
    });

    it("shows under Named Otherwise only the files whose names give another title than Sonarr", () => {
        document.body.innerHTML = `
            <div class="modal-body">
                <div>
                    <button data-fit="" aria-pressed="true">All</button>
                    <button data-fit="named" aria-pressed="false">Named Otherwise</button>
                </div>
                <table><tbody><tr data-fit="same"></tr><tr data-fit="review" data-named></tr><tr data-fit="review"></tr></tbody></table>
            </div>`;
        const [, named] = [...document.querySelectorAll("button")];

        filterRows(named);

        expect([...document.querySelectorAll("tr")].map((row) => row.hidden)).toEqual([true, false, true]);
    });

    it("sends the filter pressed with an answer, so the list drawn again stays on it", () => {
        document.body.innerHTML = `
            <div id="episode-compare-body">
                <button data-action="episode-compare.filter" data-fit="named" aria-pressed="true">Named Otherwise</button>
                <div class="eo-choice"></div>
            </div>`;
        const parameters = /** @type {Record<string, string>} */ ({entry_id: "7"});

        document.dispatchEvent(new CustomEvent("htmx:configRequest", {detail: {elt: document.querySelector(".eo-choice"), parameters}}));

        expect(parameters).toEqual({entry_id: "7", fit: "named"});
    });

    it("adds the free episodes to a list once, when it is opened", () => {
        document.body.innerHTML = choice("7", [{value: "auto", label: "Automatic"}, {value: "7", label: "S01E07"}])
            + free([{value: "7", label: "S01E07"}, {value: "8", label: "S01E08"}]);
        initComboboxAuto();
        const list = /** @type {HTMLElement} */ (document.querySelector(".eo-choice"));

        fillChoices(list);
        fillChoices(list);

        expect(offered(list)).toEqual(["auto", "7", "8"]);
    });

    it("keeps the episodes another file holds in their group", () => {
        document.body.innerHTML = choice("7", [{value: "auto", label: "Automatic"}, {value: "7", label: "S01E07"}])
            + free([{value: "8", label: "S01E08"}, {value: "9", label: "S01E09", group: "Held by Another File"}]);
        initComboboxAuto();
        const list = /** @type {HTMLElement} */ (document.querySelector(".eo-choice"));

        fillChoices(list);

        expect(getComboboxFromElement(list)?.getOptions().map((option) => option.group ?? "")).toEqual(["", "", "", "Held by Another File"]);
    });

    it("fills a list when it is pressed or reached by the keyboard, before it opens", () => {
        document.body.innerHTML = choice("auto", [{value: "auto", label: "Automatic"}]) + choice("auto", [{value: "auto", label: "Automatic"}])
            + free([{value: "8", label: "S01E08"}]);
        initComboboxAuto();
        const [pressed, reached] = [...document.querySelectorAll(".eo-choice")];

        pressed.querySelector(".combobox-toggle")?.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true}));
        /** @type {HTMLElement} */ (reached.querySelector(".combobox-input")).focus();

        expect([offered(pressed), offered(reached)]).toEqual([["auto", "8"], ["auto", "8"]]);
    });

    it("puts the list of a sure match in the place of its episode", () => {
        const process = vi.fn();
        vi.stubGlobal("htmx", {process});
        document.body.innerHTML = `
            <table><tbody><tr><td><span>S01E01 <button>Change</button></span><template><div class="eo-answer">${choice("auto", [{value: "auto", label: "Automatic"}])}</div></template></td></tr></tbody></table>
            ${free([{value: "8", label: "S01E08"}])}`;
        const cell = document.querySelector("td");

        showChoices(/** @type {HTMLElement} */ (document.querySelector("button")));

        expect([...(cell?.children ?? [])].map((child) => child.matches(".eo-answer"))).toEqual([true]);
        expect(document.activeElement).toBe(cell?.querySelector(".combobox-input"));
        expect(process).toHaveBeenCalledWith(cell);
        expect(cell?.classList.contains("eo-episode--choice")).toBe(true);
        expect(offered(cell?.querySelector(".eo-choice"))).toEqual(["auto", "8"]);
    });

    it("leaves out of a file's list the episodes its other lists have chosen", () => {
        document.body.innerHTML = `
            <div class="eo-answer">
                ${choice("7", [{value: "auto", label: "Automatic"}, {value: "7", label: "S01E07"}])}
                ${choice("8", [{value: "", label: "Remove This Episode"}, {value: "8", label: "S01E08"}])}
            </div>
            ${free([{value: "9", label: "S01E09"}, {value: "7", label: "S01E07 (S01E07)", group: "Held by Another File"}, {value: "8", label: "S01E08 (S01E07)", group: "Held by Another File"}])}`;
        initComboboxAuto();
        const [first, second] = [...document.querySelectorAll(".eo-choice")].map((list) => /** @type {HTMLElement} */ (list));

        fillChoices(first);
        fillChoices(second);

        expect(offered(first)).toEqual(["auto", "7", "9"]);
        expect(offered(second)).toEqual(["", "8", "9"]);
    });

    it("puts a further list in the place of Add an Episode, with the episodes the file's lists have not chosen", () => {
        const process = vi.fn();
        vi.stubGlobal("htmx", {process});
        document.body.innerHTML = `
            <div class="eo-answer">
                ${choice("7", [{value: "auto", label: "Automatic"}, {value: "7", label: "S01E07"}])}
                <button>Add an Episode</button><template>${choice("", [{value: "", label: "Choose an Episode"}])}</template>
            </div>
            ${free([{value: "8", label: "S01E08"}, {value: "7", label: "S01E07 (S01E07)", group: "Held by Another File"}])}`;
        initComboboxAuto();
        const answer = document.querySelector(".eo-answer");

        addEpisode(/** @type {HTMLElement} */ (document.querySelector(".eo-answer > button")));

        const lists = [...(answer?.querySelectorAll(".eo-choice") ?? [])];
        expect([...(answer?.children ?? [])].map((child) => child.matches(".eo-choice"))).toEqual([true, true]);
        expect(document.activeElement).toBe(lists[1].querySelector(".combobox-input"));
        expect(process).toHaveBeenCalledWith(lists[1]);
        expect(offered(lists[1])).toEqual(["", "8"]);
        expect([...(answer?.querySelectorAll("input[name='provider_ids[]']") ?? [])].map((input) => /** @type {HTMLInputElement} */ (input).value)).toEqual(["7", ""]);
    });

    /** The dialog with an answer's list and the order's, both with a choice the server drew. */
    const dialog = () => {
        document.body.innerHTML = `
            <div id="episode-compare-modal"><div class="modal-body">
                <a href="/ui/title/1/episode-compare.csv" download="episodes-1.csv">Export Table as CSV</a>
                <div class="inline-status" id="episode-compare-status" role="alert"></div>
                ${choice("7", [{value: "auto", label: "Automatic"}, {value: "7", label: "S01E07"}, {value: "8", label: "S01E08"}])}
                <button id="clear">Clear My Choices</button>
            </div></div>
            <button id="outside" hx-get="/partials/title/1/episode-compare?service=themoviedb">Compare</button>`;
        initComboboxAuto();
        return /** @type {HTMLElement} */ (document.querySelector("#episode-compare-status"));
    };
    const fail = (/** @type {Element | null} */ elt, /** @type {number} */ status, body = "", name = "htmx:responseError") => elt?.dispatchEvent(new CustomEvent(name, {
        bubbles: true, detail: {elt, xhr: {status, responseText: body}},
    }));

    it("says why an answer was refused and leaves the choice as it was", () => {
        const status = dialog();
        const list = /** @type {HTMLElement} */ (document.querySelector(".eo-choice"));
        getComboboxFromElement(list)?.setValue("8", true);

        fail(list, 400, '<div class="empty-state" role="alert"><i></i> The provider lists no such episode of this series.</div>');

        expect(getComboboxFromElement(list)?.getValue()).toBe("7");
        expect(/** @type {HTMLInputElement} */ (list.querySelector("input[name='provider_ids[]']")).value).toBe("7");
        expect(status.textContent?.trim()).toBe("The provider lists no such episode of this series.");
        expect(status.classList.contains("inline-status--error")).toBe(true);
    });

    it("says so for Clear My Choices and a server that does not answer", () => {
        const status = dialog();
        const list = /** @type {HTMLElement} */ (document.querySelector(".eo-choice"));
        fail(list, 0, "", "htmx:sendError");
        expect(status.textContent?.trim()).toBe("The server did not answer.");

        fail(document.querySelector("#clear"), 500, "<p>The episodes could not be read.</p>");
        expect(status.textContent?.trim()).toBe("The episodes could not be read.");

        document.querySelector("#clear")?.dispatchEvent(new CustomEvent("htmx:beforeRequest", {
            bubbles: true, detail: {elt: document.querySelector("#clear")},
        }));
        expect(status.textContent).toBe("");
        fail(list, 401);
        expect(status.textContent, "A lost sign-in goes to its page.").toBe("");
    });

    it("says at the button why the dialog did not open, and nothing for a request of another part", () => {
        dialog();
        const error = vi.spyOn(toast, "error").mockImplementation(() => {});
        fail(document.querySelector("#outside"), 404, "<p>The series holds no episode order to compare.</p>");
        expect(error).toHaveBeenCalledWith("The series holds no episode order to compare.");

        error.mockClear();
        document.body.insertAdjacentHTML("beforeend", '<button id="other" hx-get="/partials/other">Other</button>');
        showFailure(new CustomEvent("htmx:responseError", {detail: {elt: document.querySelector("#other"), xhr: {status: 500, responseText: "x"}}}));
        expect(error).not.toHaveBeenCalled();
    });

    it("saves the file under the name the server gives it, the series and the order, in its letters", async () => {
        dialog();
        const link = /** @type {HTMLAnchorElement} */ (document.querySelector("a"));
        const named = "attachment; filename=\"Am_lie - TMDB Aired.csv\"; filename*=UTF-8''Am%C3%A9lie%20-%20TMDB%20Aired.csv";
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("Season,Episode\n1,1\n", {status: 200, headers: {"Content-Disposition": named}})));
        const created = vi.spyOn(URL, "createObjectURL").mockReturnValue("blob:compare");
        const revoked = vi.spyOn(URL, "revokeObjectURL").mockImplementation(() => {});
        /** @type {string[]} */
        const names = [];
        const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function () {
            names.push(this.download);
        });

        await exportList(link, new MouseEvent("click", {cancelable: true}));

        expect(names).toEqual(["Amélie - TMDB Aired.csv"]);
        created.mockRestore();
        revoked.mockRestore();
        click.mockRestore();
    });

    it("saves the list through a link in the page, and lets its address go only after the click", async () => {
        dialog();
        const link = /** @type {HTMLAnchorElement} */ (document.querySelector("a"));
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("Season,Episode\n1,1\n", {status: 200})));
        const created = vi.spyOn(URL, "createObjectURL").mockReturnValue("blob:compare");
        const revoked = vi.spyOn(URL, "revokeObjectURL").mockImplementation(() => {});
        /** @type {Array<{download: string, href: string, inPage: boolean, revokedYet: number}>} */
        const clicks = [];
        const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function () {
            clicks.push({download: this.download, href: this.href, inPage: this.isConnected, revokedYet: revoked.mock.calls.length});
        });

        await exportList(link, new MouseEvent("click", {cancelable: true}));

        // WebKit, the Mac window's engine, fetches a blob download after the click has returned,
        // so an address let go at once leaves it nothing to save.
        expect(clicks).toEqual([{download: "episodes-1.csv", href: "blob:compare", inPage: true, revokedYet: 0}]);
        expect(revoked).not.toHaveBeenCalled();
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(revoked).toHaveBeenCalledWith("blob:compare");
        expect(document.querySelectorAll('a[href="blob:compare"]').length, "The link leaves the page again.").toBe(0);
        created.mockRestore();
        revoked.mockRestore();
        click.mockRestore();
    });

    it("says why the list could not be saved as a file", async () => {
        const status = dialog();
        const link = /** @type {HTMLAnchorElement} */ (document.querySelector("a"));
        const event = new MouseEvent("click", {cancelable: true});
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: false, status: 404, text: async () => "<p>The episodes could not be read.</p>"}));
        await exportList(link, event);
        expect(event.defaultPrevented).toBe(true);
        expect(status.textContent?.trim()).toBe("The episodes could not be read.");

        vi.stubGlobal("fetch", vi.fn().mockRejectedValue(new TypeError("offline")));
        await exportList(link, event);
        expect(status.textContent?.trim()).toBe("The server did not answer.");
    });

    it("reads a refusal as JSON, and never a whole page", () => {
        expect(failureText('{"error": "The page is too old."}', 403)).toBe("The page is too old.");
        expect(failureText("<p>" + "x".repeat(500) + "</p>", 500)).toBe("The server could not do this.");
        expect(failureText("", 500)).toBe("The server could not do this.");
    });
});

/**
 * Choosing an episode draws the list again with the file's new answer, so the focus goes back to the
 * same file's first list rather than to the page.
 */
describe("A file's list after its answer is drawn", () => {
    it("takes the focus back on the same file", () => {
        const vals = (/** @type {number} */ entry) => ` hx-vals="${attribute({service: "themoviedb", order: "aired:", entry_id: entry})}"`;
        document.body.innerHTML = `<div class="modal-backdrop" id="episode-compare-modal"><div class="modal-body" id="episode-compare-body">
            <div class="eo-answer">${choice("auto", [{value: "auto", label: "Automatic"}], vals(5))}</div>
            <div class="eo-answer">${choice("8", [{value: "8", label: "S01E08"}], vals(7))}</div></div></div>`;
        initComboboxAuto();
        const asked = document.createElement("div");
        asked.className = "eo-choice";
        asked.setAttribute("hx-vals", JSON.stringify({service: "themoviedb", order: "aired:", entry_id: 7}));

        document.getElementById("episode-compare-body")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {requestConfig: {elt: asked}}}));

        expect(document.activeElement).toBe(document.querySelectorAll(".eo-choice .combobox-input")[1]);
    });
});
