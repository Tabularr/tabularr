/**
 * Tests for episode-compare.js, the side by side list: the filter by fit and a list's choices.
 *
 * Mirrors: web/assets/js/app/episode-compare.js
 */
import {afterEach, describe, expect, it, vi} from "vitest";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {addEpisode, exportList, failureText, fillChoices, filterRows, showChoices, showFailure} from "app/episode-compare";
import {toast} from "app/toast";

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

    /**
     * A file's list as the view draws it, a combo box host.
     *
     * @param {Array<[string, string]>} options value and label
     * @param {string} value
     * @param {string} [attributes]
     */
    const list = (options, value, attributes = 'class="eo-choice"') => `<div ${attributes} data-combo='${JSON.stringify({
        options: options.map(([optionValue, label]) => ({value: optionValue, label})), value, name: "provider_ids[]", searchable: true, searchAbove: 10,
    })}'></div>`;
    /** The order's episodes, those another file holds in their group. @param {Array<[string, string]>} free @param {Array<[string, string]>} [held] */
    const freeEpisodes = (free, held = []) => `<div id="eo-free" hidden data-eo-free='${JSON.stringify([
        ...free.map(([value, label]) => ({value, label})),
        ...held.map(([value, label]) => ({value, label, group: "Held by Another File"})),
    ])}'></div>`;
    /** @param {Element | null | undefined} host @returns {string[]} */
    const values = (host) => (getComboboxFromElement(host)?.getOptions() ?? []).map((option) => option.value);
    const hosts = () => /** @type {HTMLElement[]} */ ([...document.querySelectorAll(".eo-choice")]);

    it("adds the free episodes to a list once, when it is opened", () => {
        document.body.innerHTML = list([["auto", "Automatic"], ["7", "S01E07"]], "auto") + freeEpisodes([["7", "S01E07"], ["8", "S01E08"]]);
        initComboboxAuto();
        const [host] = hosts();

        fillChoices(host);
        fillChoices(host);

        expect(values(host)).toEqual(["auto", "7", "8"]);
        expect(document.querySelector("select")).toBeNull();
    });

    it("keeps the episodes another file holds in their group, and no empty group", () => {
        const held = (/** @type {string} */ value) => {
            document.body.innerHTML = list([["auto", "Automatic"], ["7", "S01E07"]], "auto") + freeEpisodes([["8", "S01E08"]], [[value, "S01E09"]]);
            initComboboxAuto();
            const [host] = hosts();
            fillChoices(host);
            return (getComboboxFromElement(host)?.getOptions() ?? []).map((option) => `${option.value} ${option.group ?? ""}`.trim());
        };

        expect(held("9")).toEqual(["auto", "7", "8", "9 Held by Another File"]);
        expect(held("7")).toEqual(["auto", "7", "8"]);
    });

    it("fills a list when its text box takes the focus, before it opens", () => {
        document.body.innerHTML = list([["auto", "Automatic"]], "auto") + freeEpisodes([["8", "S01E08"]]);
        initComboboxAuto();
        const [host] = hosts();

        /** @type {HTMLInputElement} */ (host.querySelector("input.combobox-input")).focus();

        expect(values(host)).toEqual(["auto", "8"]);
    });

    it("puts the list of a sure match in the place of its episode", () => {
        const process = vi.fn();
        vi.stubGlobal("htmx", {process});
        document.body.innerHTML = `
            <table><tbody><tr><td><span>S01E01 <button>Change</button></span><template>${list([["auto", "Automatic"]], "auto")}</template></td></tr></tbody></table>
            ${freeEpisodes([["8", "S01E08"]])}`;
        const cell = document.querySelector("td");

        showChoices(/** @type {HTMLElement} */ (document.querySelector("button")));

        const host = cell?.querySelector(".eo-choice");
        expect([...(cell?.children ?? [])].map((child) => child.className)).toEqual(["eo-choice combo-initialized"]);
        expect(document.activeElement).toBe(host?.querySelector("input.combobox-input"));
        expect(process).toHaveBeenCalledWith(cell);
        expect(cell?.classList.contains("eo-episode--choice")).toBe(true);
        expect(values(host)).toEqual(["auto", "8"]);
    });

    it("leaves out of a file's list the episodes its other lists have chosen", () => {
        document.body.innerHTML = `
            <div class="eo-answer">
                ${list([["auto", "Automatic"], ["7", "S01E07"]], "7")}
                ${list([["", "Remove This Episode"], ["8", "S01E08"]], "8")}
            </div>
            ${freeEpisodes([["9", "S01E09"]], [["7", "S01E07 (S01E07)"], ["8", "S01E08 (S01E07)"]])}`;
        initComboboxAuto();
        const [first, second] = hosts();

        fillChoices(first);
        fillChoices(second);

        expect(values(first)).toEqual(["auto", "7", "9"]);
        expect(values(second)).toEqual(["", "8", "9"]);
        expect(getComboboxFromElement(first)?.getValue()).toBe("7");
    });

    it("puts a further list in the place of Add an Episode, with the episodes the file's lists have not chosen", () => {
        const process = vi.fn();
        vi.stubGlobal("htmx", {process});
        document.body.innerHTML = `
            <div class="eo-answer">
                ${list([["auto", "Automatic"], ["7", "S01E07"]], "7")}
                <button class="eo-add">Add an Episode</button><template>${list([["", "Choose an Episode"]], "")}</template>
            </div>
            ${freeEpisodes([["8", "S01E08"]], [["7", "S01E07 (S01E07)"]])}`;
        initComboboxAuto();
        const answer = document.querySelector(".eo-answer");

        addEpisode(/** @type {HTMLElement} */ (document.querySelector(".eo-add")));

        const lists = hosts();
        expect([...(answer?.children ?? [])].map((child) => child.matches(".eo-choice"))).toEqual([true, true]);
        expect(document.activeElement).toBe(lists[1].querySelector("input.combobox-input"));
        expect(process).toHaveBeenCalledWith(lists[1]);
        expect(values(lists[1])).toEqual(["", "8"]);
        expect(lists[1].querySelector("input[type='hidden']")?.getAttribute("name")).toBe("provider_ids[]");
    });

    /** The dialog with an answer's list and the order's, both with a choice the server drew. */
    const dialog = () => {
        document.body.innerHTML = `
            <div id="episode-compare-modal"><div class="modal-body">
                <div id="eo-order-pick" data-combo='${JSON.stringify({name: "pick", value: "a", options: [{value: "a", label: "Aired"}, {value: "b", label: "Absolute"}]})}'></div>
                <a href="/ui/title/1/episode-compare.csv" download="episodes-1.csv">Export Table as CSV</a>
                <div class="inline-status" id="episode-compare-status" role="alert"></div>
                ${list([["auto", "Automatic"], ["7", "S01E07"], ["8", "S01E08"]], "7")}
                <button id="clear-choices">Clear My Choices</button>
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
        const [choice] = hosts();
        getComboboxFromElement(choice)?.setValue("8", true);

        fail(choice, 400, '<div class="empty-state" role="alert"><i></i> The provider lists no such episode of this series.</div>');

        expect(getComboboxFromElement(choice)?.getValue()).toBe("7");
        expect(status.textContent?.trim()).toBe("The provider lists no such episode of this series.");
        expect(status.classList.contains("inline-status--error")).toBe(true);
    });

    it("says so for the order's list, Clear My Choices, and a server that does not answer", () => {
        const status = dialog();
        const order = /** @type {HTMLElement} */ (document.querySelector("#eo-order-pick"));
        getComboboxFromElement(order)?.setValue("b", true);
        fail(order, 0, "", "htmx:sendError");
        expect([getComboboxFromElement(order)?.getValue(), status.textContent?.trim()]).toEqual(["a", "The server did not answer."]);

        fail(document.querySelector("#clear-choices"), 500, "<p>The episodes could not be read.</p>");
        expect(status.textContent?.trim()).toBe("The episodes could not be read.");

        document.querySelector("#clear-choices")?.dispatchEvent(new CustomEvent("htmx:beforeRequest", {
            bubbles: true, detail: {elt: document.querySelector("#clear-choices")},
        }));
        expect(status.textContent).toBe("");
        fail(order, 401);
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
