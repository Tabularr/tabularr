/** Decodes JSON payloads delivered by events and HTMX responses. */

/**
 * Parses string payloads and returns null for malformed JSON or an excluded primitive.
 * @param {unknown} detail @param {{objectOnly?: boolean}} [options]
 * @returns {any}
 */
export function parsePayload(detail, {objectOnly = false} = {}) {
    let payload = detail;
    if (typeof payload === "string") {
        try {
            payload = JSON.parse(payload);
        } catch {
            return null;
        }
    }
    return objectOnly && (!payload || typeof payload !== "object") ? null : payload;
}
