/**
 * Answers the requests app/picture-retry makes for a picture that did not load, as the server
 * would, so a test of a page says only what the server said and looks at what the page shows.
 */

/**
 * Fails an image and gives each request that follows the next status, such as 503 for a busy
 * server and 404 for a picture no source holds. The browser's cache holds nothing. A busy wait is
 * over at once, and it ends when the page has acted on the last status.
 *
 * @param {Element} image
 * @param {number[]} statuses
 * @returns {Promise<string[]>} the addresses the page asked for
 */
export async function failPicture(image, statuses) {
    const left = [...statuses];
    /** @type {string[]} */
    const asked = [];
    const realFetch = globalThis.fetch;
    const realSetTimeout = window.setTimeout;
    globalThis.fetch = /** @type {typeof fetch} */ ((url, init) => {
        if (init?.cache === 'only-if-cached') {
            return Promise.reject(new TypeError('Nothing kept.'));
        }
        const status = left.shift();
        if (status === undefined) {
            return new Promise(() => {});
        }
        asked.push(String(url));
        return Promise.resolve(/** @type {Response} */ ({status, ok: status === 200, arrayBuffer: () => Promise.resolve(new ArrayBuffer(1))}));
    });
    const now = performance.now.bind(performance);
    let skipped = 0;
    performance.now = () => now() + skipped;
    window.setTimeout = /** @type {typeof window.setTimeout} */ (/** @type {unknown} */ ((/** @type {() => void} */ run, /** @type {number} */ wait = 0) => {
        skipped += wait;
        return realSetTimeout(run, 0);
    }));
    try {
        image.dispatchEvent(new Event('error'));
        for (let turn = 0; turn < 4 * (statuses.length + 1); turn++) {
            await new Promise((resolve) => {
                realSetTimeout(() => resolve(undefined), 0);
            });
        }
    } finally {
        globalThis.fetch = realFetch;
        window.setTimeout = realSetTimeout;
        performance.now = now;
    }

    return asked;
}
