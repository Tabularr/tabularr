/**
 * Listening to the shell for this window rather than for its siblings.
 *
 * A Tauri event listener is a broadcast listener by default, and `emit_to` does not narrow
 * it. The Rust side addresses every window event with `emit_to(window.label(), …)`, which
 * `AppStartSurfaceDeploymentTest::testEveryShellEventIsAddressedToOneWindow` enforces, but
 * the filtering happens on the listener's declared target rather than on the emitter's.
 * `EventTarget::Any` short-circuits the emitter's filter, so an `Any` listener receives
 * every event in the process, `emit_to` included, and `Any` is what the JS
 * `listen(event, handler)` registers when no target is given.
 *
 * Without this module, dragging rows from one Tabularr window onto a folder in another
 * puts the Move and Copy question up in both windows, and answering it in one leaves the
 * other's dialog over a drop already dealt with. The drag highlight travels the same way,
 * painted in a window the cursor is nowhere near.
 *
 * A deliberate broadcast is not narrowed. A plain `emit` passes no filter, so a label-scoped
 * listener still receives it, and anything meant to reach every window loses nothing by
 * going through here.
 */

/**
 * Returns this window's label as the shell knows it, such as `main` or `win-2`.
 *
 * Three sources are tried, because the shape of `window.__TAURI__` depends on what the
 * runtime injected: the documented API, then the window API, then the internals the two are
 * built on. A webview offering none of them is the case this cannot answer for.
 *
 * @param {any} tauri `window.__TAURI__`, or null in a browser tab.
 * @returns {string} The label, or "" when it cannot be determined.
 */
export function currentWindowLabel(tauri) {
    /** @type {Array<() => unknown>} */
    const sources = [
        () => tauri?.webviewWindow?.getCurrentWebviewWindow?.()?.label,
        () => tauri?.window?.getCurrentWindow?.()?.label,
        () => (tauri?.internals ?? globalThis.__TAURI_INTERNALS__)?.metadata?.currentWebview?.label,
    ];

    for (const read of sources) {
        let label;
        try {
            label = read();
        } catch {
            // A getter that throws is a source that cannot answer rather than a failure,
            // and the next source may answer.
            continue;
        }

        if (typeof label === "string" && label !== "") {
            return label;
        }
    }

    return "";
}

/**
 * Listens for a shell event addressed to this window.
 *
 * @param {any} tauri `window.__TAURI__`, or null in a browser tab.
 * @param {string} event
 * @param {(event: any) => any} handler an async handler is accepted and common, because the
 *        quit bridge answers the shell over a `fetch`. Nothing awaits the return value.
 * @returns {boolean} Whether there was a shell to listen to.
 */
export function listenToThisWindow(tauri, event, handler) {
    const listen = tauri?.event?.listen;
    if (typeof listen !== "function") {
        return false;
    }

    const label = currentWindowLabel(tauri);

    // A window with no label listens anyway. Refusing would take drag-in, the quit answer
    // and the start-up splash away from a window that cannot name itself, while listening
    // unscoped costs a second window the duplicate this module removes. A single-window
    // session is unaffected.
    if (label === "") {
        listen(event, handler);

        return true;
    }

    // A bare string target is `{kind: "AnyLabel", label}` in the runtime, which is the shape
    // Rust's `emit_to(window.label(), …)` produces. The two have to match or nothing arrives,
    // and that silence looks like a shell that never emitted.
    listen(event, handler, {target: label});

    return true;
}
