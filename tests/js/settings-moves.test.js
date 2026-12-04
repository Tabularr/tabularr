import {describe, expect, it} from "vitest";
import {movedAddress} from "app/settings-moves";

describe("Addresses of settings that moved", () => {
    const moves = {
        "/settings/schedules#scheduler": "/settings/system-schedules#scheduler",
        "/settings/tools?setting=temp_dir": "/settings/tasks?setting=temp_dir#working-directory",
    };

    /** @param {string} pathname @param {string} search @param {string} hash */
    const at = (pathname, search = "", hash = "") => movedAddress(moves, {pathname, search, hash});

    it("follows a section", () => {
        expect(at("/settings/schedules", "", "#scheduler")).toBe("/settings/system-schedules#scheduler");
        expect(at("/settings/schedules/", "", "#scheduler")).toBe("/settings/system-schedules#scheduler");
    });

    it("follows a setting, whatever section the address names", () => {
        expect(at("/settings/tools", "?setting=temp_dir", "#working-directory")).toBe("/settings/tasks?setting=temp_dir#working-directory");
    });

    it("stays where nothing moved", () => {
        expect(at("/settings/schedules")).toBe("");
        expect(at("/settings/schedules", "", "#user-schedules")).toBe("");
        expect(at("/settings/system-schedules", "", "#system-schedules")).toBe("");
        expect(at("/settings/tools", "?setting=tools.ffmpeg_path")).toBe("");
    });
});
