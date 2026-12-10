/**
 * Tests the shared icon picker shell and provider profiles.
 *
 * Mirrors: web/assets/js/app/icon-picker.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {initIconPicker} from "app/icon-picker";

describe("shared icon picker", () => {
    let trigger;
    let input;
    let quickRoot;
    let destroy;

    beforeEach(() => {
        document.body.innerHTML = '<button id="trigger"><span data-icon-picker-preview></span></button>'
            + '<input id="value" type="hidden"><div id="quick"></div>';
        trigger = document.getElementById("trigger");
        input = document.getElementById("value");
        quickRoot = document.getElementById("quick");
    });

    afterEach(() => {
        destroy?.();
        vi.useRealTimers();
        vi.restoreAllMocks();
        document.body.innerHTML = "";
    });

    function initialize(profile = "font-awesome-solid", allowEmpty = true, onCommit = undefined) {
        destroy = initIconPicker({
            trigger,
            valueInput: input,
            profile,
            inlineQuickPickRoot: profile === "font-awesome-solid" ? quickRoot : null,
            allowEmpty,
            onCommit,
            renderTrigger: (spec) => '<span class="rendered">' + spec + "</span>",
        });
    }

    function open() {
        trigger.click();
        const panel = document.querySelector(".icon-picker-panel");
        expect(panel).not.toBeNull();
        expect(panel.hidden).toBe(false);
        return panel;
    }

    /**
     * One answer from the icon proxy's search, carrying the catalog-state header.
     *
     * The header is the only thing that tells an empty search from a catalog the proxy
     * could not ask, so a mock without one hides the branch this module has for it.
     */
    function catalogAnswer(body, catalog = "reachable") {
        return {
            ok: true,
            headers: {get: (name) => (name === "X-Icon-Catalog" ? catalog : null)},
            json: async () => body,
        };
    }

    /** Returns an icon response with independent catalog state and SVG availability. */
    function previewAnswer(ok = true, body = '<svg xmlns="http://www.w3.org/2000/svg"></svg>', catalog = "reachable") {
        return {
            ok,
            headers: {get: (name) => (name === "X-Icon-Catalog" ? catalog : null)},
            text: async () => body,
        };
    }

    /** Runs the Icon library search and returns the panel it rendered into. */
    async function searchIconLibrary(term) {
        initialize("style");
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = term;
        search.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(300);
        await Promise.resolve();
        return panel;
    }

    it("previews the long Font Awesome prefix as a local solid glyph", () => {
        input.value = "fa-solid-film";
        destroy = initIconPicker({trigger, valueInput: input, profile: "style"});
        expect(trigger.querySelector("[data-icon-picker-preview]").innerHTML)
            .toBe('<i class="fa-solid fa-film" aria-hidden="true"></i>');
        const panel = open();
        panel.querySelector(".icon-picker-advanced-input").value = "fa-solid-film";
        panel.querySelector(".icon-picker-advanced-apply").click();
        expect(panel.hidden).toBe(true);
        expect(input.value).toBe("fa-solid-film");
    });

    it("renders the existing 18 quick icons and an optional clear choice", () => {
        trigger.classList.add("icon-picker-more");
        input.value = "fa-film";
        initialize();

        expect(quickRoot.querySelectorAll("[data-icon-picker-quick]")).toHaveLength(18);
        expect(quickRoot.querySelector('[data-icon-picker-quick="fa-film"]').classList).toContain("is-selected");
        expect(quickRoot.querySelector("[data-icon-picker-clear]")).toBeNull();
        const clear = trigger.nextElementSibling;
        expect(clear.getAttribute("data-icon-picker-clear")).toBe("");
        expect(clear.hidden).toBe(false);
        expect(clear.textContent).toContain("No Icon");
        expect(trigger.getAttribute("aria-label")).toContain("More icons");

        quickRoot.querySelector('[data-icon-picker-quick="fa-camera"]').click();
        expect(input.value).toBe("fa-camera");
        expect(quickRoot.querySelector('[data-icon-picker-quick="fa-camera"]').classList).toContain("is-selected");
        expect(clear.hidden).toBe(false);

        clear.click();
        expect(input.value).toBe("");
        expect(clear.hidden).toBe(true);
    });

    it("hides No Icon until a choice is selected", () => {
        initialize();
        const clear = trigger.nextElementSibling;
        expect(clear.hasAttribute("data-icon-picker-clear")).toBe(true);
        expect(clear.hidden).toBe(true);

        quickRoot.querySelector('[data-icon-picker-quick="fa-star"]').click();
        expect(clear.hidden).toBe(false);
    });

    it("clears a style icon from inside the picker", () => {
        input.value = "fa-film";
        initialize("style");

        const panel = open();
        const clear = panel.querySelector("[data-icon-picker-panel-clear]");
        expect(clear).not.toBeNull();
        expect(clear.hidden).toBe(false);

        clear.click();
        expect(input.value).toBe("");
        expect(panel.hidden).toBe(true);
        expect(trigger.classList.contains("is-selected")).toBe(false);

        trigger.click();
        expect(clear.hidden).toBe(true);
    });

    /**
     * Category headings earn their place across a hundred icons and read as
     * clutter across a handful. Recent survives the flattening. It is a
     * different kind of group, not a category.
     */
    it("renders Recommended as one flat grid by default", () => {
        initialize();
        const panel = open();

        const headings = Array.from(panel.querySelectorAll(".icon-picker-section h3"), (h3) => h3.textContent);
        expect(headings.filter((label) => label !== "Recent")).toEqual([]);
        expect(Array.from(panel.querySelectorAll(".icon-picker-grid"))
            .filter((grid) => grid.closest(".icon-picker-section") === null)).toHaveLength(1);
        expect(panel.querySelectorAll(".icon-search-item").length).toBeGreaterThan(90);
    });

    it("keeps Recent as its own group above the ungrouped recommended icons", () => {
        initialize();
        quickRoot.querySelector('[data-icon-picker-quick="fa-camera"]').click();

        const panel = open();
        const headings = Array.from(panel.querySelectorAll(".icon-picker-section h3"), (h3) => h3.textContent);
        expect(headings).toEqual(["Recent"]);
        expect(panel.querySelector('[data-spec="fa-camera"]')).not.toBeNull();
        expect(Array.from(panel.querySelectorAll(".icon-picker-grid"))
            .filter((grid) => grid.closest(".icon-picker-section") === null)).toHaveLength(1);
    });

    it("opens a populated, glyph-only Recommended gallery", () => {
        initialize();
        const panel = open();

        expect(panel.querySelector('[data-icon-picker-tab="recommended"]').classList).toContain("is-active");
        expect(panel.querySelectorAll(".icon-search-item").length).toBeGreaterThan(90);
        expect(panel.querySelector(".icon-search-item-label")).toBeNull();
        expect(panel.querySelector(".icon-search-item").hasAttribute("data-tooltip")).toBe(true);
    });

    it("searches all bundled solid icons and commits a non-quick choice", () => {
        const onCommit = vi.fn();
        initialize("font-awesome-solid", false, onCommit);
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="all"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "hands american sign language";
        search.dispatchEvent(new Event("input", {bubbles: true}));

        const result = panel.querySelector('[data-spec="fa-hands-asl-interpreting"]');
        expect(result).not.toBeNull();
        result.click();
        expect(input.value).toBe("fa-hands-asl-interpreting");
        expect(onCommit).toHaveBeenCalledWith("fa-hands-asl-interpreting");
        expect(panel.hidden).toBe(true);
    });

    it("shows every bundled icon with valid grouped semantics", () => {
        initialize();
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="all"]').click();

        expect(panel.getAttribute("role")).toBe("dialog");
        expect(panel.getAttribute("aria-label")).toBe("Choose an icon");
        expect(panel.querySelectorAll(".icon-search-item")).toHaveLength(1389);
        expect(panel.querySelector(".icon-picker-result-hint")).toBeNull();
        expect(panel.querySelector('.icon-search-results > [role="group"]')).not.toBeNull();

        // Headings and sections cannot live inside a listbox, so no part of the
        // results claims listbox/option/combobox semantics.
        expect(panel.querySelector('[role="listbox"]')).toBeNull();
        expect(panel.querySelector('[role="option"]')).toBeNull();
        expect(panel.querySelector('[role="combobox"]')).toBeNull();
        expect(panel.querySelector(".icon-search-input-row .search-field-input").getAttribute("aria-label"))
            .toBe("Search icons");

        destroy?.();
        destroy = initIconPicker({
            trigger,
            valueInput: input,
            profile: "font-awesome-solid",
            inlineQuickPickRoot: quickRoot,
            groupResults: true,
            allowEmpty: true,
        });
        const grouped = open();
        grouped.querySelector('[data-icon-picker-tab="recommended"]').click();
        const sections = Array.from(grouped.querySelectorAll('.icon-picker-section[role="group"]'));
        const category = sections.find((section) => section.querySelector("h3")?.textContent !== "Recent");
        expect(category).not.toBeUndefined();
        const heading = category.querySelector("h3");
        expect(category.getAttribute("aria-labelledby")).toBe(heading.id);
        expect(heading.id).not.toBe("");
    });

    it("keeps manual codes under Advanced and validates the limited profile", () => {
        initialize();
        const panel = open();
        panel.querySelector(".icon-picker-advanced").open = true;
        const advanced = panel.querySelector(".icon-picker-advanced-input");
        advanced.value = "solar-wi-fi-low-bold";
        panel.querySelector(".icon-picker-advanced-apply").click();

        expect(input.value).toBe("");
        expect(panel.querySelector(".icon-picker-advanced-error").hidden).toBe(false);

        advanced.value = "fa-shield";
        panel.querySelector(".icon-picker-advanced-apply").click();
        expect(input.value).toBe("fa-shield");
    });

    it("draws the manual code field as the input every other field uses, beside a button of its height", () => {
        initialize("style");
        const panel = open();
        const advanced = panel.querySelector(".icon-picker-advanced-input");
        expect(advanced.classList.contains("control")).toBe(true);
        expect([...advanced.classList].some((name) => name.startsWith("control--"))).toBe(false);
        expect([...panel.querySelector(".icon-picker-advanced-apply").classList].some((name) => name.startsWith("btn--sm"))).toBe(false);
    });

    it("offers Recommended, Automatic, Symbols, and Icon library in the style profile", () => {
        initialize("style");
        const panel = open();
        expect(Array.from(panel.querySelectorAll("[data-icon-picker-tab]")).map((tab) => tab.textContent))
            .toEqual(["Recommended", "Automatic", "Symbols", "Icon library"]);

        panel.querySelector('[data-icon-picker-tab="utf"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "arrow";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(panel.querySelector('[data-spec^="utf:"]')).not.toBeNull();
    });

    it("offers the icons a value picks on the Automatic tab, and finds one by name", () => {
        initialize("style");
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="automatic"]').click();
        const specs = () => Array.from(panel.querySelectorAll("[data-spec]")).map((item) => item.dataset.spec);
        expect(specs()).toEqual(["auto:language-flag", "auto:country-flag", "auto:file-type"]);
        expect(panel.querySelectorAll('[data-spec="auto:language-flag"] img')).toHaveLength(4);

        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "two-letter country";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(specs()).toEqual(["auto:country-flag"]);
        panel.querySelector('[data-spec="auto:country-flag"]').click();
        expect(input.value).toBe("auto:country-flag");
    });

    it("validates every supported advanced style format and rejects garbage", () => {
        initialize("style");
        const accepted = ["auto:language-flag", "utf:★", "sh-folder", "fa-shield", "solar-wi-fi-low-bold"];
        for (const spec of accepted) {
            const panel = open();
            const advanced = panel.querySelector(".icon-picker-advanced-input");
            advanced.value = spec;
            panel.querySelector(".icon-picker-advanced-apply").click();
            expect(input.value).toBe(spec);
        }

        const panel = open();
        const advanced = panel.querySelector(".icon-picker-advanced-input");
        advanced.value = "anything goes!";
        panel.querySelector(".icon-picker-advanced-apply").click();
        expect(panel.hidden).toBe(false);
        expect(panel.querySelector(".icon-picker-advanced-error").hidden).toBe(false);
    });

    it("rejects a trailing -#hex in Advanced with a color-control message", () => {
        initialize();
        const panel = open();
        panel.querySelector(".icon-picker-advanced").open = true;
        const advanced = panel.querySelector(".icon-picker-advanced-input");
        advanced.value = "fa-star-#ff6600";
        panel.querySelector(".icon-picker-advanced-apply").click();

        expect(input.value).toBe("");
        expect(panel.hidden).toBe(false);
        expect(panel.querySelector(".icon-picker-advanced-error").hidden).toBe(false);
        expect(panel.querySelector(".icon-picker-advanced-error").textContent)
            .toContain("color control");
    });

    it("rejects other icon families on the Font Awesome-only profile", () => {
        initialize();
        const panel = open();
        panel.querySelector(".icon-picker-advanced").open = true;
        const advanced = panel.querySelector(".icon-picker-advanced-input");
        advanced.value = "md-home";
        panel.querySelector(".icon-picker-advanced-apply").click();

        expect(input.value).toBe("");
        expect(panel.querySelector(".icon-picker-advanced-error").textContent)
            .toContain("style preset builder");
    });

    it("shows the shared placeholder once a rendered icon is cleared", () => {
        input.value = "fa-film";
        destroy = initIconPicker({
            trigger,
            valueInput: input,
            profile: "style",
            allowEmpty: true,
            renderTrigger: (spec) => (spec === "" ? "" : '<i class="fa-solid ' + spec + '"></i>'),
        });
        const preview = trigger.querySelector("[data-icon-picker-preview]");
        expect(preview.querySelector("i")).not.toBeNull();

        input.value = "";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        expect(preview.querySelector(".icon-picker-empty-glyph")).not.toBeNull();
        expect(preview.textContent).toBe("◇");
    });

    it("clears a style icon that still carried a retired color suffix", () => {
        input.value = "fa-star-#ff0000";
        initialize("style");
        const panel = open();
        panel.querySelector(".icon-picker-advanced-input").value = "";
        panel.querySelector(".icon-picker-advanced-apply").click();
        expect(input.value).toBe("");
    });

    it("debounces Iconify search and commits after the provider responds", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => String(url).startsWith("/ui/icons/search") ? catalogAnswer({
            icons: ["solar:wifi-router-round", ...Array.from(
                {length: 255},
                (_, index) => "solar:fixture-" + index,
            )],
        }) : previewAnswer());
        initialize("style");
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "wifi";
        search.dispatchEvent(new Event("input", {bubbles: true}));

        await vi.advanceTimersByTimeAsync(300);
        await Promise.resolve();
        const result = panel.querySelector('[data-spec="solar-wifi-router-round"]');
        expect(result).not.toBeNull();
        expect(panel.querySelector(".icon-picker-result-hint").textContent).toContain("More results are available");
        result.click();
        expect(input.value).toBe("solar-wifi-router-round");
        vi.useRealTimers();
    });

    it("says an unreachable catalog is unreachable rather than empty", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockResolvedValue(
            catalogAnswer({icons: [], total: 0}, "unreachable"),
        );

        const panel = await searchIconLibrary("wifi");

        const empty = panel.querySelector(".empty-state").textContent;
        expect(empty).toContain("The icon library is unreachable");
        expect(empty).toContain("Recommended and Symbols");
        expect(empty).not.toContain("No icons found");
        vi.useRealTimers();
    });

    it("says an empty search is empty when the catalog answered", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockResolvedValue(catalogAnswer({icons: [], total: 0}));

        const panel = await searchIconLibrary("wifi");

        expect(panel.querySelector(".empty-state").textContent).toBe("No icons found.");
        vi.useRealTimers();
    });

    it("warns when an unreachable cached search has no preview SVG", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => (
            String(url).startsWith("/ui/icons/search")
                ? catalogAnswer({icons: ["solar:wifi-router-round"]}, "unreachable")
                : previewAnswer(false, "Icon catalog unreachable.", "unreachable")
        ));

        const panel = await searchIconLibrary("wifi");

        expect(panel.querySelector('[data-spec="solar-wifi-router-round"]')).not.toBeNull();
        expect(panel.querySelector(".icon-picker-result-hint").textContent)
            .toContain("cannot be drawn without an internet connection");
        vi.useRealTimers();
    });

    it("checks one preview when a cached search reports a reachable catalog", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => (
            String(url).startsWith("/ui/icons/search")
                ? catalogAnswer({icons: ["solar:wifi-router-round"]})
                : previewAnswer(false, "Icon catalog unreachable.", "unreachable")
        ));

        const panel = await searchIconLibrary("wifi");

        expect(panel.querySelector('[data-spec="solar-wifi-router-round"]')).not.toBeNull();
        expect(panel.querySelector(".icon-picker-result-hint").textContent)
            .toContain("cannot be drawn without an internet connection");
        vi.useRealTimers();
    });

    it("says nothing about the network when the drawings are there", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => (
            String(url).startsWith("/ui/icons/search")
                ? catalogAnswer({icons: ["solar:wifi-router-round"]})
                : previewAnswer()
        ));

        const panel = await searchIconLibrary("wifi");

        expect(panel.querySelector(".icon-picker-result-hint")).toBeNull();
        vi.useRealTimers();
    });

    it("keeps the hint absent when all cached previews draw despite an unreachable catalog", async () => {
        vi.useFakeTimers();
        const icons = Array.from({length: 53}, (_, index) => "solar:cached-" + index);
        const fetchMock = vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => (
            String(url).startsWith("/ui/icons/search")
                ? catalogAnswer({icons}, "unreachable")
                : previewAnswer(true, '<svg xmlns="http://www.w3.org/2000/svg"></svg>', "unreachable")
        ));

        const panel = await searchIconLibrary("cached");

        expect(panel.querySelectorAll(".style-deco-icon")).toHaveLength(53);
        expect(panel.querySelector(".icon-picker-result-hint")).toBeNull();
        expect(fetchMock).toHaveBeenCalledWith("/ui/icons/iconify/solar/cached-0", expect.any(Object));
    });

    it.each([
        [false, "No such icon."],
        [true, ""],
        [true, "Not an SVG."],
    ])("shows the hint when a cached preview fails with status %s and body %s", async (ok, body) => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => (
            String(url).startsWith("/ui/icons/search")
                ? catalogAnswer({icons: ["solar:cached"]})
                : previewAnswer(ok, body)
        ));

        const panel = await searchIconLibrary("cached");

        expect(panel.querySelector('[data-spec="solar-cached"]')).not.toBeNull();
        expect(panel.querySelector(".icon-picker-result-hint")?.textContent)
            .toBe("These icons were found earlier and cannot be drawn without an internet connection.");
    });

    it("replaces a failed cached preview with the unreachable search text when no results remain", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
            if (!String(url).startsWith("/ui/icons/search")) {
                return previewAnswer(false, "No such icon.");
            }
            return String(url).includes("query=cached")
                ? catalogAnswer({icons: ["solar:cached"]})
                : catalogAnswer({icons: [], total: 0}, "unreachable");
        });
        const panel = await searchIconLibrary("cached");
        expect(panel.querySelector(".icon-picker-result-hint")?.textContent)
            .toBe("These icons were found earlier and cannot be drawn without an internet connection.");

        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "missing";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(300);

        expect(panel.querySelector(".empty-state").textContent)
            .toBe("The icon library is unreachable, so there is nothing to search. "
                + "Recommended and Symbols work without an internet connection.");
        expect(panel.querySelector(".icon-picker-result-hint")).toBeNull();
        expect(panel.querySelector(".style-deco-icon")).toBeNull();
    });

    it("names the internet only on the Icon library tab", () => {
        initialize("style");
        const panel = open();

        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        expect(panel.querySelector(".icon-search-results").textContent)
            .toContain("fetched from the internet");

        panel.querySelector('[data-icon-picker-tab="recommended"]').click();
        expect(panel.querySelector(".icon-search-results").textContent).not.toContain("internet");

        panel.querySelector('[data-icon-picker-tab="utf"]').click();
        expect(panel.querySelector(".icon-search-results").textContent).not.toContain("internet");
    });

    it("owns Escape before competing document handlers and restores trigger focus", () => {
        const competingHandler = vi.fn();
        document.addEventListener("keydown", competingHandler, true);
        initialize();
        const panel = open();
        panel.querySelector(".icon-search-input-row .search-field-input").dispatchEvent(
            new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}),
        );

        expect(competingHandler).not.toHaveBeenCalled();
        expect(panel.hidden).toBe(true);
        expect(document.activeElement).toBe(trigger);
        document.removeEventListener("keydown", competingHandler, true);
    });

    it("returns focus to the trigger before the panel is hidden", () => {
        initialize();
        const panel = open();
        // Hiding the element that holds focus makes the browser reset focus to
        // <body> on its own, and that reset can outlive a focus() issued after
        // it. So the restore has to happen while the panel is still shown.
        const hiddenWhenFocused = [];
        vi.spyOn(trigger, "focus").mockImplementation(() => hiddenWhenFocused.push(panel.hidden));

        panel.querySelector(".icon-search-input-row .search-field-input").dispatchEvent(
            new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}),
        );

        expect(hiddenWhenFocused).toEqual([false]);
    });

    it("leaves native Enter behavior alone outside search and result items", () => {
        initialize();
        const panel = open();
        for (const target of [
            panel.querySelector('[data-icon-picker-tab="recommended"]'),
            panel.querySelector(".icon-picker-advanced summary"),
            panel.querySelector(".icon-picker-advanced-apply"),
        ]) {
            const event = new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true});
            target.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }
    });

    it("supports keyboard selection, outside close, and destroy cleanup", () => {
        initialize();
        const panel = open();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", bubbles: true, cancelable: true}));
        const focused = document.activeElement;
        expect(focused.classList).toContain("icon-search-item");
        focused.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true}));
        expect(input.value.startsWith("fa-")).toBe(true);

        trigger.click();
        document.body.dispatchEvent(new MouseEvent("pointerdown", {bubbles: true}));
        document.body.dispatchEvent(new MouseEvent("click", {bubbles: true, detail: 1}));
        expect(panel.hidden).toBe(true);

        destroy();
        destroy = null;
        expect(document.querySelector(".icon-picker-panel")).toBeNull();
        trigger.click();
        expect(document.querySelector(".icon-picker-panel")).toBeNull();
    });

    it("remembers the selected tab and its query when reopened", () => {
        initialize();
        const panel = open();
        panel.querySelector('[data-icon-picker-tab="all"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "shield";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        trigger.click();
        trigger.click();

        expect(panel.querySelector('[data-icon-picker-tab="all"]').classList).toContain("is-active");
        expect(panel.querySelector(".icon-search-input-row .search-field-input").value).toBe("shield");
    });
});

describe("icon search by what an icon shows", () => {
    let trigger;
    let input;
    let destroy;

    beforeEach(() => {
        document.body.innerHTML = '<button id="trigger"><span data-icon-picker-preview></span></button>'
            + '<input id="value" type="hidden"><div id="quick"></div>';
        trigger = document.getElementById("trigger");
        input = document.getElementById("value");
    });

    afterEach(() => {
        destroy?.();
        destroy = null;
        vi.useRealTimers();
        vi.restoreAllMocks();
        document.body.innerHTML = "";
    });

    /**
     * Types one word into one tab of a fresh picker and returns the specs it shows, in order.
     *
     * The Title Tags dialogs use the Font Awesome profile, with Recommended and All icons, and
     * the style builder uses the style profile, with Recommended, Automatic, and Symbols.
     */
    function searchTab(profile, tab, word) {
        destroy?.();
        destroy = initIconPicker({
            trigger,
            valueInput: input,
            profile,
            inlineQuickPickRoot: profile === "font-awesome-solid" ? document.getElementById("quick") : null,
        });
        trigger.click();
        const panel = document.querySelector(".icon-picker-panel");
        panel.querySelector('[data-icon-picker-tab="' + tab + '"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = word;
        search.dispatchEvent(new Event("input", {bubbles: true}));
        const specs = Array.from(panel.querySelectorAll(".icon-search-results [data-spec]"))
            .map((item) => item.getAttribute("data-spec"));
        trigger.click();
        return specs;
    }

    it.each([
        ["block", "fa-ban", ["fa-cube", "fa-cubes", "fa-square", "fa-stop", "fa-shield"]],
        ["film", "fa-film", ["fa-clapperboard", "fa-video", "fa-ticket"]],
        ["trash", "fa-trash", ["fa-trash-can", "fa-dumpster", "fa-recycle"]],
        ["person", "fa-person", ["fa-user", "fa-users", "fa-child"]],
        ["warning", "fa-triangle-exclamation", ["fa-circle-exclamation", "fa-bell", "fa-skull-crossbones"]],
    ])("finds icons that show %s in All icons", (word, first, fitting) => {
        const specs = searchTab("font-awesome-solid", "all", word);
        expect(specs[0]).toBe(first);
        for (const spec of fitting) {
            expect(specs, spec).toContain(spec);
        }
        expect(specs.length).toBeGreaterThanOrEqual(12);
    });

    it.each([
        ["block", "█", ["◼", "⛔", "🚫", "📦"]],
        ["film", "🎬", ["🎥", "📷", "📀", "▶"]],
        ["trash", "🗑", ["⌫", "❌"]],
        ["person", "👤", ["👥", "🗣"]],
        ["warning", "⚠", ["❗", "☢", "☠"]],
    ])("finds symbols that show %s in Symbols", (word, first, fitting) => {
        const specs = searchTab("style", "utf", word).map((spec) => spec.slice(4));
        expect(specs[0]).toBe(first);
        for (const glyph of fitting) {
            expect(specs, glyph).toContain(glyph);
        }
    });

    it.each([
        ["block", ["fa-shield", "fa-box-archive"]],
        ["film", ["fa-film", "fa-video", "fa-camera"]],
        ["person", ["fa-user", "fa-users", "fa-user-group", "fa-face-smile"]],
        ["warning", ["fa-triangle-exclamation"]],
    ])("finds icons that show %s in Recommended from both kinds of picker", (word, fitting) => {
        for (const profile of ["font-awesome-solid", "style"]) {
            const specs = searchTab(profile, "recommended", word);
            expect(specs[0], profile).toBe(fitting[0]);
            for (const spec of fitting) {
                expect(specs, profile + " " + spec).toContain(spec);
            }
        }
    });

    it("finds a Recommended group by its name, but never through a synonym", () => {
        const people = searchTab("font-awesome-solid", "recommended", "people");
        expect(people).toContain("fa-envelope");
        const person = searchTab("font-awesome-solid", "recommended", "person");
        expect(person).not.toContain("fa-envelope");
        expect(person).not.toContain("fa-bell");
    });

    it.each(["trash", "warning", "block", "person", "film"])(
        "finds in Recommended every icon of its own that All icons finds for %s, through Font Awesome's search terms",
        (word) => {
            const recommended = new Set(searchTab("font-awesome-solid", "recommended", ""));
            const inAll = searchTab("font-awesome-solid", "all", word).filter((spec) => recommended.has(spec));
            const found = searchTab("font-awesome-solid", "recommended", word);
            expect(found).toEqual(expect.arrayContaining(inAll));
            if (inAll.length > 0) {
                expect(found[0]).toBe(inAll[0]);
            }
        },
    );

    it("finds the bell for warning in Recommended, whose Font Awesome terms hold alert", () => {
        const found = searchTab("font-awesome-solid", "recommended", "warning");
        expect(found[0]).toBe("fa-triangle-exclamation");
        expect(found).toContain("fa-bell");
    });

    it("shows no trash can in Recommended, because none of its icons shows one", () => {
        expect(searchTab("font-awesome-solid", "recommended", "trash")).toEqual([]);
    });

    it("finds an automatic icon by its own words and by a synonym", () => {
        expect(searchTab("style", "automatic", "country")[0]).toBe("auto:country-flag");
        expect(searchTab("style", "automatic", "nation")).toEqual(["auto:country-flag"]);
        expect(searchTab("style", "automatic", "flag")).toEqual(["auto:language-flag", "auto:country-flag"]);
        expect(searchTab("style", "automatic", "extension")).toEqual(["auto:file-type"]);
    });

    it("ranks a name match first, then the icon's own search words, then a synonym", () => {
        const specs = searchTab("font-awesome-solid", "all", "film");
        const at = (spec) => {
            const index = specs.indexOf(spec);
            expect(index, spec).toBeGreaterThanOrEqual(0);
            return index;
        };
        // fa-film is the name itself, fa-photo-film holds it as a word of its name, the
        // clapperboard and the video camera list it among their own search terms, and the
        // ticket lists only "movie", a synonym Tabularr keeps for film.
        expect(at("fa-film")).toBe(0);
        expect(at("fa-photo-film")).toBeLessThan(at("fa-clapperboard"));
        expect(at("fa-clapperboard")).toBeLessThan(at("fa-ticket"));
        expect(at("fa-video")).toBeLessThan(at("fa-ticket"));

        // The warning sign is labeled warning, the exclamation mark lists it among its own
        // words, and the bell is found only through alert, a synonym for warning.
        const symbols = searchTab("style", "utf", "warning").map((spec) => spec.slice(4));
        expect(symbols.indexOf("⚠")).toBe(0);
        expect(symbols.indexOf("❗")).toBeGreaterThan(0);
        const icons = searchTab("font-awesome-solid", "all", "warning");
        expect(icons.indexOf("fa-circle-exclamation")).toBeLessThan(icons.indexOf("fa-bell"));

        // Person is the whole name of fa-person and only the start of the personal computer's.
        expect(searchTab("style", "utf", "person").map((spec) => spec.slice(4))[0]).toBe("👤");
    });

    it("searches the icon library for synonyms too when the word finds few icons, and says so", async () => {
        vi.useFakeTimers();
        const asked = [];
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
            const address = String(url);
            if (!address.startsWith("/ui/icons/search")) {
                return {ok: true, headers: {get: () => null}, text: async () => "<svg></svg>"};
            }
            const query = new URL(address, "http://localhost").searchParams.get("query");
            asked.push(query);
            const icons = query === "block" ? ["mdi:block-helper"] : ["mdi:" + query, "tabler:" + query];
            return {ok: true, headers: {get: (name) => (name === "X-Icon-Catalog" ? "reachable" : null)}, json: async () => ({icons})};
        });

        destroy = initIconPicker({trigger, valueInput: input, profile: "style"});
        trigger.click();
        const panel = document.querySelector(".icon-picker-panel");
        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "block";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(300);
        for (let turn = 0; turn < 20; turn++) {
            await Promise.resolve();
        }

        expect(asked[0]).toBe("block");
        expect(asked).toContain("cube");
        const specs = Array.from(panel.querySelectorAll(".icon-search-results [data-spec]"))
            .map((item) => item.getAttribute("data-spec"));
        expect(specs[0]).toBe("mdi-block-helper");
        expect(specs).toContain("mdi-cube");
        expect(panel.querySelector(".icon-search-results").textContent).toContain("cube");
    });

    /**
     * A cell draws its icon as a CSS mask, which says nothing when its image fails, so the grid
     * left a blank cell for every icon that had not arrived or never would. Each cell now waits,
     * hidden, until its icon has loaded, and an icon that fails takes its cell away.
     */
    it("shows a library cell once its icon loads and drops the cell of an icon that fails", async () => {
        vi.useFakeTimers();
        /** @type {Array<{src: string, onload: Function|null, onerror: Function|null}>} */
        const images = [];
        vi.stubGlobal("Image", class {
            constructor() {
                this.onload = null;
                this.onerror = null;
                images.push(this);
            }
        });
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
            const address = String(url);
            if (!address.startsWith("/ui/icons/search")) {
                return {ok: true, headers: {get: () => null}, text: async () => "<svg></svg>"};
            }
            return {ok: true, headers: {get: (name) => (name === "X-Icon-Catalog" ? "reachable" : null)}, json: async () => ({icons: ["mdi:cinema", "mdi:film", "tabler:movie"]})};
        });

        destroy = initIconPicker({trigger, valueInput: input, profile: "style"});
        trigger.click();
        const panel = document.querySelector(".icon-picker-panel");
        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "cinema";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(300);
        for (let turn = 0; turn < 20; turn++) {
            await Promise.resolve();
        }
        const cell = (spec) => panel.querySelector(`.icon-picker-grid [data-spec="${spec}"]`);
        expect([cell("mdi-cinema").hidden, cell("mdi-film").hidden, cell("tabler-movie").hidden]).toEqual([true, true, true]);

        images.find((image) => image.src.endsWith("/mdi/cinema")).onload();
        images.find((image) => image.src.endsWith("/mdi/film")).onerror();

        expect(cell("mdi-cinema").hidden).toBe(false);
        expect(cell("mdi-film")).toBeNull();
        expect(cell("tabler-movie").hidden).toBe(true);
        vi.unstubAllGlobals();
    });

    it("names only the typed word in the synonym row, without the collection prefix", async () => {
        vi.useFakeTimers();
        vi.spyOn(globalThis, "fetch").mockImplementation(async (url) => {
            const address = String(url);
            if (!address.startsWith("/ui/icons/search")) {
                return {ok: true, headers: {get: () => null}, text: async () => "<svg></svg>"};
            }
            const query = new URL(address, "http://localhost").searchParams.get("query");
            const icons = query === "block" ? ["mdi:block-helper"] : ["mdi:" + query];
            return {ok: true, headers: {get: (name) => (name === "X-Icon-Catalog" ? "reachable" : null)}, json: async () => ({icons})};
        });

        destroy = initIconPicker({trigger, valueInput: input, profile: "style"});
        trigger.click();
        const panel = document.querySelector(".icon-picker-panel");
        panel.querySelector('[data-icon-picker-tab="iconify"]').click();
        const search = panel.querySelector(".icon-search-input-row .search-field-input");
        search.value = "mdi-block";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(300);
        for (let turn = 0; turn < 20; turn++) {
            await Promise.resolve();
        }

        const hint = panel.querySelector(".icon-search-results .icon-picker-result-hint")?.textContent ?? "";
        expect(hint).toBe("Few icons match “block”, so the icons that match cube, square, ban, and stop follow them.");
    });
});
