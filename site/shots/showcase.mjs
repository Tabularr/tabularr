/**
 * The check that the app the shots run against is the showcase and nothing else.
 *
 * The runner calls `GET /api/v1/system/status` with the token in `SITE_SHOTS_TOKEN`. The
 * answer names the calling token's label, and only a token labeled SHOWCASE_MARKER passes.
 * A token lives in one data root's database, so the label marks the showcase's data root.
 */

/** The label of the showcase's API token, which holds the `system:read` scope. */
export const SHOWCASE_MARKER = "Showcase screenshots";

/**
 * Why a status answer is not the showcase's, or null when it is.
 *
 * @param {number} status The HTTP status of the answer.
 * @param {unknown} body The parsed JSON body, or null when it was not JSON.
 * @returns {string|null}
 */
export function showcaseProblem(status, body) {
    if (status !== 200) {
        return `GET /api/v1/system/status answered ${status}, so SITE_SHOTS_TOKEN is not a token of this app with system:read`;
    }

    // The answer names the caller's kind in `type` and its token in `name`. An app from before
    // 2026-11-25 says `kind` and `label`.
    const caller = /** @type {{data?: {caller?: {type?: unknown, kind?: unknown, name?: unknown, label?: unknown}}}|null} */ (body)?.data?.caller;
    const name = caller?.name ?? caller?.label;
    if ((caller?.type ?? caller?.kind) !== "token" || name !== SHOWCASE_MARKER) {
        const label = typeof name === "string" ? name : "";
        return `the token's label is "${label}", and only the showcase's token is labeled "${SHOWCASE_MARKER}"`;
    }

    return null;
}

/**
 * Refuses to go on unless `SITE_SHOTS_URL` answers as the showcase.
 *
 * @param {NodeJS.ProcessEnv} env
 * @returns {Promise<string>} The showcase's address.
 */
export async function assertShowcase(env) {
    const url = (env.SITE_SHOTS_URL || "").replace(/\/+$/, "");
    const token = env.SITE_SHOTS_TOKEN || "";
    if (url === "") {
        throw new Error("SITE_SHOTS_URL is not set. The shots run only against the showcase app, and nothing names it by default.");
    }
    if (token === "") {
        throw new Error("SITE_SHOTS_TOKEN is not set. Mint a token labeled \"" + SHOWCASE_MARKER + "\" with system:read on the showcase.");
    }

    const response = await fetch(url + "/api/v1/system/status", {
        headers: {Authorization: "Bearer " + token, Accept: "application/json"},
        redirect: "error",
    });
    const body = await response.json().catch(() => null);
    const problem = showcaseProblem(response.status, body);
    if (problem !== null) {
        throw new Error(`${url} is not the showcase: ${problem}.`);
    }

    return url;
}
