/**
 * The shipped htmx in jsdom, over an XMLHttpRequest whose answers wait for the test.
 *
 * A test releases each answer with `answer()`, in any order, so it can make a late answer
 * arrive after an early one, as a slow server does.
 */

import {readFileSync} from "node:fs";
import path from "node:path";

/** @type {FakeRequest[]} Every request htmx sent, answered or not. */
export const sent = [];

/** An XMLHttpRequest whose answer waits for `answer()`. */
class FakeRequest {
    constructor() {
        this.readyState = 0;
        this.status = 0;
        this.response = "";
        this.responseText = "";
        this.responseURL = "";
        this.method = "";
        this.url = "";
        this.body = "";
        this.answered = false;
        /** @type {Record<string, Function[]>} */
        this.listeners = {};
        this.upload = {addEventListener() {}};
    }

    open(method, url) {
        this.method = method;
        this.url = url;
        this.responseURL = new URL(url, window.location.href).href;
    }

    setRequestHeader() {}

    overrideMimeType() {}

    addEventListener(name, listener) {
        (this.listeners[name] ||= []).push(listener);
    }

    getAllResponseHeaders() {
        return "content-type: text/html\r\n";
    }

    getResponseHeader(name) {
        return name.toLowerCase() === "content-type" ? "text/html" : null;
    }

    send(body) {
        this.body = String(body ?? "");
        sent.push(this);
    }

    abort() {}

    /**
     * @param {string} html
     * @param {number} [status]
     */
    answer(html, status = 200) {
        this.answered = true;
        this.readyState = 4;
        this.status = status;
        this.response = html;
        this.responseText = html;
        this.onload?.();
        (this.listeners.loadend || []).forEach((listener) => listener({}));
    }
}

/**
 * The requests of one method htmx sent that have no answer yet.
 *
 * @param {string} method
 * @returns {FakeRequest[]}
 */
export const unanswered = (method) => sent.filter((request) => !request.answered && request.method === method);

/** Loads the shipped htmx as `window.htmx`, over the waiting XMLHttpRequest. */
export function installRealHtmx() {
    window.XMLHttpRequest = /** @type {any} */ (FakeRequest);
    // htmx leaves out the XPath result type, which a browser defaults and jsdom requires.
    const expression = new XPathEvaluator().createExpression("/*");
    const evaluate = Object.getPrototypeOf(expression).evaluate;
    Object.getPrototypeOf(expression).evaluate = function (node, type = 0, result = null) {
        return evaluate.call(this, node, type, result);
    };
    const source = readFileSync(path.resolve(__dirname, "../../../web/assets/htmx/htmx.min.js"), "utf8");
    window.htmx = new Function(`${source}
return htmx;`)();
    window.htmx.config.defaultSettleDelay = 0;
}
