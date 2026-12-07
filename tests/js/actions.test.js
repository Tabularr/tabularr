/**
 * Tests for actions.js, the delegated `data-action` dispatcher.
 *
 * Mirrors: web/assets/js/app/actions.js
 *
 * This is what every inline `on*=` handler in the views became, so the behaviors pinned
 * here are the ones 157 controls depend on: a partial swapped in later is live without
 * rebinding, the pointer events that do not bubble still reach a handler, and a name
 * belonging to the older per-module `data-action` convention is left alone.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation, registeredActionNames, registerActions} from 'app/actions';

// One dispatcher per module instance, and installing it twice would double every call, so
// the suite installs once and gives each test its own action names.
installActionDelegation();

let counter = 0;

/** A name nothing else in this file claims. @returns {string} */
function uniqueAction() {
    counter += 1;

    return `test.action-${counter}`;
}

beforeEach(() => {
    document.body.innerHTML = '';
});

describe('registerActions()', () => {
    it('lists what it was given', () => {
        const name = uniqueAction();
        registerActions({[name]: () => undefined});

        expect(registeredActionNames()).toContain(name);
    });

    it('refuses a name with no namespace, because no control can reach it', () => {
        registerActions({bare: () => undefined});

        expect(registeredActionNames()).not.toContain('bare');
    });

    it('keeps the first registration when two modules claim one name', () => {
        const name = uniqueAction();
        const first = vi.fn();
        registerActions({[name]: first});
        registerActions({[name]: vi.fn()});

        document.body.innerHTML = `<button data-action="${name}"></button>`;
        document.querySelector('button').click();

        expect(first).toHaveBeenCalledTimes(1);
    });
});

describe('click delegation', () => {
    it('runs the action of the nearest ancestor carrying one', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<button data-action="${name}"><i id="icon"></i></button>`;
        document.getElementById('icon').click();

        expect(handler).toHaveBeenCalledTimes(1);
        expect(handler.mock.calls[0][0]).toBe(document.querySelector('button'));
    });

    it('reaches markup added after the listener was installed', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        // What an HTMX swap does, and the reason the listener sits on the document: a
        // partial that arrives later is live without anything rebinding.
        document.body.innerHTML = `<div id="target"></div>`;
        document.getElementById('target').innerHTML = `<button data-action="${name}"></button>`;
        document.querySelector('button').click();

        expect(handler).toHaveBeenCalledTimes(1);
    });

    it('leaves a bare name to the module that owns it', () => {
        // `data-action` predates this dispatcher as a per-module marker: path-nav's crumbs
        // and the context menu rows carry one. Answering for those would mean reporting
        // every one of them as unregistered.
        const seen = vi.fn();
        document.body.innerHTML = '<button data-action="path-nav-go"></button>';
        document.addEventListener('click', seen);
        document.querySelector('button').click();

        expect(seen).toHaveBeenCalledTimes(1);
        expect(registeredActionNames()).not.toContain('path-nav-go');
    });
});

describe('the other events', () => {
    it('runs a change action on a checkbox', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<input type="checkbox" data-action-change="${name}">`;
        document.querySelector('input').dispatchEvent(new Event('change', {bubbles: true}));

        expect(handler).toHaveBeenCalledTimes(1);
    });

    it('runs an input action on a text field', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<input data-action-input="${name}">`;
        document.querySelector('input').dispatchEvent(new Event('input', {bubbles: true}));

        expect(handler).toHaveBeenCalledTimes(1);
    });

    /**
     * `mouseenter` does not bubble, so the dispatcher delegates `mouseover` and drops the
     * moves between two descendants of the same element, which is what makes the two the
     * same event to a caller.
     */
    it('runs an enter action once, when the pointer crosses the element itself', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<div data-action-enter="${name}"><span id="a"></span><span id="b"></span></div>`;
        const root = document.querySelector('div');

        root.dispatchEvent(new MouseEvent('mouseover', {bubbles: true, relatedTarget: document.body}));
        // Moving from one child to the other never left the element, so it is not an entry.
        document.getElementById('b').dispatchEvent(new MouseEvent('mouseover', {
            bubbles: true,
            relatedTarget: document.getElementById('a'),
        }));

        expect(handler).toHaveBeenCalledTimes(1);
    });

    it('runs a leave action only when the pointer leaves the element', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<div data-action-leave="${name}"><span id="a"></span><span id="b"></span></div>`;

        document.getElementById('a').dispatchEvent(new MouseEvent('mouseout', {
            bubbles: true,
            relatedTarget: document.getElementById('b'),
        }));
        expect(handler).not.toHaveBeenCalled();

        document.querySelector('div').dispatchEvent(new MouseEvent('mouseout', {
            bubbles: true,
            relatedTarget: document.body,
        }));
        expect(handler).toHaveBeenCalledTimes(1);
    });

    /** An `error` from an `<img>` reaches an ancestor in the capture phase alone. */
    it('runs an error action for an image that failed to load', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<img data-action-error="${name}" alt="">`;
        document.querySelector('img').dispatchEvent(new Event('error'));

        expect(handler).toHaveBeenCalledTimes(1);
    });

    /**
     * A mount action is what a swapped-in partial carries instead of an inline `<script>`.
     *
     * A nonce is minted per request and the document's policy names the page's, so a script
     * inside a later swap carries one the policy does not name and is refused outright.
     */
    it('runs a mount action once, when the element arrives', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = '<div id="target"></div>';
        const target = document.getElementById('target');
        target.innerHTML = `<div data-on-mount="${name}"></div>`;
        target.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(handler).toHaveBeenCalledTimes(1);

        // A second settle over the same element must not start it again, or a monitor would
        // open a second EventSource for the job it is already following.
        target.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));
        expect(handler).toHaveBeenCalledTimes(1);
    });

    /** The swap target itself is the element that carries the action, not only a descendant. */
    it('runs a mount action on the settled element itself', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<div id="settled" data-on-mount="${name}"></div>`;
        const settled = document.getElementById('settled');
        settled.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

        expect(handler).toHaveBeenCalledTimes(1);
        expect(handler.mock.calls[0][0]).toBe(settled);
    });

    it('runs an htmx action when the element it is on finishes a request', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<button data-hx-after-request="${name}"></button>`;
        document.querySelector('button').dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {successful: true},
        }));

        expect(handler).toHaveBeenCalledTimes(1);
        expect(handler.mock.calls[0][1].detail.successful).toBe(true);
    });

    /**
     * A swap during the request can take the element out of the page, and htmx then fires the
     * event on the first ancestor still in it, with the element in the request's config. Run for
     * Real's footer is swapped by the dry run's last progress push this way.
     */
    it('runs an htmx action when its element left the page before the request finished', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<div id="footer"><button data-hx-after-request="${name}"></button></div>`;
        const footer = document.getElementById('footer');
        const button = footer.querySelector('button');
        footer.innerHTML = '<span>Swapped in while the request ran.</span>';
        const detail = {successful: true, requestConfig: {elt: button}};
        button.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail}));
        footer.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail}));

        expect(handler).toHaveBeenCalledTimes(1);
        expect(handler.mock.calls[0][0]).toBe(button);
        expect(handler.mock.calls[0][1].detail.successful).toBe(true);
    });

    /**
     * A handler that takes its own element out of the page, as Run for Real does when it opens
     * the real run's monitor in place of the dry run's, leads htmx to fire the event again on
     * the first ancestor still in the page, and the action has run for that request already.
     */
    it('runs an htmx action once when its own handler took the element out of the page', () => {
        const name = uniqueAction();
        document.body.innerHTML = `<div id="anchor"><div id="modal"><button data-hx-after-request="${name}"></button></div></div>`;
        const anchor = document.getElementById('anchor');
        const button = anchor.querySelector('button');
        const handler = vi.fn(() => document.getElementById('modal').remove());
        registerActions({[name]: handler});
        const detail = {successful: true, requestConfig: {elt: button}};

        button.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail}));
        anchor.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail}));

        expect(handler).toHaveBeenCalledTimes(1);
    });

    /** An element still in the page answers once, though htmx names it in the config too. */
    it('runs an htmx action once for an element still in the page', () => {
        const name = uniqueAction();
        const handler = vi.fn();
        registerActions({[name]: handler});

        document.body.innerHTML = `<button data-hx-after-request="${name}"></button>`;
        const button = document.querySelector('button');
        button.dispatchEvent(new CustomEvent('htmx:afterRequest', {bubbles: true, detail: {requestConfig: {elt: button}}}));

        expect(handler).toHaveBeenCalledTimes(1);
    });
});
