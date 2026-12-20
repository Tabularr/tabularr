/**
 * Corrects the vendored Shaka Player in web/assets/shaka, as tools/shaka.json lists.
 *
 *   node tools/correct-shaka.mjs
 *
 * Shaka packages the MPEG-TS pieces of a copied video again as MP4 parts in the browser, and the
 * version Tabularr ships does it wrong for a video encoded with open GOPs, as x265 writes unless it
 * is told otherwise. An HEVC video stopped at its second keyframe in Safari and in the window of the
 * Mac app, and lost a few pictures at each keyframe in every browser. Each correction in the list says what
 * it is for, and tests/js/shaka-open-gop.test.js fails without it.
 *
 * To take a newer version, put its file in place, write its version and its SHA-256 into
 * tools/shaka.json, and run that test. Where it passes on the file as published, empty the list
 * of corrections. Where it fails, write the corrections for the
 * new file, because the short names in it change with each version, and run this.
 */

import {createHash} from "node:crypto";
import {readFileSync, writeFileSync} from "node:fs";
import {dirname, join} from "node:path";
import {fileURLToPath} from "node:url";

const ROOT = dirname(dirname(fileURLToPath(import.meta.url)));
const pin = JSON.parse(readFileSync(join(ROOT, "tools/shaka.json"), "utf8"));
const path = join(ROOT, pin.file);

let code = readFileSync(path, "utf8");
if (createHash("sha256").update(code).digest("hex") !== pin.upstream) {
    console.error(`${pin.file} is not Shaka Player ${pin.version} as published. Put that file in place first.`);
    process.exit(1);
}
for (const {why, from, to} of pin.corrections) {
    if (code.split(from).length !== 2) {
        console.error(`This correction names text the file does not hold exactly once: ${why}`);
        process.exit(1);
    }
    code = code.replace(from, () => to);
}
writeFileSync(path, code);
console.log(`Corrected ${pin.file} in ${pin.corrections.length} places.`);
