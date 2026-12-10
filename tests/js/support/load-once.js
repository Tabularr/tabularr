/**
 * Loads a test file's modules once before its first test, where loading has no time limit.
 *
 * A file whose tests import their modules again after `vi.resetModules()` loads them cold in its
 * first test, inside a hook's or a test's time limit, and two whole suites running at once stretch
 * that load past the limit. Loaded once at the top of the file, the modules are transformed
 * already when the first test imports them again. The listeners they add to the window, the
 * document, and the body as they load are taken off again, so the first load acts on no test.
 */

/**
 * @param {() => Promise<unknown>} load what the file's tests do to load their modules
 * @returns {Promise<void>}
 */
export async function loadOnce(load) {
    /** @type {Array<[EventTarget, string, EventListenerOrEventListenerObject, (boolean|AddEventListenerOptions|undefined)]>} */
    const added = [];
    const targets = [window, document, document.body];
    // The window holds addEventListener as its own property, and the document and the body
    // inherit theirs, so each target gets back exactly what it had.
    const own = targets.map((target) => Object.getOwnPropertyDescriptor(target, 'addEventListener'));
    for (const target of targets) {
        const add = target.addEventListener;
        Object.defineProperty(target, 'addEventListener', {
            configurable: true,
            writable: true,
            value(/** @type {string} */ type, /** @type {*} */ listener, /** @type {*} */ options) {
                added.push([target, type, listener, options]);
                return add.call(target, type, listener, options);
            },
        });
    }
    try {
        await load();
    } finally {
        targets.forEach((target, index) => {
            const descriptor = own[index];
            if (descriptor) {
                Object.defineProperty(target, 'addEventListener', descriptor);
            } else {
                delete (/** @type {*} */ (target)).addEventListener;
            }
        });
        for (const [target, type, listener, options] of added) {
            target.removeEventListener(type, listener, options);
        }
    }
}
