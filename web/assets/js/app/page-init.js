/**
 * The page-identity contract: which page this is, and the registry that lets a domain module
 * run on the page it owns alone.
 *
 * `getPageId()` reads `data-page` from `<body>`, which PHP renders from `$activeNav`.
 * `registerPageInit(pageId, fn)` registers an init function that takes no argument, and
 * `runPageInit()` fires every one whose page id matches the current page.
 */

/** @type {Map<string, Array<() => void>>} */
const registry = new Map();

/**
 * Returns the page id declared on `<body data-page="...">`.
 *
 * It falls back to 'none' when the attribute is missing.
 * @returns {string}
 */
export function getPageId() {
    return document.body?.dataset.page || "none";
}

/**
 * Registers an init function for one page id.
 *
 * A page takes any number of them and they fire in the order they were registered.
 * @param {string} pageId
 * @param {() => void} fn
 */
export function registerPageInit(pageId, fn) {
    let fns = registry.get(pageId);
    if (!fns) {
        fns = [];
        registry.set(pageId, fns);
    }
    fns.push(fn);
}

/**
 * Invokes every init function registered for the current page.
 *
 * Each one is wrapped, so a failure in one cannot break the boot sequence.
 */
export function runPageInit() {
    const pageId = getPageId();
    const fns = registry.get(pageId);
    if (!fns || fns.length === 0) {
        return;
    }

    for (const fn of fns) {
        try {
            fn();
        } catch (e) {
            console.error(`[page-init] Error running init for page "${pageId}":`, e);
        }
    }
}
