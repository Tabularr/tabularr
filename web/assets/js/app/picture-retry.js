/**
 * Asks again for a picture the server was too busy to send, and hides it while it waits.
 *
 * The server fetches one picture at a time from its source, across every worker, and answers
 * 503 to a page's `/media/{id}/artwork` or `/people/{id}/photo` while another is under way (see
 * ImageCache/PosterFetchLane). An `<img>` cannot tell that answer from a missing picture, so each
 * failed picture is asked for again a few times before the page falls back. Until a try loads,
 * the browser would draw its broken picture icon and the alt text in the picture's frame, so the
 * image carries `is-picture-waiting`, which hides it and leaves the frame as it looks while a
 * picture loads. The cards ask through app/poster-queue instead, which reads the 503 itself.
 */

/** How many times a picture is asked for again before the page falls back. */
export const PICTURE_RETRIES = 2;

/** How long the first ask again waits, doubled at each one after it and spread a quarter either way. */
export const PICTURE_RETRY_MS = 1500;

/** The state class that hides a picture while it waits for a try to load. */
export const PICTURE_WAITING = "is-picture-waiting";

/** The addresses whose 503 means the server was busy, which are the only ones asked for again. */
const ASKED_AGAIN = /^\/(media\/\d+\/artwork|people\/\d+\/photo)/;

/**
 * @typedef {object} PictureAgainOptions
 * @property {HTMLImageElement[]} [alongside] other images that show the same picture, such as an
 *     enlarged copy, which are hidden with it and take the address that loaded
 * @property {(url: string) => void} [loaded] what else shows the picture, such as a backdrop,
 *     told the address once it has loaded, so it never asks the server for it a second time
 */

/**
 * Asks again for a picture that did not load, unless its tries are spent or its address is not
 * the server's artwork or photo. The picture stays hidden until an image at that `<img>` loads,
 * which is a later try or the fallback the caller puts in its place, so a fallback never flashes
 * the broken picture icon either.
 *
 * @param {HTMLImageElement} image
 * @param {PictureAgainOptions} [options]
 * @returns {boolean} whether it will ask again; on false the caller falls back
 */
export function askPictureAgain(image, {alongside = [], loaded} = {}) {
    const tries = Number(image.dataset.pictureRetries || 0);
    const source = image.getAttribute("src") || "";
    if (!ASKED_AGAIN.test(source)) {
        return false;
    }
    if (tries >= PICTURE_RETRIES) {
        // The fallback that takes the picture's place gets tries of its own.
        delete image.dataset.pictureRetries;
        return false;
    }
    holdUntilLoaded(image, alongside, loaded);
    image.dataset.pictureRetries = String(tries + 1);
    const url = new URL(source, window.location.origin);
    url.searchParams.set("retry", String(tries + 1));
    const next = url.pathname + url.search;
    window.setTimeout(() => {
        // The panel may have been drawn again meanwhile, and the image then shows another picture.
        if (image.isConnected && image.getAttribute("src") === source) {
            image.src = next;
        }
    }, PICTURE_RETRY_MS * 2 ** tries * (0.75 + Math.random() / 2));
    return true;
}

/**
 * Hides the image and the ones beside it until the image loads, and then hands them and
 * `loaded` the address that loaded. A picture already held keeps the listener it has.
 *
 * @param {HTMLImageElement} image
 * @param {HTMLImageElement[]} alongside
 * @param {((url: string) => void) | undefined} loaded
 */
function holdUntilLoaded(image, alongside, loaded) {
    if (image.classList.contains(PICTURE_WAITING)) {
        return;
    }
    image.classList.add(PICTURE_WAITING);
    for (const other of alongside) {
        other.classList.add(PICTURE_WAITING);
    }
    image.addEventListener("load", () => {
        const shown = image.getAttribute("src") || "";
        image.classList.remove(PICTURE_WAITING);
        for (const other of alongside) {
            if (other.getAttribute("src") !== shown) {
                other.src = shown;
            }
            other.classList.remove(PICTURE_WAITING);
        }
        loaded?.(shown);
    }, {once: true});
}
