/**
 * Builds the vendored JASSUB in web/assets/js from the npm packages tools/jassub.json pins.
 *
 *   node tools/build-jassub.mjs
 *
 * It downloads each package at its pinned version, refuses one whose bytes differ from the pinned
 * integrity, and writes the files and their hashes. The renderer and the worker are bundled, because
 * the app has no build step of its own. The WebAssembly, the modules that load it, and the font are
 * copied as published.
 *
 * Three things differ from upstream. The worker makes no remote font query, which the Content Security
 * Policy refuses, and no source map is named, because none is shipped. The renderers ask for no
 * low-latency (`desynchronized`) canvas, because Chromium shows a WebGL canvas that asks for one as
 * opaque, so every ASS track played over a black picture in Chrome, Brave, and Vivaldi, and a
 * subtitle canvas gains nothing from the hint, because it is redrawn for each video frame and has to
 * reach the screen with that frame. Firefox ignores the hint.
 *
 * To take a newer version, change the versions and integrities in tools/jassub.json, read which libass
 * the new version builds at https://github.com/ThaUnknown/jassub/tree/main/lib and name it there, run
 * this, update the entries in deploy/notices/components.json, and play an ASS track in a browser built
 * on Chromium and in Firefox and look at the screen, because a screenshot that the browser takes of its
 * own page composes the page again and shows the video under a canvas that the screen shows as black.
 * The browser test tests/Visual/jassub-canvas.spec.js checks what it can of that: what the worker asks
 * for when it opens its canvas, where the canvas sits, and that what it draws is see-through.
 */

import {createHash} from "node:crypto";
import {mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from "node:fs";
import {tmpdir} from "node:os";
import {dirname, join} from "node:path";
import {fileURLToPath} from "node:url";
import {gunzipSync} from "node:zlib";
import {rolldown} from "rolldown";

const ROOT = dirname(dirname(fileURLToPath(import.meta.url)));
const PIN = join(ROOT, "tools/jassub.json");
const OUTPUT = "web/assets/js/";

const REMOTE_FONT_QUERY = /async _queryRemoteFont\(postscriptNames\) \{[\s\S]*?\n {4}\}\n/;
const REMOTE_FONT_IMPORT = "import { queryRemoteFonts } from 'lfa-ponyfill';\n";
const SOURCE_MAP = /\n?\/\/# sourceMappingURL=.*\s*$/;
const MODULE_PATH = /^\/\/ [^\n]*?\/node_modules\//gm;
const LOW_LATENCY = /desynchronized:\s*true/g;
const RENDERERS = ["2d-renderer.js", "webgl1-renderer.js", "webgl2-renderer.js"];

/** @param {Uint8Array} bytes @param {string} algorithm @param {import("node:crypto").BinaryToTextEncoding} encoding */
const digest = (bytes, algorithm, encoding) => createHash(algorithm).update(bytes).digest(encoding);

/**
 * Each regular file of a tar, by its path inside the package folder.
 *
 * @param {Buffer} tar
 * @returns {Map<string, Buffer>}
 */
function filesOf(tar) {
    const files = new Map();
    for (let at = 0; at + 512 <= tar.length && tar[at] !== 0;) {
        const text = (from, length) => tar.toString("utf8", at + from, at + from + length).replace(/\0.*$/s, "");
        const size = parseInt(text(124, 12).trim() || "0", 8);
        const path = (text(345, 155) ? text(345, 155) + "/" : "") + text(0, 100);
        if ((tar[at + 156] === 0 || tar[at + 156] === 48) && path.startsWith("package/") && !path.includes("..")) {
            files.set(path.slice("package/".length), tar.subarray(at + 512, at + 512 + size));
        }
        at += 512 + Math.ceil(size / 512) * 512;
    }

    return files;
}

/** @param {string} name @param {{version: string, integrity: string}} pin */
async function download(name, pin) {
    const url = `https://registry.npmjs.org/${name}/-/${name}-${pin.version}.tgz`;
    const answer = await fetch(url);
    if (!answer.ok) {
        throw new Error(`${url} answered ${answer.status}`);
    }
    const bytes = new Uint8Array(await answer.arrayBuffer());
    const actual = "sha512-" + digest(bytes, "sha512", "base64");
    if (actual !== pin.integrity) {
        throw new Error(`${url} is not the pinned package.\n  pinned ${pin.integrity}\n  actual ${actual}`);
    }

    return filesOf(gunzipSync(bytes));
}

/**
 * @param {string} input
 * @param {string[]} modules
 * @param {import("rolldown").OutputOptions} output
 */
async function bundle(input, modules, output) {
    const build = await rolldown({input, resolve: {modules}, logLevel: "silent", platform: "browser"});
    const {output: chunks} = await build.generate({...output, codeSplitting: false, minify: false});
    await build.close();
    if (chunks.length !== 1) {
        throw new Error(`${input} became ${chunks.length} files`);
    }

    // The bundler names each module by its path from the working directory, which runs through
    // this build's temporary folder, so the names start at node_modules and a rebuild from the same
    // pins writes the same bytes.
    return chunks[0].code.replace(SOURCE_MAP, "").replace(MODULE_PATH, "// node_modules/") + "\n";
}

const pin = JSON.parse(readFileSync(PIN, "utf8"));
const work = mkdtempSync(join(tmpdir(), "tabularr-jassub-"));
try {
    const packages = new Map();
    for (const [name, wanted] of Object.entries(pin.packages)) {
        const files = await download(name, wanted);
        packages.set(name, files);
        for (const [path, bytes] of files) {
            const target = join(work, "node_modules", name, path);
            mkdirSync(dirname(target), {recursive: true});
            writeFileSync(target, bytes);
        }
    }
    const jassub = packages.get("jassub");
    const modules = [join(work, "node_modules")];
    const dist = join(work, "node_modules/jassub/dist");

    const workerFile = join(dist, "worker/worker.js");
    const worker = readFileSync(workerFile, "utf8");
    if (!REMOTE_FONT_QUERY.test(worker) || !worker.includes(REMOTE_FONT_IMPORT)) {
        throw new Error("worker.js no longer holds the remote font query this build takes out");
    }
    writeFileSync(workerFile, worker.replace(REMOTE_FONT_IMPORT, "").replace(REMOTE_FONT_QUERY, "async _queryRemoteFont(postscriptNames) {\n        return;\n    }\n"));
    for (const name of RENDERERS) {
        const file = join(dist, "worker/renderers", name);
        const renderer = readFileSync(file, "utf8");
        if ((renderer.match(LOW_LATENCY) ?? []).length !== 1) {
            throw new Error(`${name} no longer asks for a low-latency canvas exactly once, so read how it opens its canvas before building`);
        }
        writeFileSync(file, renderer.replace(LOW_LATENCY, "desynchronized: false"));
    }

    const banner = `/* JASSUB ${pin.packages.jassub.version}, built by tools/build-jassub.mjs. */`;
    /** @type {Record<string, string|Buffer>} */
    const written = {
        "jassub.js": await bundle(join(dist, "jassub.js"), modules, {format: "iife", name: "JASSubModule", exports: "named", banner}),
        "jassub-worker-bundle.js": await bundle(workerFile, modules, {format: "esm", banner}),
        "jassub-worker.js": jassub.get("dist/wasm/jassub-worker.js").toString("utf8").replace(SOURCE_MAP, "\n"),
        "jassub-worker-modern.js": jassub.get("dist/wasm/jassub-worker-modern.js").toString("utf8").replace(SOURCE_MAP, "\n"),
        "jassub-worker.wasm": jassub.get("dist/wasm/jassub-worker.wasm"),
        "jassub-worker-modern.wasm": jassub.get("dist/wasm/jassub-worker-modern.wasm"),
        "jassub-default.woff2": jassub.get("dist/default.woff2"),
    };
    pin.files = {};
    for (const [name, content] of Object.entries(written)) {
        const bytes = Buffer.from(content);
        writeFileSync(join(ROOT, OUTPUT, name), bytes);
        pin.files[OUTPUT + name] = digest(bytes, "sha256", "hex");
    }
    writeFileSync(PIN, JSON.stringify(pin, null, 4) + "\n");
    console.log(`Built JASSUB ${pin.packages.jassub.version}, ${Object.keys(written).length} files`);
} finally {
    rmSync(work, {recursive: true, force: true});
}
