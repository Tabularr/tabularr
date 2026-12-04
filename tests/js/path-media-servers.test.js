/**
 * Tests for path-media-servers.js, the one reader of the connections each library path names.
 *
 * Mirrors: web/assets/js/app/path-media-servers.js
 */

import {afterEach, describe, expect, it} from "vitest";
import {connectionCovers, mediaServerCovers} from "app/path-media-servers";

const ALL = ["servarr", "plex", "jellyfin", "emby"];

/** @param {string} pathSources each library path's sources, as JSON */
function renderBar(pathSources) {
    document.body.innerHTML = `<div id="path-nav-bar" data-library-path-sources='${pathSources}'></div>`;
}

afterEach(() => {
    document.body.innerHTML = "";
});

describe("mediaServerCovers()", () => {
    it("covers a folder whose path names an available server", () => {
        renderBar('{"/media/plex": ["plex"], "/media/none": ["servarr"]}');

        expect(mediaServerCovers("/media/plex/Heat (1995)", ALL)).toBe(true);
        expect(mediaServerCovers("/media/plex", ["jellyfin"])).toBe(false);
        expect(mediaServerCovers("/media/none", ALL)).toBe(false);
    });

    it("covers nothing for a folder outside every path, a sibling sharing a prefix included", () => {
        renderBar('{"/media/plex": ["plex"]}');

        expect(mediaServerCovers("/media/plex-old/Heat (1995)", ALL)).toBe(false);
        expect(mediaServerCovers("/elsewhere", ALL)).toBe(false);
        expect(mediaServerCovers("", ALL)).toBe(false);
    });

    it("compares in one separator convention and ignores a trailing slash", () => {
        renderBar('{"C:\\\\media\\\\movies\\\\": ["Plex"]}');

        expect(mediaServerCovers("C:/media/movies/Heat (1995)/", ALL)).toBe(true);
    });

    it("covers nothing when the page has no path bar or the attribute is not a map", () => {
        expect(mediaServerCovers("/media/plex", ALL)).toBe(false);

        renderBar("not json");
        expect(mediaServerCovers("/media/plex", ALL)).toBe(false);

        renderBar('["/media/plex"]');
        expect(mediaServerCovers("/media/plex", ALL)).toBe(false);
    });
});

describe("connectionCovers()", () => {
    it("covers a folder whose path names a media manager or a media server that is available", () => {
        renderBar('{"/media/managed": ["servarr"], "/media/served": ["emby"], "/media/none": []}');

        expect(connectionCovers("/media/managed/Heat (1995)", ALL)).toBe(true);
        expect(connectionCovers("/media/managed", ["emby"])).toBe(false);
        expect(connectionCovers("/media/served", ["emby"])).toBe(true);
        expect(connectionCovers("/media/none", ALL)).toBe(false);
        expect(connectionCovers("/elsewhere", ALL)).toBe(false);
    });
});
