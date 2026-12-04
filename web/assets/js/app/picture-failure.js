/**
 * Keeps every picture in Tabularr from showing the browser's broken picture icon and its alt
 * text when its load fails.
 *
 * A failed `<img>` gets `is-picture-failed`, which interaction-states.css draws with
 * `opacity: 0`, so its frame keeps the look it has while a picture loads, or the empty look a
 * picture's own fallback gives it. The class comes off at the image's next `load`, which is a
 * later try that app/picture-retry asks for or a fallback a page's `data-action-error` action
 * puts in its place, so a picture that has a try or a fallback left still runs it first and
 * shows the moment it arrives. That is why this rule needs no order among the other `error`
 * listeners: whichever runs first, the image stays hidden until something loads at it.
 *
 * `opacity` rather than `visibility` or `hidden`, because an image drawn with no opacity stays
 * in the accessibility tree, so a screen reader still hears a name its alt text gives, such as a
 * provider's logo or a country's flag, while a picture with `alt=""` stays silent as before.
 *
 * `error` and `load` do not bubble, so both listeners sit on `document` in the capture phase,
 * which is the one place that sees every picture of the page, including those HTMX swaps in
 * later. A picture whose load failed before this module ran, which a quick 404 in the first
 * markup can do, is found once by sweepFailedPictures() and told its `error` again.
 */

/** The state class that hides a picture whose load failed until another address loads at it. */
export const PICTURE_FAILED = "is-picture-failed";

/** @param {Event} event */
function failed(event) {
    if (event.target instanceof HTMLImageElement) {
        event.target.classList.add(PICTURE_FAILED);
    }
}

/** @param {Event} event */
function loaded(event) {
    if (event.target instanceof HTMLImageElement) {
        event.target.classList.remove(PICTURE_FAILED);
    }
}

/**
 * Hides each picture under `root` that already failed and tells it its `error` again, so its
 * own action falls back as it would have. A picture counts as failed when its load has ended,
 * it has no width, and it cannot be decoded, because an SVG without a size of its own also has
 * no width and still loaded.
 *
 * @param {ParentNode} root
 * @returns {Promise<void>}
 */
export function sweepFailedPictures(root) {
    const checks = [...root.querySelectorAll("img[src]")].map((node) => {
        const image = /** @type {HTMLImageElement} */ (node);
        if (!image.complete || image.naturalWidth > 0 || image.classList.contains(PICTURE_FAILED)) {
            return Promise.resolve();
        }
        const source = image.getAttribute("src");

        return image.decode().then(() => undefined, () => {
            if (image.isConnected && image.getAttribute("src") === source && image.naturalWidth === 0) {
                image.dispatchEvent(new Event("error"));
            }
        });
    });

    return Promise.all(checks).then(() => undefined);
}

/** Installs the two listeners and sweeps the page once. Called once, from main.js. */
export function installPictureFailure() {
    document.addEventListener("error", failed, true);
    document.addEventListener("load", loaded, true);
    void sweepFailedPictures(document);
}
