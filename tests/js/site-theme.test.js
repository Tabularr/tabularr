/**
 * Tests for the theme the two hosts of the website share.
 *
 * Mirrors: site/public/assets/theme.js
 */

import {readFileSync} from "node:fs";
import {runInNewContext} from "node:vm";
import {describe, expect, it} from "vitest";

const source = readFileSync("site/public/assets/theme.js", "utf8");

/**
 * Runs theme.js as a page on a host does, with its cookies and its storage, and answers the theme
 * it applied, the cookies it wrote and what is left in storage.
 *
 * @param {{host?: string, cookie?: string, stored?: string | null, blocked?: boolean, press?: string}} page
 */
function load({host = "tabularr.com", cookie = "", stored = null, blocked = false, press = ""} = {}) {
    const written = [];
    const storage = new Map(stored === null ? [] : [["tabularr-site-theme", stored]]);
    const dataset = {theme: "dark"};
    const context = {
        document: {
            documentElement: {dataset},
            get cookie() {
                return [cookie, ...written.map((one) => one.split(";")[0])].filter(Boolean).join("; ");
            },
            set cookie(value) {
                written.push(value);
            },
        },
        window: {location: {hostname: host}},
        localStorage: {
            getItem: (key) => {
                if (blocked) {
                    throw new Error("blocked");
                }
                return storage.get(key) ?? null;
            },
            removeItem: (key) => storage.delete(key),
        },
    };
    runInNewContext(source, context);
    if (press !== "") {
        context.siteTheme.save(press);
    }
    return {theme: dataset.theme, js: dataset.js, written, storage};
}

describe("the website's theme", () => {
    it("opens dark and writes nothing until the visitor chooses", () => {
        const page = load();

        expect(page).toMatchObject({theme: "dark", js: "on", written: []});
    });

    it("is one cookie for both hosts of the website", () => {
        for (const host of ["tabularr.com", "presets.tabularr.com"]) {
            expect(load({host, press: "light"}).written).toEqual(["tabularr-theme=light; Path=/; Max-Age=31536000; SameSite=Lax; Domain=tabularr.com; Secure"]);
            expect(load({host, cookie: "a=b; tabularr-theme=light; c=d"}).theme).toBe("light");
        }
    });

    it("stays with any other host", () => {
        for (const host of ["127.0.0.1", "localhost", "nottabularr.com", "tabularr.com.example.org"]) {
            expect(load({host, press: "dark"}).written).toEqual(["tabularr-theme=dark; Path=/; Max-Age=31536000; SameSite=Lax"]);
        }
    });

    it("reads only the two values", () => {
        for (const cookie of ["tabularr-theme=blue", "tabularr-theme=lightish", "tabularr-theme=", "x-tabularr-theme=light"]) {
            expect(load({cookie}).theme).toBe("dark");
        }
    });

    it("takes over a choice from this host's storage once", () => {
        const moved = load({stored: "light"});
        expect(moved.theme).toBe("light");
        expect(moved.written).toHaveLength(1);
        expect(moved.storage.size).toBe(0);

        const newer = load({stored: "light", cookie: "tabularr-theme=dark"});
        expect(newer).toMatchObject({theme: "dark", written: []});
        expect(newer.storage.size).toBe(0);
        expect(load({stored: "blue"})).toMatchObject({theme: "dark", written: []});
    });

    it("works where storage is blocked", () => {
        expect(load({blocked: true, cookie: "tabularr-theme=light"}).theme).toBe("light");
    });
});
