/**
 * Measures sticky settings headers and tracks the section rail when one is present.
 * Section anchors clear the measured header on pages with or without a rail.
 *
 * A link finds its section by id each time, because a page can swap its sections. A link whose
 * section is not on the page hides, and so does one whose section Show Advanced hides, so the rail
 * names no section a click cannot reach. A group heading with no link left under it hides too.
 */

/** The class the active link wears. */
const ACTIVE_CLASS = "is-active";

/**
 * Binds the rail on the current page.
 *
 * @returns {void}
 */
export function initSettingsRail() {
    const rail = document.querySelector("[data-settings-rail]");
    const page = document.querySelector(".settings-page");
    if (!(page instanceof HTMLElement)) {
        return;
    }

    /** @type {Array<{link: HTMLAnchorElement, id: string}>} */
    const links = [];
    rail?.querySelectorAll("a[href^='#']").forEach(function (link) {
        const id = link.getAttribute("href")?.slice(1) || "";
        if (link instanceof HTMLAnchorElement && id !== "") {
            links.push({link, id});
        }
    });

    /**
     * The links whose section is on the page and shown now, each with that section. The rest
     * hide, and a group heading hides when every link under it did.
     *
     * @returns {Array<{link: HTMLAnchorElement, section: HTMLElement}>}
     */
    function present() {
        /** @type {Array<{link: HTMLAnchorElement, section: HTMLElement}>} */
        const found = [];
        const advancedHidden = page.hasAttribute("data-hide-advanced");
        for (const {link, id} of links) {
            const section = document.getElementById(id);
            const here = section instanceof HTMLElement && page.contains(section)
                && !(advancedHidden && section.closest("[data-advanced]") !== null);
            if (link.hidden === here) {
                link.hidden = !here;
            }
            if (here) {
                found.push({link, section});
            }
        }
        rail?.querySelectorAll(".settings-rail-group").forEach(function (heading) {
            let next = heading.nextElementSibling;
            let shown = false;
            while (next !== null && next.matches("a")) {
                shown = shown || !(/** @type {HTMLElement} */ (next)).hidden;
                next = next.nextElementSibling;
            }
            if (heading instanceof HTMLElement && heading.hidden === shown) {
                heading.hidden = !shown;
            }
        });
        return found;
    }
    const header = page.querySelector(".settings-action-bar");
    const scroller = page.closest(".app-layout") || document.documentElement;
    const main = page.querySelector(".settings-page-main");
    const initialHashTarget = document.getElementById(location.hash.slice(1));
    /** Where the aligned initial section sat, or null before it is aligned. */
    let initialHashTop = null;
    let initialHashReleased = false;

    /**
     * Aligns the initial section anchor once it is visible, and again whenever content loaded
     * above it moves it, until the reader first scrolls, clicks or types.
     */
    function alignInitialHash() {
        if (initialHashReleased || !(initialHashTarget instanceof HTMLElement)
            || !page.contains(initialHashTarget) || initialHashTarget.offsetParent === null) {
            return;
        }
        if (initialHashTop !== null && Math.abs(initialHashTarget.getBoundingClientRect().top - initialHashTop) < 1) {
            return;
        }
        initialHashTarget.scrollIntoView({block: "start"});
        initialHashTop = initialHashTarget.getBoundingClientRect().top;
    }

    const readerInputs = ["wheel", "touchstart", "keydown", "pointerdown"];
    /** Leaves the scroll position to the reader from their first input on. */
    function releaseInitialHash() {
        initialHashReleased = true;
        for (const type of readerInputs) {
            window.removeEventListener(type, releaseInitialHash, true);
        }
    }
    if (initialHashTarget instanceof HTMLElement) {
        for (const type of readerInputs) {
            window.addEventListener(type, releaseInitialHash, {capture: true, passive: true});
        }
    }

    /**
     * Where the sections show from: the sticky header's bottom edge, or the scroller's own top on
     * a page whose title scrolls away.
     *
     * @returns {number}
     */
    function readingTop() {
        return header instanceof HTMLElement
            ? header.getBoundingClientRect().bottom
            : Math.max(0, scroller.getBoundingClientRect().top);
    }

    /**
     * Writes the sticky header's height onto the page, so the rail and the sections clear it, and
     * each pinned list toolbar's height onto its card, so the list's sticky column headings stay
     * under the toolbar, which wraps onto more lines in a narrow window.
     */
    function measureHeader() {
        if (!(header instanceof HTMLElement)) {
            return;
        }
        const height = Math.ceil(header.getBoundingClientRect().height);
        if (height > 0) {
            page.style.setProperty("--settings-header-clearance", String(height) + "px");
        }
        page.querySelectorAll(".card > .list-toolbar--pinned").forEach(function (toolbar) {
            const toolbarHeight = Math.ceil(toolbar.getBoundingClientRect().height);
            if (toolbarHeight > 0 && toolbar.parentElement instanceof HTMLElement) {
                toolbar.parentElement.style.setProperty("--pinned-toolbar-height", String(toolbarHeight) + "px");
            }
        });
    }

    /**
     * Adds only the space a short final section needs to reach the sticky header.
     * Existing margins and padding count toward that space, so the page cannot scroll
     * beyond the final section merely because the rail needs a stable last state.
     */
    function measureTailSpace() {
        if (!(main instanceof HTMLElement)) {
            return;
        }
        const visibleEntries = present().filter((entry) => entry.section.offsetParent !== null);
        const last = visibleEntries.at(-1)?.section;
        if (!(last instanceof HTMLElement)) {
            page.style.removeProperty("--settings-rail-tail-space");
            return;
        }

        const headerBottom = readingTop();
        const threshold = headerBottom + 24;
        const lastRect = last.getBoundingClientRect();
        const scrollerRect = scroller.getBoundingClientRect();
        const contentTop = lastRect.top - scrollerRect.top + scroller.scrollTop;
        const desiredMaxScroll = Math.max(0, contentTop - (threshold - scrollerRect.top));
        const currentMaxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        const currentTail = Number.parseFloat(
            getComputedStyle(page).getPropertyValue("--settings-rail-tail-space"),
        ) || 0;
        const nextTail = Math.max(0, Math.ceil(currentTail + desiredMaxScroll - currentMaxScroll));
        if (Math.abs(nextTail - currentTail) >= 1) {
            page.style.setProperty("--settings-rail-tail-space", String(nextTail) + "px");
        }
        // A short page must fill the unused viewport before added padding becomes scrollable space.
        const remaining = Math.ceil(desiredMaxScroll - Math.max(0, scroller.scrollHeight - scroller.clientHeight));
        if (remaining > 0) {
            page.style.setProperty("--settings-rail-tail-space", String(nextTail + remaining) + "px");
        }
    }

    /**
     * The section being read is the first one whose bottom is still under the reading line, a
     * little below the header's bottom edge. That is the section the line falls in, or the one
     * after the gap the line falls in, so a section that has scrolled away under the header
     * never stays active while the next one fills the view. Before the first section reaches
     * the line the first section is active, and once every section has passed it the last one is.
     */
    function activate() {
        const headerBottom = readingTop();
        const threshold = headerBottom + 24;
        const entries = present();
        // A section hidden by Show Advanced has no box and is skipped.
        const shown = entries.filter((entry) => entry.section.offsetParent !== null);
        const current = shown.find((entry) => entry.section.getBoundingClientRect().bottom > threshold)
            ?? shown.at(-1)
            ?? entries[0];
        for (const entry of entries) {
            const active = entry === current;
            entry.link.classList.toggle(ACTIVE_CLASS, active);
            if (active) {
                entry.link.setAttribute("aria-current", "location");
            } else {
                entry.link.removeAttribute("aria-current");
            }
        }
    }

    let queued = false;
    function onScroll() {
        if (queued) {
            return;
        }
        queued = true;
        requestAnimationFrame(function () {
            queued = false;
            activate();
        });
    }

    measureHeader();
    measureTailSpace();
    alignInitialHash();
    activate();
    rail?.addEventListener("click", function () {
        measureHeader();
        measureTailSpace();
    });
    scroller.addEventListener("scroll", onScroll, {passive: true});
    window.addEventListener("resize", function () {
        measureHeader();
        measureTailSpace();
        onScroll();
    });
    // The Show Advanced switch hides and shows whole sections, which moves every section
    // below them.
    page.addEventListener("change", function () {
        measureTailSpace();
        onScroll();
    });
    page.addEventListener("toggle", function () {
        measureTailSpace();
        onScroll();
    }, true);
    if (typeof ResizeObserver === "function") {
        const observer = new ResizeObserver(function () {
            measureHeader();
            measureTailSpace();
            alignInitialHash();
            onScroll();
        });
        if (main instanceof HTMLElement) {
            observer.observe(main);
        }
        if (header instanceof HTMLElement) {
            observer.observe(header);
        }
    }
}
