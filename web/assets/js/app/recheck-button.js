/**
 * A Check Again, Refresh, or Try Again button that answers in place shows its work for at least
 * a second.
 *
 * Such a check often answers in a few milliseconds and draws what was there before, such as the
 * Libraries page's warning that library paths cannot be opened, so a button that came back at
 * once seemed to do nothing. While it checks, the button is disabled and `aria-busy`, keeps its own look,
 * and turns its rotate icon, which buttons.css draws for `[data-recheck][aria-busy="true"]`, and
 * it stays so until the answer arrives or a second has passed, whichever is later.
 *
 * A button takes part by carrying `data-recheck` with a key that names it on its page. An answer
 * often draws the button again, so when the pressed button is gone at the answer, the button
 * with the same key in its place stays busy for what is left of the second.
 *
 * htmx requests are followed here, from the button's `htmx:beforeRequest` to its
 * `htmx:afterRequest`. A button that runs a `data-action` is followed by app/actions, which
 * waits for the promise its handler returns, and a module that runs a button's work itself
 * calls {@see beginRecheck} and the function it returns.
 */

/** How long a button that checks again stays busy at the least, in milliseconds. */
export const RECHECK_MIN_MS = 1000;

/** @type {WeakMap<Element, () => Promise<void>>} the finish of each button's htmx request */
const requests = new WeakMap();

/**
 * Marks the button busy, and keeps what its disabled state was so the end puts it back.
 *
 * @param {HTMLButtonElement} button
 * @returns {boolean} whether the button was disabled before
 */
function mark(button) {
    const wasDisabled = button.dataset.recheckWasDisabled !== undefined
        ? button.dataset.recheckWasDisabled === "true"
        : button.disabled;
    button.dataset.recheckWasDisabled = String(wasDisabled);
    button.disabled = true;
    button.setAttribute("aria-busy", "true");

    return wasDisabled;
}

/** @param {HTMLButtonElement} button */
function release(button) {
    button.disabled = button.dataset.recheckWasDisabled === "true";
    delete button.dataset.recheckWasDisabled;
    button.removeAttribute("aria-busy");
}

/**
 * The button the answer drew in place of the pressed one, by its `data-recheck` key.
 *
 * @param {HTMLButtonElement} button
 * @returns {HTMLButtonElement|null}
 */
function replacementOf(button) {
    if (button.isConnected) {
        return button;
    }
    const key = button.dataset.recheck ?? "";
    const found = key === "" ? null : button.ownerDocument.querySelector(`button[data-recheck="${CSS.escape(key)}"]`);

    return found instanceof HTMLButtonElement ? found : null;
}

/**
 * Marks the button busy at once, and answers the function that ends it once the work is done.
 *
 * The end waits for what is left of {@see RECHECK_MIN_MS}, keeping the button the answer drew in
 * its place busy meanwhile, and then frees it. It resolves when the button is free.
 *
 * @param {HTMLButtonElement} button
 * @returns {() => Promise<void>}
 */
export function beginRecheck(button) {
    const startedAt = Date.now();
    mark(button);
    let ended = false;

    return () => {
        if (ended) {
            return Promise.resolve();
        }
        ended = true;
        const shown = replacementOf(button);
        if (shown !== null && shown !== button) {
            mark(shown);
        }
        const left = startedAt + RECHECK_MIN_MS - Date.now();

        return new Promise((resolve) => {
            const free = () => {
                release(button);
                const now = replacementOf(button);
                if (now !== null && now !== button) {
                    release(now);
                }
                resolve();
            };
            if (left <= 0) {
                free();
            } else {
                setTimeout(free, left);
            }
        });
    };
}

/**
 * The `data-recheck` button an htmx event came from, or null.
 *
 * It is read from the request's own settings, because htmx fires `htmx:afterRequest` of a button
 * its answer took away on the nearest ancestor still on the page, with that ancestor as `elt`.
 *
 * @param {Event} event
 * @returns {HTMLButtonElement|null}
 */
function recheckButtonOf(event) {
    const detail = /** @type {CustomEvent} */ (event).detail;
    const element = detail?.requestConfig?.elt ?? detail?.elt;

    return element instanceof HTMLButtonElement && element.hasAttribute("data-recheck") ? element : null;
}

/**
 * Follows every htmx request a `data-recheck` button sends. Called once, from main.js.
 *
 * htmx frees a button named by `hx-disabled-elt` as its answer lands, so the end marks the button
 * busy again for the rest of the second.
 *
 * @param {Document} doc
 */
export function installRecheckButtons(doc = document) {
    doc.addEventListener("htmx:beforeRequest", (event) => {
        const button = recheckButtonOf(event);
        if (button !== null && !requests.has(button)) {
            requests.set(button, beginRecheck(button));
        }
    });
    doc.addEventListener("htmx:afterRequest", (event) => {
        const button = recheckButtonOf(event);
        const finish = button === null ? undefined : requests.get(button);
        if (button === null || finish === undefined) {
            return;
        }
        requests.delete(button);
        if (button.isConnected) {
            button.disabled = true;
        }
        void finish();
    });
}
