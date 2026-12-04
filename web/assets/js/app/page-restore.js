/**
 * A page the browser restores from its back/forward cache loads again from the server.
 *
 * Every page goes out with `Cache-Control: no-store`, because it renders state that another
 * page can change: the library access setting on `<body data-library-read-only>`, each row's
 * own read-only flag, and the top bar's health badge. Chromium and WebView2 load such a page
 * again on Back. WebKit, the engine of the Mac and Linux windows and of Safari, restores it
 * from memory over plain http, scripts and attributes as they were. A library switched to
 * Read and Write on Settings then went on refusing every write after Back until a refresh.
 *
 * Loading again on a restored `pageshow` gives every engine Chromium's answer, at Chromium's
 * cost of one page load per Back.
 */

/**
 * Listens for a restored page and loads it again.
 *
 * @param {Window} [win] the window to watch, a stand-in in tests
 * @returns {void}
 */
export function installPageRestoreReload(win = window) {
    win.addEventListener("pageshow", (event) => {
        if (/** @type {PageTransitionEvent} */ (event).persisted) {
            win.location.reload();
        }
    });
}
