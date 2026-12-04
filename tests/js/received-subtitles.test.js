import {afterEach, describe, expect, it, vi} from "vitest";

vi.mock("app/csrf", async (importOriginal) => ({
    ...await importOriginal(),
    postJson: vi.fn(),
}));

import {postJson} from "app/csrf";
import {crc32Hex, receiveSubtitle} from "app/received-subtitles";

const reply = (body, status = 200) => new Response(JSON.stringify(body), {
    status, headers: {"Content-Type": "application/json"},
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.mocked(postJson).mockReset();
});

describe("received subtitles", () => {
    it("uses the same CRC-32 as the staging endpoint", () => {
        expect(crc32Hex(new TextEncoder().encode("123456789"))).toBe("cbf43926");
    });

    it("transfers chunks before requesting the matched analysis", async () => {
        const id = "a".repeat(32);
        vi.mocked(postJson)
            .mockResolvedValueOnce(reply({ok: true, data: {id, chunk_bytes: 4}}))
            .mockResolvedValueOnce(reply({ok: true, data: {id, video_id: 7}}));
        globalThis.fetch = vi.fn().mockImplementation(() => Promise.resolve(reply({ok: true, data: {received: 4, complete: false}})));
        const file = new File(["12345678"], "Episode.en.srt");

        const analysis = await receiveSubtitle(file, {video_ids: [7], folder_path: ""});

        expect(analysis.video_id).toBe(7);
        expect(postJson).toHaveBeenNthCalledWith(1, "/ui/subtitles/received", {
            name: "Episode.en.srt", size: 8, mtime: file.lastModified,
        }, expect.any(Function));
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        expect(globalThis.fetch.mock.calls[0][0]).toBe(`/ui/subtitles/received/${id}?offset=0`);
        expect(globalThis.fetch.mock.calls[0][1].headers["X-Upload-Checksum"]).toBe(crc32Hex(new TextEncoder().encode("1234")));
        expect(globalThis.fetch.mock.calls[1][0]).toBe(`/ui/subtitles/received/${id}?offset=4`);
        expect(postJson).toHaveBeenNthCalledWith(2, `/ui/subtitles/received/${id}/analyze`, {
            video_ids: [7], folder_path: "", placed_video_id: null,
        }, expect.any(Function));
    });

    it("discards staged bytes when a chunk fails", async () => {
        const id = "b".repeat(32);
        vi.mocked(postJson)
            .mockResolvedValueOnce(reply({ok: true, data: {id, chunk_bytes: 4}}))
            .mockResolvedValueOnce(reply({ok: true}));
        globalThis.fetch = vi.fn().mockResolvedValue(reply({ok: false, error: "Checksum mismatch."}, 422));

        await expect(receiveSubtitle(new File(["text"], "Episode.en.srt"), {video_ids: [7], folder_path: ""}))
            .rejects.toThrow("Checksum mismatch.");

        expect(postJson).toHaveBeenNthCalledWith(2, "/ui/subtitles/received/discard", {ids: [id]}, expect.any(Function));
    });

    it("cancels and discards a transfer when its modal closes", async () => {
        const id = "c".repeat(32);
        vi.mocked(postJson)
            .mockResolvedValueOnce(reply({ok: true, data: {id, chunk_bytes: 4}}))
            .mockResolvedValueOnce(reply({ok: true}));
        globalThis.fetch = vi.fn();

        await expect(receiveSubtitle(new File(["text"], "Episode.en.srt"), {video_ids: [7], folder_path: ""}, null, () => true))
            .rejects.toThrow("canceled");

        expect(globalThis.fetch).not.toHaveBeenCalled();
        expect(postJson).toHaveBeenNthCalledWith(2, "/ui/subtitles/received/discard", {ids: [id]}, expect.any(Function));
    });
});
