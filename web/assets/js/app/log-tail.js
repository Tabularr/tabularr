/** Incremental log reads shared by the settings and task viewers. */

import {requestJson} from "app/json-request";

/**
 * Follows one source while visible, with bounded catch-up and error backoff.
 * @param {{url: (offset: number, identity: string) => string, active: () => boolean, chunk: (data: any) => void, missing?: () => void, error?: (error: any) => void}} options
 */
export function createLogFollower(options) {
    let offset = -1;
    let identity = "";
    let generation = 0;
    let disposed = false;
    let request = null;
    let backoff = 2000;
    let nextAllowed = 0;

    async function tick() {
        if (disposed || request || document.hidden || !options.active() || Date.now() < nextAllowed) {
            return;
        }
        const current = generation;
        const controller = new AbortController();
        request = controller;
        try {
            for (let i = 0; i < 8; i++) {
                if (disposed || current !== generation || document.hidden || !options.active()) {
                    return;
                }
                const response = await requestJson(options.url(offset, identity), {headers: {Accept: "application/json"}, signal: controller.signal});
                if (disposed || current !== generation || !options.active()) {
                    return;
                }
                if (response.status === 404) {
                    options.missing?.();
                    return;
                }
                if (!response.ok) {
                    throw new Error(response.message);
                }
                const data = response.data?.data;
                if (disposed || current !== generation || !options.active()) {
                    return;
                }
                if (!data || typeof data.nextOffset !== "number") {
                    throw new Error("Log read returned no offset");
                }
                offset = data.nextOffset;
                identity = String(data.identity || "");
                backoff = 2000;
                nextAllowed = 0;
                options.chunk(data);
                if (!data.truncated) {
                    return;
                }
            }
        } catch (error) {
            if (!controller.signal.aborted && current === generation && !disposed) {
                nextAllowed = Date.now() + backoff;
                backoff = Math.min(backoff * 2, 30000);
                options.error?.(error);
            }
        } finally {
            if (request === controller) {
                request = null;
            }
        }
    }

    function cancel() {
        generation++;
        request?.abort();
        request = null;
    }

    function reset() {
        cancel();
        offset = -1;
        identity = "";
        nextAllowed = 0;
        backoff = 2000;
    }

    function visibilityChanged() {
        if (document.hidden) {
            cancel();
        } else {
            void tick();
        }
    }

    const timer = setInterval(() => void tick(), 2000);
    document.addEventListener("visibilitychange", visibilityChanged);
    return {
        tick, reset, cancel,
        dispose() {
            disposed = true;
            cancel();
            clearInterval(timer);
            document.removeEventListener("visibilitychange", visibilityChanged);
        },
    };
}
