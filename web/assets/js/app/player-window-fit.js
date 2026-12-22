/**
 * Sizes the video player's window to its picture.
 *
 * The window takes the largest size at which the whole picture, at the file's own shape, fits the
 * browser window beside the window's header and the track bar, so the picture fills the player with
 * no black band beside or below it but the film's own letterbox. It follows the browser window when
 * it is resized and the picture when its shape becomes known, and leaves a player in full screen to
 * the browser.
 */

/** The share of the browser window the player's window may take, as every viewer's 92vw and 92vh. */
const ROOM = 0.92;

/** The shape a picture is drawn at before the file says its own, which most videos have. */
const DEFAULT_ASPECT = 16 / 9;

/**
 * The size of the picture in a browser window of this size, with this much of the player's window
 * around the picture, at the picture's shape.
 *
 * @param {{windowWidth: number, windowHeight: number, chromeWidth: number, chromeHeight: number, aspect: number}} at
 * @returns {{width: number, height: number}}
 */
export function pictureSize({windowWidth, windowHeight, chromeWidth, chromeHeight, aspect}) {
    const shape = Number.isFinite(aspect) && aspect > 0 ? aspect : DEFAULT_ASPECT;
    const widest = Math.max(0, windowWidth * ROOM - chromeWidth);
    const tallest = Math.max(0, windowHeight * ROOM - chromeHeight);
    const largest = Math.floor(Math.min(widest, tallest * shape));
    const height = Math.floor(largest / shape);

    // The width follows the whole pixels of the height, so no column of the player is left beside the picture.
    return {width: Math.min(largest, Math.round(height * shape)), height};
}

/**
 * Keeps the player's window `dialog` sized to the picture of the video player in `body`, and gives
 * back what stops it, which the preview calls when it closes.
 *
 * The window's width and the picture's height are set as `--viewer-width` and
 * `--viewer-picture-height` on the window, which the video viewer's rules read. What the window holds
 * around the picture, its header, the track bar, and its borders, is measured each time, so a bar
 * that wraps is counted.
 *
 * @param {HTMLElement} dialog the `.modal-content` of the preview
 * @param {HTMLElement} body the preview's body, which holds the player
 * @returns {() => void}
 */
export function fitViewerToPicture(dialog, body) {
    const view = dialog.ownerDocument.defaultView;
    if (view === null) {
        return () => {};
    }
    /** @returns {HTMLVideoElement | null} */
    const video = () => body.querySelector("video");

    const fit = () => {
        const host = /** @type {HTMLElement | null} */ (body.querySelector(".preview-shaka-host"));
        const player = video();
        if (host === null || dialog.ownerDocument.fullscreenElement) {
            return;
        }
        const aspect = player !== null && player.videoWidth > 0 && player.videoHeight > 0
            ? player.videoWidth / player.videoHeight
            : DEFAULT_ASPECT;
        // Twice, because a track bar that wraps at the first width is taller at the second.
        for (let pass = 0; pass < 2; pass++) {
            const size = pictureSize({
                windowWidth: view.innerWidth,
                windowHeight: view.innerHeight,
                chromeWidth: dialog.offsetWidth - host.clientWidth,
                chromeHeight: dialog.offsetHeight - host.offsetHeight,
                aspect,
            });
            dialog.style.setProperty("--viewer-width", (size.width + dialog.offsetWidth - host.clientWidth) + "px");
            dialog.style.setProperty("--viewer-picture-height", size.height + "px");
        }
    };

    const stops = new AbortController();
    view.addEventListener("resize", fit, {signal: stops.signal});
    // The picture's shape is known once the video reads its first frame, and a stream that changes
    // its picture fires resize on the video.
    const watched = new Set();
    /** @returns {boolean} whether the video is one not watched before */
    const watch = () => {
        const player = video();
        if (player === null || watched.has(player)) {
            return false;
        }
        watched.add(player);
        player.addEventListener("loadedmetadata", fit, {signal: stops.signal});
        player.addEventListener("resize", fit, {signal: stops.signal});

        return true;
    };
    // The player may put a new video element in place, as a converted stream does. A cue drawn
    // over the picture changes nothing of its size.
    const observer = new MutationObserver(() => {
        if (watch()) {
            fit();
        }
    });
    observer.observe(body, {childList: true, subtree: true});
    stops.signal.addEventListener("abort", () => observer.disconnect());
    watch();
    fit();

    return () => stops.abort();
}
