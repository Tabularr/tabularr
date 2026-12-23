/**
 * Stands in for the Picture-in-Picture window that Edge and Chrome give a page, and for Shaka, which
 * moves the player there and back. An iframe gives the window a document and a window of its own.
 */

import {followPlayerWindow, WINDOW_EVENT} from "app/player-runtime";

/** The watches of a size started so far, with the window each was started in. @type {Array<{view: *, watched: Element[], told: () => void, ended: boolean}>} */
export const sizeWatches = [];

/** Gives a window a ResizeObserver that a test tells of a size, because jsdom has none. @param {*} view */
export function watchSizes(view) {
    view.ResizeObserver = class {
        constructor(told) {
            this.watch = {view, watched: [], told, ended: false};
            sizeWatches.push(this.watch);
        }

        observe(element) {
            this.watch.watched.push(element);
        }

        disconnect() {
            this.watch.ended = true;
        }
    };
}

/**
 * Opens the window for a player and moves its host there, as the corrected Shaka does. The window's
 * own `close()` puts the host back.
 *
 * @param {HTMLElement} root the player's own element
 * @param {HTMLElement} host the element that moves
 * @returns {{view: *, placeholder: HTMLElement, frames: Array<(now: number) => void>}} the window, what
 *     stands in the page for the player, and what waits for the window's next frame
 */
export function openPlayerWindow(root, host) {
    const frame = document.createElement("iframe");
    document.body.append(frame);
    const view = /** @type {*} */ (frame.contentWindow);
    watchSizes(view);
    /** @type {Array<(now: number) => void>} */
    const frames = [];
    view.requestAnimationFrame = (/** @type {(now: number) => void} */ run) => frames.push(run);
    view.cancelAnimationFrame = () => undefined;
    /** @type {*} */ (window).documentPictureInPicture?.dispatchEvent(Object.assign(new Event("enter"), {window: view}));
    const placeholder = document.createElement("div");
    placeholder.className = "shaka-video-container pip-placeholder";
    placeholder.style.height = "400px";
    placeholder.innerHTML = '<div class="pip-icon-wrapper"><svg class="shaka-ui-icon"><path></path></svg></div>';
    placeholder.querySelector("svg")?.addEventListener("click", () => view.close());
    root.append(placeholder);
    view.document.body.append(host);
    host.classList.add("pip-mode");
    view.addEventListener("pagehide", () => {
        host.classList.remove("pip-mode");
        placeholder.replaceWith(host);
        // The browser's window is no element of the page, so it never holds the page's focus as a frame does.
        frame.blur();
    });
    view.close = () => {
        view.dispatchEvent(new Event("pagehide"));
    };
    host.dispatchEvent(new CustomEvent(WINDOW_EVENT, {detail: view}));

    return {view, placeholder, frames};
}

/**
 * Moves a bare video of a test's page to the window, as a mounted player moves.
 *
 * @param {HTMLVideoElement} video
 */
export function moveVideoToWindow(video) {
    const root = document.createElement("div");
    const host = document.createElement("div");
    host.className = "preview-shaka-host";
    video.replaceWith(root);
    root.append(host);
    host.append(video);
    followPlayerWindow(root, host, video, {moved: () => undefined, resized: () => undefined});
    const opened = openPlayerWindow(root, host);
    const observer = Object.getOwnPropertyDescriptor(window, "ResizeObserver");
    const {close} = opened.view;
    opened.view.close = () => {
        watchSizes(window);
        close();
        delete /** @type {*} */ (window).ResizeObserver;
        if (observer) {
            Object.defineProperty(window, "ResizeObserver", observer);
        }
    };

    return opened;
}
