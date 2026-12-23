import {readFileSync} from "node:fs";
import {resolve} from "node:path";
import {beforeAll, describe, expect, it} from "vitest";

/**
 * The bundled Shaka Player keeps every picture of a piece that starts inside an open GOP.
 *
 * Tabularr copies the video of an MKV into MPEG-TS pieces that each start at a keyframe, and Shaka
 * packages each piece again as an MP4 part, because no browser takes HEVC in MPEG-TS. In an open
 * GOP, which x265 writes unless it is told otherwise, the pictures shown just before the keyframe
 * follow it in the file. Shaka 5.1.12 does not know their kind, and it leaves an empty sample in
 * place of each, which Safari and the window of the Mac app refuse. It also reads the kind of an
 * H.264 picture from the wrong byte, so a piece that starts with a keyframe other than an IDR picture
 * holds no point to start at. tools/shaka.json holds the corrections.
 *
 * Both pieces hold one second of FFmpeg's test picture, 12 pictures with a keyframe first.
 */

/** @param {string} name @returns {Uint8Array} */
const piece = (name) => new Uint8Array(readFileSync(resolve(__dirname, "../Fixtures/Hls", name)));

/** The samples of an MP4 part: whether each is a place to start at, and the kinds of its units. */
function samplesOf(part, kindOf) {
    const view = new DataView(part.buffer, part.byteOffset, part.byteLength);
    const boxes = {};
    const walk = (at, end) => {
        while (at + 8 <= end) {
            const size = view.getUint32(at);
            const type = String.fromCharCode(...part.subarray(at + 4, at + 8));
            if (["moof", "traf"].includes(type)) {
                walk(at + 8, at + size);
            }
            boxes[type] = {at: at + 8, end: at + size};
            at += size;
        }
    };
    walk(0, part.byteLength);

    const run = boxes.trun;
    const flags = view.getUint32(run.at) & 0xffffff;
    const count = view.getUint32(run.at + 4);
    let at = run.at + 8 + (flags & 0x1 ? 4 : 0) + (flags & 0x4 ? 4 : 0);
    let data = boxes.mdat.at;
    const samples = [];
    for (let index = 0; index < count; index++) {
        at += flags & 0x100 ? 4 : 0;
        const size = view.getUint32(at);
        at += 4;
        const sampleFlags = view.getUint32(at);
        at += 4 + (flags & 0x800 ? 4 : 0);
        const kinds = [];
        for (let unit = data; unit < data + size;) {
            kinds.push(kindOf(part[unit + 4]));
            unit += 4 + view.getUint32(unit);
        }
        data += size;
        samples.push({starts: (sampleFlags & 0x10000) === 0, kinds});
    }

    return samples;
}

describe("a piece of an open GOP in the bundled Shaka Player", () => {
    /** @type {*} */
    let shaka;

    beforeAll(() => {
        const code = readFileSync(resolve(__dirname, "../../web/assets/shaka/shaka-player.ui.min.js"), "utf8");
        const scope = /** @type {*} */ ({});
        new Function("window", "self", "globalThis", "module", "exports", "define", code)
            .call(scope, window, window, window, undefined, undefined, undefined);
        shaka = scope.shaka ?? /** @type {*} */ (window).shaka;
    });

    /** @param {string} name @param {string} codec */
    const packaged = async (name, codec) => {
        const mime = `video/mp2t; codecs="${codec}"`;
        const stream = {id: 1, type: "video", mimeType: "video/mp2t", codecs: codec, drmInfos: [], height: 64, width: 64, language: "und"};
        const out = await new shaka.transmuxer.TsTransmuxer(mime)
            .transmux(piece(name), stream, {startTime: 1, endTime: 2}, 3, "video");

        return new Uint8Array(out.data ?? out);
    };

    it("holds a picture in each sample of HEVC", async () => {
        const samples = samplesOf(await packaged("open-gop-hevc.mpegts", "hvc1.1.6.L30.90"), (byte) => (byte >> 1) & 0x3f);

        expect(samples).toHaveLength(12);
        expect(samples.map((sample) => sample.kinds.some((kind) => kind < 32))).toEqual(Array(12).fill(true));
        expect(samples.map((sample) => sample.starts)).toEqual([true, ...Array(11).fill(false)]);
        expect(samples.flatMap((sample) => sample.kinds).filter((kind) => kind === 8 || kind === 9).length).toBeGreaterThan(0);
    });

    it("starts H.264 at its keyframe, which is no IDR picture", async () => {
        const samples = samplesOf(await packaged("open-gop-h264.mpegts", "avc1.640014"), (byte) => byte & 0x1f);

        expect(samples).toHaveLength(12);
        expect(samples.flatMap((sample) => sample.kinds)).not.toContain(5);
        expect(samples.map((sample) => sample.starts)).toEqual([true, ...Array(11).fill(false)]);
    });
});
