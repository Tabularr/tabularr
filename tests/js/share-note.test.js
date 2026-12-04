/**
 * Tests for the warning under a folder field that names a share on another computer.
 *
 * Mirrors: web/assets/js/app/share-note.js
 */
import {afterEach, describe, expect, it} from "vitest";
import {shareHost, shareNoteText, syncShareNote} from "app/share-note";

describe("shareHost()", () => {
    it("names the computer in either slash form", () => {
        expect(shareHost("//nas/media")).toBe("nas");
        expect(shareHost("\\\\NAS\\Media\\Films")).toBe("NAS");
        expect(shareHost("  //192.168.1.20/share  ")).toBe("192.168.1.20");
    });

    it("names the computer in the device spellings of a share", () => {
        expect(shareHost("\\\\?\\UNC\\nas\\media")).toBe("nas");
        expect(shareHost("\\\\.\\unc\\NAS\\Media\\Films")).toBe("NAS");
        expect(shareHost("//?/UNC/192.168.1.20/share")).toBe("192.168.1.20");
        expect(shareHost("\\\\?\\UNC\\localhost\\c$\\Media")).toBe("");
    });

    it("is empty for a local path, this machine, or a host with no share", () => {
        expect(shareHost("C:\\Media")).toBe("");
        expect(shareHost("/mnt/media")).toBe("");
        expect(shareHost("//localhost/c$/Media")).toBe("");
        expect(shareHost("\\\\127.0.0.1\\Media")).toBe("");
        expect(shareHost("\\\\?\\C:\\Media")).toBe("");
        expect(shareHost("\\\\.\\C:\\Media")).toBe("");
        expect(shareHost("//nas")).toBe("");
        expect(shareHost("")).toBe("");
    });
});

describe("syncShareNote()", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    /** @returns {HTMLInputElement} */
    function directoryField() {
        document.body.innerHTML = '<div class="control-join" data-directory-control><input type="text"></div>';
        return /** @type {HTMLInputElement} */ (document.querySelector("input"));
    }

    it("shows the warning under the control for a share on another computer", () => {
        const input = directoryField();
        input.value = "//nas/media";
        syncShareNote(input);

        const note = document.querySelector("[data-share-note]");
        expect(note?.previousElementSibling?.hasAttribute("data-directory-control")).toBe(true);
        expect(note?.classList.contains("inline-status--warning")).toBe(true);
        expect(note?.textContent).toBe(shareNoteText("nas"));
    });

    it("updates the one note as the path changes and removes it for a local path", () => {
        const input = directoryField();
        input.value = "//nas/media";
        syncShareNote(input);
        input.value = "//backup/media";
        syncShareNote(input);

        expect(document.querySelectorAll("[data-share-note]")).toHaveLength(1);
        expect(document.querySelector("[data-share-note]")?.textContent).toContain("backup");

        input.value = "D:\\Media";
        syncShareNote(input);
        expect(document.querySelector("[data-share-note]")).toBeNull();
    });
});
