import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/toast", () => ({toast: {info: vi.fn(), success: vi.fn(), error: vi.fn(), warning: vi.fn()}}));

const {installSubtitleRequestToast} = await import("../../web/assets/js/app/subtitle-request-toast.js");
const {toast} = await import("app/toast");

describe("subtitle-request-toast", () => {
    /** @type {() => void} */
    let uninstall;

    beforeEach(() => {
        vi.mocked(toast.error).mockClear();
        uninstall = installSubtitleRequestToast();
    });

    afterEach(() => {
        uninstall();
    });

    /** @param {unknown} detail */
    const fire = (detail) => document.body.dispatchEvent(new CustomEvent("subtitle-request-failed", {detail}));

    it("raises an error toast with why the request did not end as asked", () => {
        fire({id: "f1", message: "Bazarr did not delete and blacklist the subtitle. Bazarr did not answer."});

        expect(toast.error).toHaveBeenCalledTimes(1);
        const [message, options] = vi.mocked(toast.error).mock.calls[0];
        expect(message).toBe("Bazarr did not delete and blacklist the subtitle. Bazarr did not answer.");
        expect(options?.placement).toBe("stack");
    });

    it("raises no second toast for an event a reconnecting subscriber hears again", () => {
        fire({id: "f1", message: "Bazarr did not take the sync."});
        fire({id: "f1", message: "Bazarr did not take the sync."});
        fire({id: "f2", message: "Bazarr did not take the sync."});

        expect(toast.error).toHaveBeenCalledTimes(2);
    });

    it("raises nothing for an event without an id or a sentence", () => {
        fire({id: "", message: "Bazarr did not take the sync."});
        fire({id: "f3", message: " "});
        fire(null);

        expect(toast.error).not.toHaveBeenCalled();
    });

    it("stops listening when it is uninstalled", () => {
        uninstall();
        fire({id: "f4", message: "Bazarr did not take the sync."});

        expect(toast.error).not.toHaveBeenCalled();
    });
});
