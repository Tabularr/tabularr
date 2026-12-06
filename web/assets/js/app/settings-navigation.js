/**
 * The expandable Settings sidebar groups, their browser-local persistence, and the topbar
 * gear's memory of the last settings page. It exports `initSettingsNavigation`.
 *
 * The active group is rendered open by PHP and stays open here even where an older
 * localStorage value disagrees. Every other group remembers its disclosure state in this
 * browser alone, because navigation chrome is not an application setting.
 *
 * The module runs on every page rather than on the settings pages, because the gear lives in
 * the topbar and is repointed wherever the reader is.
 *
 * The stored state is applied twice, and both applications are load bearing. The server
 * cannot read localStorage, so PHP renders a best guess and this module corrects it. An ES
 * module is deferred, so the correction lands after first paint, and a disagreement between
 * the guess and the stored state is a group that visibly opens and then snaps shut on every
 * page load. layout.php therefore carries a parser-blocking snippet that applies the same
 * stored set before the browser paints the sidebar. It reads {@link STORAGE_KEY} off the
 * nav's `data-nav-storage-key`, which PHP writes from
 * {@see \App\Web\Config\SettingsNavigation::STORAGE_KEY}, so the key has one owner, checked
 * by SettingsNavigationStorageKeyTest. Everything below still runs, because the snippet sets
 * `open` and binds and remembers nothing.
 */

// The version is part of the key, because a stored set names groups and a group's name changes.
const STORAGE_KEY = "settings-navigation-open-groups-v3";

// The width below which sidebar.css shows only icons. Every group is open there, because the
// heading that opens one is not shown.
const ICONS_ONLY = "(width < 960px)";

// Where in Settings this browser was last. It is versioned for the reason the key above is:
// a stored value is a route, and a route is renamed.
const LAST_PAGE_KEY = "settings-last-page-v2";

/** @type {HTMLAnchorElement|null} the side list's entry this page is being left by */
let chosenEntry = null;

/** Whether the listeners that keep the side list's place are bound, which happens once. */
let placeKept = false;

/**
 * Keeps the side list's place for the next page, which layout.php's pre-paint snippet puts
 * back: how far the sidebar is scrolled and, when the page is left by an entry of the list,
 * that entry and where it stands from the sidebar's top. It is kept as the page is left,
 * under the key the nav names in `data-nav-place-key`, which PHP writes from
 * {@see \App\Web\Config\SettingsNavigation::PLACE_KEY}.
 */
function rememberNavPlace() {
    const nav = /** @type {HTMLElement|null} */ (document.querySelector("nav.settings-nav[data-nav-place-key]"));
    const sidebar = nav?.closest(".sidebar");
    if (!nav || !(sidebar instanceof HTMLElement)) {
        return;
    }
    /** @type {{scroll: number, href?: string, top?: number}} */
    const place = {scroll: sidebar.scrollTop};
    if (chosenEntry !== null && chosenEntry.isConnected && nav.contains(chosenEntry)) {
        place.href = chosenEntry.getAttribute("href") ?? "";
        place.top = chosenEntry.getBoundingClientRect().top - sidebar.getBoundingClientRect().top;
    }
    try {
        sessionStorage.setItem(nav.dataset.navPlaceKey ?? "", JSON.stringify(place));
    } catch {
        // A blocked or full storage area costs the place rather than the navigation.
    }
}

/**
 * Notes the entry a plain click leaves the page by, and keeps the place as the page goes. A
 * click with a modifier opens the entry in another tab or window, which leaves this page as it
 * is, so it chooses nothing.
 */
function keepNavPlace() {
    if (placeKept) {
        return;
    }
    placeKept = true;
    document.addEventListener("click", (event) => {
        const entry = event.target instanceof Element ? event.target.closest("nav.settings-nav a.nav-link") : null;
        const plain = !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0;
        chosenEntry = entry instanceof HTMLAnchorElement && plain ? entry : null;
    }, true);
    window.addEventListener("pagehide", rememberNavPlace);
}

/**
 * The sidebar's own destinations, in DOM order. It is empty on a page without the sidebar,
 * such as the Media Table and the task dashboard, which render full-bleed.
 *
 * @returns {HTMLAnchorElement[]}
 */
function settingsNavLinks() {
    return /** @type {HTMLAnchorElement[]} */ (
        [...document.querySelectorAll("nav.settings-nav a[href^=\"/settings/\"]")]
    );
}

/**
 * Remembers this page when this page is a settings page.
 *
 * The sidebar is the authority for what counts. A pathname is stored only where a link in the
 * sidebar points there, so whatever comes back out later was a real destination when it went
 * in. The comparison reads `getAttribute` rather than `.href`, which resolves to an absolute
 * URL and never equals a pathname.
 */
function rememberSettingsPage() {
    const here = location.pathname;
    if (!settingsNavLinks().some((link) => link.getAttribute("href") === here)) {
        return;
    }

    try {
        localStorage.setItem(LAST_PAGE_KEY, here);
    } catch {
        // A disabled or full storage area costs the memory rather than the navigation.
    }
}

/**
 * Points the topbar gear at the last settings page this browser visited.
 *
 * The href is rewritten rather than the click intercepted, so a middle click, a ctrl click
 * and "copy link address" all lead where the button says. `/settings` stays the markup's
 * value and the server's redirect to General stays as it is, so only the destination of the
 * button already in the page changes.
 *
 * Validation is possible only where the sidebar is. The Media Table has no nav to check
 * against, and the stored value is used as it stands, because storing it already required a
 * matching link. Where the nav is present, a value that matches nothing is dropped, so a
 * route an upgrade removed stops being offered.
 */
function pointGearAtLastSettingsPage() {
    const gear = document.querySelector(".topbar-settings-btn");
    if (gear === null) {
        return;
    }

    let stored = null;
    try {
        stored = localStorage.getItem(LAST_PAGE_KEY);
    } catch {
        return;
    }
    if (typeof stored !== "string" || !stored.startsWith("/settings/")) {
        return;
    }

    const links = settingsNavLinks();
    if (links.length > 0) {
        const link = links.find((candidate) => candidate.getAttribute("href") === stored);
        if (link === undefined) {
            try {
                localStorage.removeItem(LAST_PAGE_KEY);
            } catch {
                // There is nothing to clean up where storage does not answer.
            }
            return;
        }
    }

    gear.setAttribute("href", stored);
}

/** @returns {Set<string>|null} */
function storedOpenGroups() {
    try {
        const stored = localStorage.getItem(STORAGE_KEY);
        if (stored === null) {
            return null;
        }

        const value = JSON.parse(stored);
        return Array.isArray(value)
            ? new Set(value.filter((item) => typeof item === "string"))
            : null;
    } catch {
        return null;
    }
}

/** @param {Set<string>} groups */
function rememberOpenGroups(groups) {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify([...groups]));
    } catch {
        // A disabled or full storage area leaves the navigation usable.
    }
}

/** Initializes the grouped Settings navigation. Calling it more than once is safe. */
export function initSettingsNavigation() {
    // Both of these run on every page, before the group work returns early on a page with no
    // sidebar, because the gear is in the topbar and every page has one.
    rememberSettingsPage();
    pointGearAtLastSettingsPage();
    keepNavPlace();

    const groups = /** @type {NodeListOf<HTMLDetailsElement>} */ (
        document.querySelectorAll("details[data-settings-nav-group]")
    );
    if (groups.length === 0) {
        return;
    }

    const iconsOnly = window.matchMedia?.(ICONS_ONLY);
    const remembered = storedOpenGroups() ?? new Set(
        [...groups]
            .filter((group) => group.hasAttribute("data-open-by-default") && !group.hasAttribute("data-active-group"))
            .map((group) => group.dataset.settingsNavGroup || "")
            .filter(Boolean),
    );
    const isActive = (/** @type {HTMLDetailsElement} */ group) => group.hasAttribute("data-active-group")
        || group.querySelector(".nav-link.is-active") !== null;
    const applyOpenGroups = () => {
        groups.forEach((group) => {
            group.open = iconsOnly?.matches === true || isActive(group)
                || remembered.has(group.dataset.settingsNavGroup || "");
        });
    };

    applyOpenGroups();
    if (groups[0].dataset.settingsNavBound !== "true") {
        iconsOnly?.addEventListener("change", applyOpenGroups);
    }
    groups.forEach((group) => {
        const key = group.dataset.settingsNavGroup || "";
        if (group.dataset.settingsNavBound === "true") {
            return;
        }

        group.dataset.settingsNavBound = "true";
        group.addEventListener("toggle", () => {
            const active = isActive(group);
            if ((active || iconsOnly?.matches === true) && !group.open) {
                group.open = true;
                return;
            }
            if (active || iconsOnly?.matches === true || key === "") {
                return;
            }

            if (group.open) {
                remembered.add(key);
            } else {
                remembered.delete(key);
            }
            rememberOpenGroups(remembered);
        });
    });
}
