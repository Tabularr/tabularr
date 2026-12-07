/**
 * Where the detail band's Metadata line goes. It stays beside the tabs while it takes two lines
 * at most there, and otherwise moves under the tabs, to the top of the sheet, as one line, so
 * the tabs, the IDs, and the path never give way to it. The band says which with its
 * `data-metadata-place`, which media-detail-panel.css reads.
 *
 * Mirrors: web/assets/js/app/media-panel-sheet.js
 */

import {describe, expect, it, vi} from "vitest";

vi.mock("app/media-grid", () => ({getMediaGrid: () => null, onMediaGrid: () => () => {}}));

const {placeMetadataSources} = await import("app/media-panel-sheet");

/**
 * A detail band whose Metadata line measures `height` by `width` pixels at 14px a line.
 *
 * @param {number} height
 * @param {number} width
 * @returns {HTMLElement}
 */
function bandWithLine(height, width = 180) {
    document.body.innerHTML = `<div class="media-detail">
        <div class="media-detail__foot"><div class="media-detail__metadata">
            <p class="media-detail__metadata-line" style="line-height: 14px">Metadata from Sonarr, Plex, TheTVDB, and TMDB</p>
        </div></div>
        <div class="media-detail__sheet"><p class="media-detail__sheet-sources">Metadata from Sonarr, Plex, TheTVDB, and TMDB</p></div>
    </div>`;
    const line = /** @type {HTMLElement} */ (document.querySelector(".media-detail__metadata-line"));
    line.getBoundingClientRect = () => /** @type {DOMRect} */ ({width, height, top: 0, left: 0, right: width, bottom: height, x: 0, y: 0, toJSON: () => ({})});
    return /** @type {HTMLElement} */ (document.querySelector(".media-detail"));
}

describe("the place of the Metadata line", () => {
    it("keeps the line beside the tabs while it takes one line there", () => {
        const band = bandWithLine(14);
        placeMetadataSources(band);

        expect(band.dataset.metadataPlace).toBe("band");
    });

    it("keeps the line beside the tabs while it takes two lines there", () => {
        const band = bandWithLine(28);
        placeMetadataSources(band);

        expect(band.dataset.metadataPlace).toBe("band");
    });

    it("moves the line under the tabs when it would take three lines beside them", () => {
        const band = bandWithLine(42);
        placeMetadataSources(band);

        expect(band.dataset.metadataPlace).toBe("sheet");
    });

    it("moves the line under the tabs when the tabs leave it no width", () => {
        const band = bandWithLine(14, 0);
        placeMetadataSources(band);

        expect(band.dataset.metadataPlace).toBe("sheet");
    });

    it("gives a band with no Metadata line no place", () => {
        document.body.innerHTML = `<div class="media-detail"><div class="media-detail__foot"></div></div>`;
        const band = /** @type {HTMLElement} */ (document.querySelector(".media-detail"));
        placeMetadataSources(band);

        expect(band.dataset.metadataPlace).toBeUndefined();
    });
});
