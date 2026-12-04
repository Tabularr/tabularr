/**
 * Tests for the preset website's script taking a preset that Share… in Tabularr sends after the `#` of the
 * submission form's address. The address comes from the app's own `shareAddress()`, so the two halves are held
 * to one shape.
 *
 * Mirrors: presets/public/assets/presets.js
 */

import {readFileSync} from "node:fs";
import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {shareAddress} from "app/preset-share";

const PRESETS_JS = readFileSync("presets/public/assets/presets.js", "utf8");

const EVIL = '"><img src=x onerror=alert(1)><script>window.ran = 1</script>';
const FILE = JSON.stringify({version: 1, made_with: "0.1.0-beta", preset_type: "filter", name: "Quiet Ratings", config: {rules: [], additional_files: ""}}, null, 2);

/** The first step of /submit: the box for the file. */
const BOX = '<p data-share-note hidden></p><form method="post" action="/submit"><textarea id="ps-preset"></textarea></form>';

/** The step after the check: what the person says of it. */
const ABOUT = '<p data-share-note hidden></p><form class="ps-form" method="post" action="/submit/send">'
    + '<input id="ps-name" value="Quiet Ratings"><textarea id="ps-description"></textarea><input id="ps-words">'
    + '<select id="ps-category"><option value="">Choose one</option><option value="Audio">Audio</option><option value="Video">Video</option></select>'
    + '<input type="radio" name="license" value="CC0-1.0" checked><input type="radio" name="license" value="CC-BY-4.0"></form>';

/** Opens a page of the website at an address and runs its script. */
function open(address, html) {
    const url = new URL(address);
    history.replaceState(null, "", url.pathname + url.search + url.hash);
    document.body.innerHTML = html;
    new Function(PRESETS_JS)();
}

const said = (more = {}) => shareAddress({file: FILE, name: "Quiet Ratings", kind: "filter", description: "Finds the quiet ones.", category: "Video", license: "CC-BY-4.0", ...more});

beforeEach(() => {
    sessionStorage.clear();
    delete window.ran;
});

afterEach(() => {
    document.body.innerHTML = "";
    history.replaceState(null, "", "/");
});

describe("a preset shared from Tabularr", () => {
    it("fills the box from the address Share… opens, and takes it off the address", () => {
        open(said(), BOX);

        expect(document.getElementById("ps-preset").value).toBe(FILE);
        expect(document.querySelector("[data-share-note]").hidden).toBe(false);
        expect(window.location.hash).toBe("");
        expect(window.location.pathname).toBe("/submit");
    });

    it("keeps it across the sign-in and fills what the person said once the preset was checked", () => {
        open(said(), '<p>Sign in with GitHub</p>');
        open("https://presets.tabularr.com/submit", ABOUT);

        expect(document.getElementById("ps-description").value).toBe("Finds the quiet ones.");
        expect(document.getElementById("ps-category").value).toBe("Video");
        expect(document.querySelector("input[name='license']:checked").value).toBe("CC-BY-4.0");
        expect(document.getElementById("ps-name").value).toBe("Quiet Ratings");
    });

    it("puts markup in a field as text and runs none of it", () => {
        open(said({file: EVIL, description: EVIL, category: EVIL, license: EVIL}), BOX);
        open("https://presets.tabularr.com/submit", ABOUT);

        expect(document.getElementById("ps-description").value).toBe(EVIL);
        expect(document.getElementById("ps-category").value).toBe("");
        expect(document.querySelector("input[name='license']:checked").value).toBe("CC0-1.0");
        expect(document.querySelector("img, script")).toBeNull();
        expect(window.ran).toBeUndefined();
    });

    it("takes the largest preset the app sends", () => {
        const address = said({file: JSON.stringify({name: "Big", config: {rules: "x".repeat(67_000)}})});
        const fragment = address.length - address.indexOf("#");
        expect(fragment).toBeGreaterThan(89_000);
        expect(fragment).toBeLessThanOrEqual(90_000);

        open(address, BOX);

        expect(JSON.parse(document.getElementById("ps-preset").value).name).toBe("Big");
    });

    it("fills nothing from an address that Share… did not make", () => {
        open("https://presets.tabularr.com/submit#preset=" + encodeURIComponent(FILE), BOX);

        expect(document.getElementById("ps-preset").value).toBe("");
        expect(document.querySelector("[data-share-note]").hidden).toBe(true);
    });

    it("leaves what the person wrote in the box", () => {
        open(said(), '<p data-share-note hidden></p><textarea id="ps-preset">their own</textarea>');

        expect(document.getElementById("ps-preset").value).toBe("their own");
    });
});
