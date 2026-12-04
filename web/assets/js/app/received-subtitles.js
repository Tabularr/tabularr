/** Transfer dropped subtitle bytes and ask the server to match each completed file. */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {csrfHeaders} from "app/csrf";

/** @param {Uint8Array} bytes @returns {string} */
export function crc32Hex(bytes) {
    let crc = 0xffffffff;
    for (const byte of bytes) {
        crc ^= byte;
        for (let bit = 0; bit < 8; bit += 1) {
            crc = (crc >>> 1) ^ ((crc & 1) ? 0xedb88320 : 0);
        }
    }
    return ((crc ^ 0xffffffff) >>> 0).toString(16).padStart(8, "0");
}

/** @param {import("app/json-request").JsonResult} response */
async function payloadOf(response) {
    const body = response.data;
    if (!response.ok || body?.ok !== true) {
        throw new Error(extractErrorMessage(body, "The subtitle could not be received."));
    }
    return body.data;
}

/**
 * @param {File} file
 * @param {{video_ids: number[], folder_path: string}} scope
 * @param {number | null} [placedVideoId]
 * @param {() => boolean} [shouldCancel]
 * @returns {Promise<Record<string, unknown>>}
 */
export async function receiveSubtitle(file, scope, placedVideoId = null, shouldCancel = () => false) {
    const created = await payloadOf(await requestJson("/ui/subtitles/received", {json: {name: file.name, size: file.size, mtime: file.lastModified}}));
    const id = String(created.id);
    const chunkBytes = Number(created.chunk_bytes);
    try {
        if (!/^[0-9a-f]{32}$/.test(id) || !Number.isSafeInteger(chunkBytes) || chunkBytes < 1) {
            throw new Error("The server returned an invalid transfer record.");
        }
        for (let offset = 0; offset < file.size; offset += chunkBytes) {
            if (shouldCancel()) {
                throw new Error("The subtitle transfer was canceled.");
            }
            const chunk = file.slice(offset, offset + chunkBytes);
            const checksum = crc32Hex(new Uint8Array(await chunk.arrayBuffer()));
            const response = await requestJson(`/ui/subtitles/received/${id}?offset=${offset}`, {
                method: "PUT",
                headers: {...csrfHeaders(), "X-Upload-Checksum": checksum},
                body: chunk,
            });
            await payloadOf(response);
        }
        if (shouldCancel()) {
            throw new Error("The subtitle transfer was canceled.");
        }
        return await payloadOf(await requestJson(`/ui/subtitles/received/${id}/analyze`, {json: {...scope, placed_video_id: placedVideoId}}));
    } catch (error) {
        await discardReceived([id]).catch(() => {});
        throw error;
    }
}

/** @param {string[]} ids */
export async function discardReceived(ids) {
    if (ids.length === 0) {
        return;
    }
    await payloadOf(await requestJson("/ui/subtitles/received/discard", {json: {ids}}));
}

/** @param {string} id @param {{video_ids: number[], folder_path: string}} scope @param {number} placedVideoId */
export async function assignReceived(id, scope, placedVideoId) {
    return payloadOf(await requestJson(`/ui/subtitles/received/${id}/analyze`, {json: {...scope, placed_video_id: placedVideoId}}));
}
