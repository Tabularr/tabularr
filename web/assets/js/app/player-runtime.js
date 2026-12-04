/**
 * The video-player runtime, which is shaka, JASSUB and the bitmap-subtitle shims, loaded the
 * first time a video preview opens and never before.
 *
 * Loading it on every page costs a settings page the DNS, the TLS and the transfer for a
 * cross-origin script it can never show, and the local scripts then compete for the same six
 * HTTP/1.1 connections as the modules the page needs.
 *
 * The layout publishes the URL list as `mediaUiBootstrap.playerAssets`, with the `?v=` stamps
 * that let the Caddyfile hand these an immutable year, so versioning stays on the server, as
 * it does for `illustrations`.
 */

/** @type {Promise<void> | null} */
let loading = null;

/**
 * Loads the runtime once.
 *
 * The first call starts the load and every later one awaits the same promise. A failure
 * resets it, so an unreachable CDN does not poison every later attempt.
 *
 * @returns {Promise<void>}
 */
export function ensurePlayerRuntime() {
    if (loading === null) {
        loading = loadPlayerRuntime().catch((error) => {
            loading = null;
            throw error;
        });
    }

    return loading;
}

/** @returns {Promise<void>} */
async function loadPlayerRuntime() {
    const assets = (window.mediaUiBootstrap && window.mediaUiBootstrap.playerAssets) || {};
    const styles = Array.isArray(assets.styles) ? assets.styles : [];
    const scripts = Array.isArray(assets.scripts) ? assets.scripts : [];

    styles.forEach(addVendorStylesheet);
    await loadScriptsInDocumentOrder(scripts);
}

/**
 * Adds a vendor stylesheet inside the `vendor` cascade layer.
 *
 * A plain <link> lands outside the cascade's layers and an unlayered rule beats every layered
 * one, so the player's stylesheet would win against the app CSS that overrides it. Importing
 * it into `vendor` joins the layer the cascade declares, so the precedence is what it is when
 * the layout emits the same import rule up front.
 *
 * The element carries this request's nonce, and without it nothing here applies at all.
 * `style-src-elem` grants `'self'` and a nonce, and a `<style>` element is judged on the
 * nonce rather than on what it imports, so this one was refused and the player's controls
 * were drawn unstyled. It failed where nobody was looking: the element is in the DOM, its
 * text is the right rule, and only `style.sheet` being null says otherwise.
 *
 * @param {string} href
 */
function addVendorStylesheet(href) {
    const style = document.createElement("style");
    style.dataset.playerRuntime = "vendor-style";
    style.nonce = documentNonce();
    style.textContent = `@import url("${href}") layer(vendor);`;
    document.head.appendChild(style);
}

/**
 * This request's CSP nonce, read off the layout's own cascade element.
 *
 * It is read from the DOM rather than published as a global, because the layout already puts
 * it on every tag it serves and a second copy is a second thing to keep in step. The `nonce`
 * IDL property is the only way to it: a browser empties the content attribute after parsing,
 * so `getAttribute("nonce")` returns "" and a `[nonce]` selector matches nothing.
 *
 * @returns {string}
 */
function documentNonce() {
    const cascade = document.getElementById("app-cascade");

    return cascade instanceof HTMLStyleElement ? cascade.nonce : "";
}

/**
 * Loads scripts in document order.
 *
 * A script inserted from code is async by default, which lets the adapter run before the
 * libraries it wraps. `async = false` restores document order while the downloads still run
 * in parallel, which is what a deferred script does in markup.
 *
 * @param {string[]} sources
 * @returns {Promise<void>}
 */
async function loadScriptsInDocumentOrder(sources) {
    await Promise.all(sources.map((src) => new Promise((resolve, reject) => {
        const script = document.createElement("script");
        script.src = src;
        script.async = false;
        script.dataset.playerRuntime = "script";
        script.addEventListener("load", () => resolve(), {once: true});
        script.addEventListener("error", () => reject(new Error(`Failed to load ${src}`)), {once: true});
        document.head.appendChild(script);
    })));
}
