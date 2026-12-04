import {appState} from "app/state";

/** Supplies a catalog response while preserving each test's other HTTP fixtures.
 * @param {"filter"|"style"} builder
 * @param {() => Promise<void>} open
 */
export async function openBuilderFromFixture(builder, open) {
    const fetch = globalThis.fetch;
    const catalog = builder === "filter" ? appState.filterBuilderCatalog : appState.styleBuilderCatalog;
    globalThis.fetch = (url, options) => {
        if (url === "/ui/media/condition-catalog") {
            return Promise.resolve(new Response(JSON.stringify({ok: true, data: catalog}), {status: 200}));
        }
        return fetch(url, options);
    };
    try {
        await open();
    } finally {
        globalThis.fetch = fetch;
    }
}
