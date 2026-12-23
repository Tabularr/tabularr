/**
 * The window a player moves to for Picture-in-Picture, in a browser that has one a page can fill.
 *
 * Edge and Chrome have that window on a page opened over HTTPS or on the computer Tabularr runs on.
 * Shaka opens it and moves the player's host into it, so all that is drawn over the video goes along:
 * its subtitles, its controls, and its notes. Shaka leaves a placeholder in the page and puts the
 * host back in its place once the window closes. The corrections in tools/shaka.json take out the
 * copy of the page's styles Shaka makes, which the page's policy refuses, and have Shaka send
 * {@link WINDOW_EVENT} to the host as soon as it stands in the window.
 *
 * {@link followPlayerWindow} then gives the window the app's stylesheets, the placeholder the size of
 * the player, and the player the focus. The video is no longer in the page while the window is open,
 * so code that looks for it asks {@link videoIn} and {@link placeInPage}, and code that listens to
 * every video of the page does so through {@link hearInPageAndWindow}.
 */

/** What the corrected Shaka sends to the player's host, with the window as its detail. */
export const WINDOW_EVENT = "tabularr-player-window";

/** The class Shaka gives the box it leaves in the page. */
const PLACEHOLDER = ":scope > .pip-placeholder";

/** The class of the player's host, whose rules size it in each place of the app a player stands. */
const HOST_CLASS = "preview-shaka-host";

/** @typedef {{host: HTMLElement, video: HTMLVideoElement, placeholder: HTMLElement}} OpenWindow */

/** The player that stands in the window now, of which a browser has one at a time. @type {OpenWindow | null} */
let open = null;

/**
 * The video inside an element of the page, also while its player stands in the window.
 *
 * @param {ParentNode} root
 * @returns {HTMLVideoElement | null}
 */
export function videoIn(root) {
    const video = root.querySelector("video");
    if (video !== null) {
        return video;
    }

    return open !== null && /** @type {Node} */ (/** @type {unknown} */ (root)).contains(open.placeholder) ? open.video : null;
}

/**
 * Where a video stands in the page, which is its placeholder while its player is in the window.
 *
 * @param {HTMLVideoElement} video
 * @returns {Element}
 */
export function placeInPage(video) {
    return open !== null && open.video === video ? open.placeholder : video;
}

/**
 * Hears these events of the page and of the window a player moves to, on their way down, because
 * an event of a video does not bubble and never leaves the document the video stands in.
 *
 * @param {Document} doc the page
 * @param {readonly string[]} names
 * @param {(event: Event) => void} listener
 */
export function hearInPageAndWindow(doc, names, listener) {
    /** @param {Document} target */
    const hear = (target) => {
        for (const name of names) {
            target.addEventListener(name, listener, {capture: true, passive: true});
        }
    };
    hear(doc);
    doc.defaultView?.documentPictureInPicture?.addEventListener("enter", (event) => {
        hear(/** @type {Event & {window: Window}} */ (event).window.document);
    });
}

/**
 * Gives the window the page's stylesheets and the attributes they read from the page's root element.
 *
 * @param {Window} view
 * @param {HTMLElement} placeholder
 */
function dress(view, placeholder) {
    const page = placeholder.ownerDocument;
    const root = view.document.documentElement;
    for (const attribute of page.documentElement.attributes) {
        root.setAttribute(attribute.name, attribute.value);
    }
    root.dataset.theme = placeholder.closest("[data-theme]")?.getAttribute("data-theme") ?? "";
    view.document.body.className = "preview-pip-window";
    const sheets = [...page.querySelectorAll("link[rel=preload][as=style]")].map((sheet) => /** @type {HTMLLinkElement} */ (sheet).href);
    for (const href of [...(window.mediaUiBootstrap?.playerAssets?.styles ?? []), ...sheets]) {
        const link = view.document.createElement("link");
        link.rel = "stylesheet";
        link.href = new URL(href, page.baseURI).href;
        view.document.head.append(link);
    }
}

/**
 * The control of the player that takes the focus: the one that had it, while it shows, or Play.
 *
 * @param {HTMLElement} host
 * @param {Element | null} last
 * @returns {HTMLElement}
 */
function focusTarget(host, last) {
    const shows = (/** @type {Element | null} */ element) => element !== null && host.contains(element) && element.getClientRects().length > 0;
    const play = host.querySelector(".shaka-play-button, .shaka-small-play-button");

    return /** @type {HTMLElement} */ (shows(last) ? last : shows(play) ? play : host);
}

/**
 * Follows one player into the window and back.
 *
 * @param {HTMLElement} root the player's own element, in which Shaka leaves the placeholder
 * @param {HTMLElement} host the element Shaka moves, a child of `root`
 * @param {HTMLVideoElement} video
 * @param {{moved: () => void, resized: () => void}} told `moved` each time the player stands in
 *     another window than before, and `resized` then and at each new size of the video there
 * @returns {{close: () => void}} `close()` ends this, and closes the window where the player stands in it
 */
export function followPlayerWindow(root, host, video, {moved, resized}) {
    /** @type {Element | null} the control of the player that had the focus last */
    let last = null;
    /** @type {ResizeObserver | null} */
    let sizes = null;
    // An observer that began to watch the video before it moved is told of no size it has afterwards,
    // so each window the player moves to gets one of its own.
    /** @param {Window & typeof globalThis} view */
    const watchSize = (view) => {
        sizes?.disconnect();
        sizes = new view.ResizeObserver(resized);
        sizes.observe(video);
    };
    host.addEventListener("focusin", (event) => {
        last = event.target instanceof Element ? event.target : null;
    });
    host.addEventListener(WINDOW_EVENT, (event) => {
        const view = /** @type {CustomEvent<Window & typeof globalThis>} */ (event).detail;
        const placeholder = /** @type {HTMLElement} */ (root.querySelector(PLACEHOLDER));
        // The host's own rules and the picture's shape give the placeholder its size, which Shaka fixes
        // in pixels, so nothing in the page moves, and the page can be resized while the window is open.
        placeholder.classList.add(HOST_CLASS);
        placeholder.style.removeProperty("height");
        if (video.videoWidth > 0) {
            placeholder.style.aspectRatio = `${video.videoWidth} / ${video.videoHeight}`;
        }
        open = {host, video, placeholder};
        dress(view, placeholder);
        host.tabIndex = -1;
        focusTarget(host, last).focus();
        moved();
        watchSize(view);
        view.addEventListener("pagehide", () => {
            // The window of another player can have opened before this one said it closed.
            if (open?.host === host) {
                open = null;
            }
            host.removeAttribute("tabindex");
            // A person who went on in the page meanwhile keeps the focus where it is.
            if (host.isConnected && (document.activeElement === null || document.activeElement === document.body)) {
                focusTarget(host, last).focus();
            }
            moved();
            watchSize(window);
        }, {once: true});
    });

    return {
        close() {
            sizes?.disconnect();
            if (open?.host === host) {
                host.ownerDocument.defaultView?.close();
            }
        },
    };
}
