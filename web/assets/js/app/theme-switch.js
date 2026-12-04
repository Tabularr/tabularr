/**
 * The theme of the page in view, kept in step with the theme that was just saved.
 *
 * The server decides this. `ThemeDiscovery` validates the name, the layout writes the
 * stored one on `<html data-theme>`, and the General page publishes it again on
 * `#settings-applied-theme`, which that page's save replaces out of band with the theme it
 * stored. General is the one page where the answer changes without a navigation, so it is
 * the only page this runs on.
 *
 * It cannot ride in a script tag. The Content Security Policy refuses an inline script in
 * a swapped response, and the nonce that would permit one belongs to the document rather
 * than to the response that arrives later (docs/SECURITY.md). The swapped element is
 * therefore the whole message, and this module is its one reader.
 *
 * Nothing here decides anything. A theme the server refuses is published by nobody, so the
 * attribute keeps the theme the page was served with.
 *
 * The theme of every page is also kept in the browser's storage, because the pages drawn
 * through layout-gate.php, such as Updating the Database, are drawn while the database that
 * holds the choice cannot be read, and their first script reads it from there.
 */

/** The element the General page and its save publish the stored theme on. */
const APPLIED_THEME_ID = "settings-applied-theme";

/** The storage key layout-gate.php reads the theme from, so it names the same string. */
export const REMEMBERED_THEME_KEY = "tabularr-theme";

/**
 * Keeps the theme of the page in view in the browser's storage, for the pages that cannot
 * read it from the database.
 *
 * A browser that refuses storage, as some do in a private window, keeps nothing, and those
 * pages then follow the browser's own light or dark setting.
 *
 * @param {Document} [doc]
 * @returns {void}
 */
export function rememberTheme(doc = document) {
    const theme = doc.documentElement.getAttribute("data-theme") ?? "";
    if (theme === "") {
        return;
    }
    try {
        doc.defaultView?.localStorage.setItem(REMEMBERED_THEME_KEY, theme);
    } catch {
        // Storage is refused or full, so the gate pages fall back to the browser's setting.
    }
}

/**
 * The theme the server published on this page, or "" while nothing published one.
 *
 * @returns {string}
 */
export function publishedTheme() {
    const carrier = document.getElementById(APPLIED_THEME_ID);
    return carrier?.dataset.appliedTheme ?? "";
}

/**
 * Puts the published theme on `<html>`, which is where a theme stylesheet selects it.
 *
 * The attribute is left alone when nothing is published, because the page was served with
 * the right theme and an empty value would select no theme at all.
 *
 * @returns {void}
 */
export function applyPublishedTheme() {
    const theme = publishedTheme();
    if (theme !== "" && theme !== document.documentElement.getAttribute("data-theme")) {
        document.documentElement.setAttribute("data-theme", theme);
        rememberTheme();
        finishThemeTransitions();
    }
}

/**
 * Lands every transition the new theme just started at its end.
 *
 * A control's hover transition also runs when its theme colors change. A flat toolbar pill
 * fades its fill over 150ms while its text takes the new color at once, so for that moment
 * the new theme's text sits on the old theme's fill, dark on dark when the page turns light.
 * `getAnimations()` flushes the pending style first, so it returns the transitions the
 * attribute change started. Keyframe animations, such as a spinner, keep running.
 *
 * @returns {void}
 */
function finishThemeTransitions() {
    for (const animation of document.getAnimations?.() ?? []) {
        if ("transitionProperty" in animation) {
            animation.finish();
        }
    }
}

/**
 * Reads the published theme after every out-of-band swap, which is when a save replaces
 * the element with the theme it stored.
 *
 * @returns {void}
 */
export function initThemeSwitch() {
    document.body.addEventListener("htmx:oobAfterSwap", applyPublishedTheme);
}
