/** Settles JSON requests with one success or failure result. */
import {extractErrorMessage, NO_REASON, NOT_REACHED} from "app/core";
import {csrfHeaders, postForm, postJson} from "app/csrf";
import {FRESH_FETCH_CACHE} from "app/fresh-requests";

/** @typedef {{ok: boolean, data: any, message: string, status: number}} JsonResult */
/** @typedef {RequestInit & {form?: Record<string, string|number>|FormData|URLSearchParams, json?: unknown}} JsonOptions */

/**
 * Sends a request and settles transport, body, HTTP and application failures.
 * @param {string} url @param {JsonOptions} [options] @param {typeof fetch} [fetchImpl]
 * @returns {Promise<JsonResult>}
 */
export async function requestJson(url, options = {}, fetchImpl = globalThis.fetch) {
    let status = 0;
    try {
        const {form, json, ...init} = options;
        const headers = init.headers instanceof Headers || Array.isArray(init.headers)
            ? Object.fromEntries(new Headers(init.headers)) : {...init.headers};
        const method = String(init.method || (form !== undefined || json !== undefined ? "POST" : "GET")).toUpperCase();
        let response;
        if (method === "POST" && form !== undefined) {
            response = await postForm(url, form, {}, (target, transport) =>
                fetchImpl(target, {...init, ...transport, headers: mergeHeaders(headers, transport.headers)}));
        } else if (method === "POST" && (json !== undefined || init.body === undefined)) {
            response = await postJson(url, json === undefined ? {} : json, (target, transport) =>
                fetchImpl(target, {...init, ...transport, headers: mergeHeaders(headers, transport.headers)}));
        } else {
            // Past the browser's cache unless the caller names a mode, so tabs that read one
            // address at once are answered together. See app/fresh-requests.
            response = await fetchImpl(url, {
                credentials: "same-origin", cache: FRESH_FETCH_CACHE, ...init, method,
                headers: mergeHeaders({...(json === undefined ? {} : {"Content-Type": "application/json"}), ...headers}, method === "GET" ? {} : csrfHeaders()),
                ...(json === undefined ? {} : {body: JSON.stringify(json)}),
            });
        }
        status = response.status;
        const data = await response.json();
        if (!response.ok || data?.ok === false) {
            return {ok: false, data, message: extractErrorMessage(data), status};
        }
        return {ok: true, data, message: "", status};
    } catch {
        // No status means the request never got an answer, and a status means an answer came
        // whose body could not be read, which names no reason.
        return {ok: false, data: null, message: status === 0 ? NOT_REACHED : NO_REASON, status};
    }
}

/**
 * The data of a lookup whose callers read `response.ok ? response.json() : null`.
 *
 * An HTTP error is null, which the lookup reads as no answer. A transport failure or an
 * unreadable 2xx body rejects into the caller's catch, so a lookup that acts on a miss, such as
 * the title-by-path scan, does not act on a request that never answered.
 * @param {JsonResult} result
 * @returns {any}
 */
export function lookupJson(result) {
    if (result.status >= 300) {
        return null;
    }
    if (result.data === null) {
        throw new Error(result.message);
    }
    return result.data;
}

/** Combines headers with the transport taking precedence regardless of case.
 * @param {Record<string, string>} extra @param {Record<string, string>} owned
 * @returns {Record<string, string>}
 */
function mergeHeaders(extra, owned) {
    const names = new Set(Object.keys(owned).map(name => name.toLowerCase()));
    return {...Object.fromEntries(Object.entries(extra).filter(([name]) => !names.has(name.toLowerCase()))), ...owned};
}
