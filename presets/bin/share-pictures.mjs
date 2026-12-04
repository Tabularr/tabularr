// Takes the picture that another website shows of a link to a preset: one for each of Tabularr's own, and one
// for each kind, which the presets people made share, since the host has no browser to take one.
//
//   node presets/bin/share-pictures.mjs TREE
//
// It runs after `build.php`, over the tree's own pages in Chrome, and asks no other host. A tree without the
// pictures works, and its links then show none.
import {spawn, execFileSync} from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import {chromium} from "playwright";

const PORT = 8867;
const SITE = `http://127.0.0.1:${PORT}`;

// The page without what a picture has no use for: the header, the bars, and the buttons.
const STYLE = `
    header.site, footer, .ps-bar, .ps-crumbs, .ps-actions, .ps-seg, .ps-side, .ps-tools, .ps-search, .ps-two, .ps-facts { display: none !important; }
    body { overflow: hidden; }
    .ps-preset { padding-top: 44px; }
    .ps-head { padding: 34px 0 20px; }
    .ps-layout { display: block; }
    .ps-title h1 { font-size: 52px; }
    .ps-lede { max-width: none; font-size: 24px; }
    .ps-meta { font-size: 19px; }
`;

const tree = path.resolve(process.argv[2] ?? "");
const web = ["public", "public_html"].map((name) => path.join(tree, name)).find((folder) => fs.existsSync(path.join(folder, "index.php")));
if (process.argv[2] === undefined || web === undefined) {
    console.error("Usage: node presets/bin/share-pictures.mjs TREE, with a tree that build.php wrote.");
    process.exit(1);
}
const presets = JSON.parse(execFileSync("php", ["-r", "print json_encode(array_map(fn($p) => [$p['id'], '/p/' . $p['id'] . '/' . $p['slug']], (require $argv[1])['presets']));", path.join(tree, "data", "presets.php")], {encoding: "utf8"}));
const pages = [...presets, ...["column", "filter", "style"].map((kind) => [kind, "/?kind=" + kind])];
const folder = path.join(web, "assets", "share");
fs.mkdirSync(folder, {recursive: true});

const server = spawn("php", ["-S", `127.0.0.1:${PORT}`, fileURLToPath(new URL("dev-router.php", import.meta.url))], {env: {...process.env, PRESET_TREE: tree}, stdio: "ignore"});
const browser = await chromium.launch({channel: "chrome", args: ["--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1"]});
try {
    const page = await browser.newPage({viewport: {width: 1200, height: 630}, colorScheme: "dark", bypassCSP: true});
    for (let tries = 0; ; tries++) {
        try {
            await page.goto(SITE + "/");
            break;
        } catch (error) {
            if (tries === 20) {
                throw error;
            }
            await new Promise((done) => { setTimeout(done, 250); });
        }
    }
    for (const [name, address] of pages) {
        const answer = await page.goto(SITE + address, {waitUntil: "networkidle"});
        if (answer.status() !== 200) {
            throw new Error(`${address} answered ${answer.status()}.`);
        }
        await page.addStyleTag({content: STYLE});
        await page.waitForTimeout(120);
        await page.screenshot({path: path.join(folder, name + ".jpg"), type: "jpeg", quality: 82});
    }
} finally {
    server.kill();
    await Promise.race([browser.close(), new Promise((done) => { setTimeout(done, 8000); })]);
}
fs.writeFileSync(path.join(tree, "data", "share.php"), "<?php\n\nreturn [" + pages.map(([name]) => `'${name}'`).join(", ") + "];\n");
const bytes = fs.readdirSync(folder).reduce((sum, name) => sum + fs.statSync(path.join(folder, name)).size, 0);
console.log(`${pages.length} pictures, ${(bytes / 1048576).toFixed(1)} MB, in ${folder}`);
process.exit(0);
