/**
 * Tests for played-url.js. The address a media element plays a file from.
 *
 * Mirrors: web/assets/js/app/played-url.js
 */

import {describe, expect, it} from "vitest";
import {playedUrl} from "app/played-url";

describe("playedUrl", () => {
    it("says that a player asks, beside what the address already says", () => {
        expect(playedUrl("/ui/files/7/serve")).toBe("/ui/files/7/serve?play=1");
        expect(playedUrl("/ui/trash-copies/7/serve?v=2")).toBe("/ui/trash-copies/7/serve?v=2&play=1");
    });
});
