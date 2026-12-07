/**
 * The delegated action dispatcher, which is what a control names instead of an inline
 * `onclick`.
 *
 * A Content Security Policy that grants `script-src` a nonce refuses an `on*=` attribute,
 * and it cannot be granted `'unsafe-inline'` to let one through, because that same grant
 * admits an injected `<script>`, which is the attack the policy exists to stop. So a
 * control carries `data-action="namespace.verb"` and the module that owns the partial
 * registers a function under that name.
 *
 * One listener per event type sits on `document`, so a partial HTMX swaps in is live the
 * moment it lands and nothing rebinds. An action reads whatever it needs from the element
 * it was given, through `data-*` attributes, rather than from arguments baked into markup.
 *
 * Eight attributes, one per event, because a single element sometimes wants two:
 *
 * | Attribute              | Event                                        |
 * |------------------------|----------------------------------------------|
 * | `data-action`          | `click`                                      |
 * | `data-action-change`   | `change`                                     |
 * | `data-action-input`    | `input`                                      |
 * | `data-action-mousedown`| `mousedown`                                  |
 * | `data-action-enter`    | pointer entering the element                 |
 * | `data-action-leave`    | pointer leaving the element                  |
 * | `data-action-error`    | `error`, captured, for a failed `<img>` load |
 * | `data-on-mount`        | the element arriving on the page, once        |
 *
 * `mouseenter`, `mouseleave` and `error` do not bubble, so the first two are delegated
 * through `mouseover` and `mouseout` with a `relatedTarget` check, which reproduces them,
 * and the third is taken in the capture phase, which is where a resource error is visible
 * to an ancestor.
 *
 * `data-hx-before-request` and `data-hx-after-request` are the same idea for htmx's own
 * lifecycle, replacing an `hx-on` attribute. htmx compiles `hx-on` through `new Function`,
 * which a nonce policy refuses without `'unsafe-eval'`, and its events bubble, so one
 * delegated listener answers for every element that asks.
 *
 * `data-on-mount` runs once when the element arrives, which is what a partial used to carry
 * an inline `<script>` for. It cannot: a nonce is minted per request and the document's
 * policy names the one the page was served with, so a script inside a partial swapped in
 * later carries a nonce the policy does not name and is refused. The element is marked as
 * it runs, so a second settle over the same element does not run it twice.
 *
 * A name here always carries a namespace and a dot, because `data-action` predates this
 * module as a per-module marker read by a listener of its own: path-nav's crumbs, the
 * context menu rows and the three builders' row controls all carry a bare one. The dot is
 * the line between the two, so a bare name is left to the module that owns it and this
 * dispatcher answers for nothing it was not given.
 *
 * An unregistered namespaced name is a dead control, so it is reported rather than ignored,
 * and `ViewActionsAreRegisteredTest` fails the build on one instead of waiting for a click.
 */

import {createLogger} from "app/debug";
import {beginRecheck} from "app/recheck-button";

const log = createLogger("actions", "The delegated data-action dispatcher");

/** @typedef {(element: HTMLElement, event: Event) => (void|Promise<unknown>)} ActionHandler */

/** @type {Map<string, ActionHandler>} */
const handlers = new Map();

/** Attribute per event, in the dataset spelling the DOM exposes. */
const ATTRIBUTES = {
    click: "action",
    change: "actionChange",
    input: "actionInput",
    mousedown: "actionMousedown",
    enter: "actionEnter",
    leave: "actionLeave",
    error: "actionError",
    hxBefore: "hxBeforeRequest",
    hxAfter: "hxAfterRequest",
    mount: "onMount",
};

/**
 * Registers a module's actions.
 *
 * A name is claimed once. A second registration under the same name is a collision between
 * two modules rather than an override, so it is reported and the first one stands.
 *
 * @param {Record<string, ActionHandler>} map
 */
export function registerActions(map) {
    Object.keys(map).forEach((name) => {
        if (!isNamespaced(name)) {
            log.error(`The action "${name}" has no namespace, so no control can reach it.`);
            return;
        }
        if (handlers.has(name)) {
            log.error(`Two modules registered the action "${name}"; the first one stands.`);
            return;
        }
        handlers.set(name, map[name]);
    });
}

/** Every registered name, for the diagnostics handle and for a test. @returns {string[]} */
export function registeredActionNames() {
    return Array.from(handlers.keys()).sort();
}

/**
 * Whether this name belongs to the registry rather than to a module's own listener.
 * @param {string} name
 */
function isNamespaced(name) {
    return name.includes(".");
}

/**
 * Runs the handler `name` against `element`, and reports a name nobody registered.
 *
 * A clicked button that checks again in place, one carrying `data-recheck`, stays busy until the
 * promise its handler returns settles, and for a second at the least, as app/recheck-button says.
 *
 * @param {string} name
 * @param {HTMLElement} element
 * @param {Event} event
 */
function run(name, element, event) {
    if (!isNamespaced(name)) {
        return;
    }
    const handler = handlers.get(name);
    if (!handler) {
        log.error(`No module registered the action "${name}", so this control does nothing.`);
        return;
    }
    const finish = event.type === "click" && element instanceof HTMLButtonElement && element.hasAttribute("data-recheck")
        ? beginRecheck(element)
        : null;
    const result = handler(element, event);
    if (finish !== null) {
        void Promise.resolve(result).finally(() => finish());
    }
}

/**
 * The nearest ancestor of the event's target carrying `dataset[key]`, and its action name.
 * @param {Event} event
 * @param {string} key
 * @returns {{element: HTMLElement, name: string} | null}
 */
function match(event, key) {
    return matchElement(event.target instanceof Element ? event.target : null, key);
}

/**
 * The element at or above `target` that carries the action named by `key`, with its name, or
 * null when none does.
 * @param {Element | null} target
 * @param {string} key
 * @returns {{element: HTMLElement, name: string} | null}
 */
function matchElement(target, key) {
    if (!target) {
        return null;
    }
    const attribute = `data-${key.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`)}`;
    const found = target.closest(`[${attribute}]`);
    if (!(found instanceof HTMLElement)) {
        return null;
    }
    const name = String(found.dataset[key] || "");

    return name === "" ? null : {element: found, name};
}

/**
 * The element that sent an htmx request when a swap took it out of the page before the request
 * ended, or null when it is still in the page, where the event itself reaches it.
 * @param {Event} event
 * @returns {Element | null}
 */
function detachedRequester(event) {
    const requester = event instanceof CustomEvent ? event.detail?.requestConfig?.elt : null;

    return requester instanceof Element && !requester.isConnected && requester !== event.target ? requester : null;
}

/**
 * Whether the pointer crossed this element's own boundary rather than moving between two
 * of its descendants, which is the difference between `mouseover` and `mouseenter`.
 * @param {HTMLElement} element
 * @param {Event} event
 */
function crossedBoundary(element, event) {
    const related = event instanceof MouseEvent ? event.relatedTarget : null;

    return !(related instanceof Node) || !element.contains(related);
}

/** Installs the delegated listeners. Called once, from main.js. */
export function installActionDelegation() {
    ["click", "change", "input", "mousedown"].forEach((type) => {
        document.addEventListener(type, (event) => {
            const hit = match(event, ATTRIBUTES[/** @type {keyof typeof ATTRIBUTES} */ (type)]);
            if (hit) {
                run(hit.name, hit.element, event);
            }
        });
    });

    document.addEventListener("mouseover", (event) => {
        const hit = match(event, ATTRIBUTES.enter);
        if (hit && crossedBoundary(hit.element, event)) {
            run(hit.name, hit.element, event);
        }
    });

    document.addEventListener("mouseout", (event) => {
        const hit = match(event, ATTRIBUTES.leave);
        if (hit && crossedBoundary(hit.element, event)) {
            run(hit.name, hit.element, event);
        }
    });

    // An `error` from an `<img>` never reaches a bubbling listener, and the capture phase is
    // the only place one delegated listener sees every failed load on the page.
    document.addEventListener("error", (event) => {
        const hit = match(event, ATTRIBUTES.error);
        if (hit) {
            run(hit.name, hit.element, event);
        }
    }, true);

    // htmx dispatches its lifecycle events on the requesting element, and they bubble, so
    // the same delegation answers for a partial swapped in later. A swap during the request can
    // take the element out of the page, and htmx then fires the event again on the first
    // ancestor still in it, which carries no action, so the element is read from the request's
    // config, where htmx names it. htmx fires it again too when the handler itself took the
    // element out, as Run for Real does when it opens the real run's monitor, so an action runs
    // once for each event's detail, which htmx passes to both.
    ([["htmx:beforeRequest", ATTRIBUTES.hxBefore], ["htmx:afterRequest", ATTRIBUTES.hxAfter]]).forEach(([type, key]) => {
        /** @type {WeakSet<object>} */
        const answered = new WeakSet();
        document.addEventListener(type, (event) => {
            const detail = event instanceof CustomEvent && typeof event.detail === "object" && event.detail !== null ? event.detail : null;
            if (detail !== null && answered.has(detail)) {
                return;
            }
            const hit = match(event, key) ?? matchElement(detachedRequester(event), key);
            if (hit) {
                if (detail !== null) {
                    answered.add(detail);
                }
                run(hit.name, hit.element, event);
            }
        });
    });

    // A swap settles, then whatever arrived with a mount action runs. `afterSettle` rather
    // than `afterSwap`, because the markup is in its final place by then and an action that
    // measures or scrolls would otherwise read a layout that is about to change.
    document.addEventListener("htmx:afterSettle", (event) => {
        mountWithin(event.target instanceof Element ? event.target : document, event);
    });
    document.addEventListener("DOMContentLoaded", (event) => mountWithin(document, event));
}

/**
 * Runs the mount action of every unmounted element at or under `root`.
 * @param {Element | Document} root
 * @param {Event} event
 */
function mountWithin(root, event) {
    const candidates = [...root.querySelectorAll("[data-on-mount]")];
    if (root instanceof HTMLElement && root.dataset.onMount) {
        candidates.unshift(root);
    }

    candidates.forEach((node) => {
        if (!(node instanceof HTMLElement) || node.dataset.onMounted === "1") {
            return;
        }
        node.dataset.onMounted = "1";
        run(String(node.dataset.onMount || ""), node, event);
    });
}
