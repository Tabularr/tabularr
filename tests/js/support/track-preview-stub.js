/** The address Edit Tracks asks for the result of its presets. */
const PREVIEW_URL = "/partials/ctx-dialog/edit-tracks/preview";

/**
 * Answers each preview request of Edit Tracks and leaves every other request to the fetch that
 * was there. `answer` takes the request and returns the payload, or a promise of it.
 *
 * @param {(request: {file_ids: string[], presets: object[]}) => unknown} answer
 * @returns {{asked: Array<{file_ids: string[], presets: object[]}>, restore: () => void}}
 */
export function stubTrackPreview(answer) {
    const before = globalThis.fetch;
    const asked = [];
    globalThis.fetch = async (url, init) => {
        if (String(url) !== PREVIEW_URL) {
            return before(url, init);
        }
        const request = JSON.parse(init.body.get("preview_request"));
        asked.push(request);
        return new Response(`<script type="application/json" data-preview-payload>${JSON.stringify(await answer(request))}</script>`);
    };
    return {asked, restore: () => { globalThis.fetch = before; }};
}
