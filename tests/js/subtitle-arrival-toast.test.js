import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/toast", () => ({toast: {info: vi.fn(), success: vi.fn(), error: vi.fn(), warning: vi.fn()}}));

const {BURST_MS, burstToast, installSubtitleArrivalToast, noteSubtitleArrival, readArrival} = await import("../../web/assets/js/app/subtitle-arrival-toast.js");
const {toast} = await import("app/toast");

/** @param {string} id @param {Partial<Record<string, string>>} [extra] */
const arrival = (id, extra = {}) => ({
    id,
    message: `Bazarr downloaded English subtitles for Show, Season 1, Episode ${id}.`,
    review_url: `/new-subtitles?review=${id}`,
    list_url: "/new-subtitles",
    ...extra,
});

describe("subtitle-arrival-toast", () => {
    /** @type {() => void} */
    let uninstall;
    /** @type {string[]} */
    let visited;

    beforeEach(() => {
        vi.useFakeTimers();
        vi.mocked(toast.info).mockClear();
        visited = [];
        uninstall = installSubtitleArrivalToast({go: (url) => visited.push(url)});
    });

    afterEach(() => {
        uninstall();
        vi.useRealTimers();
    });

    /** @param {unknown} detail */
    const fire = (detail) => document.body.dispatchEvent(new CustomEvent("subtitle-arrived", {detail}));

    it("raises one toast for one subtitle, whose Open New Subtitles opens that subtitle", () => {
        fire(arrival("2"));
        expect(toast.info).not.toHaveBeenCalled();

        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).toHaveBeenCalledTimes(1);
        const [message, options] = vi.mocked(toast.info).mock.calls[0];
        expect(message).toBe("Bazarr downloaded English subtitles for Show, Season 1, Episode 2.");
        expect(options?.placement).toBe("stack");
        expect(options?.action?.label).toBe("Open New Subtitles");
        options?.action?.onClick();
        expect(visited).toEqual(["/new-subtitles?review=2"]);
    });

    it("raises one toast that counts a burst, whose Open New Subtitles opens the page", () => {
        for (let i = 1; i <= 7; i++) {
            fire(arrival(String(i)));
        }
        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).toHaveBeenCalledTimes(1);
        const [message, options] = vi.mocked(toast.info).mock.calls[0];
        expect(message).toBe("Bazarr downloaded 7 subtitles, which wait on the New Subtitles page.");
        expect(options?.action?.label).toBe("Open New Subtitles");
        options?.action?.onClick();
        expect(visited).toEqual(["/new-subtitles"]);
    });

    it("raises a second toast for a subtitle after the burst ended", () => {
        fire(arrival("1"));
        vi.advanceTimersByTime(BURST_MS);
        fire(arrival("2"));
        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).toHaveBeenCalledTimes(2);
    });

    it("raises nothing for an event it heard before, as a reconnecting subscriber replays it", () => {
        fire(arrival("1"));
        vi.advanceTimersByTime(BURST_MS);
        fire(arrival("1"));
        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).toHaveBeenCalledTimes(1);
    });

    it("ignores an event without what the toast needs", () => {
        expect(noteSubtitleArrival(null)).toBe(false);
        expect(noteSubtitleArrival("text")).toBe(false);
        expect(noteSubtitleArrival(arrival("", {}))).toBe(false);
        expect(noteSubtitleArrival(arrival("9", {message: "  "}))).toBe(false);
        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).not.toHaveBeenCalled();
    });

    it("refuses an address that leaves Tabularr", () => {
        expect(readArrival(arrival("3", {list_url: "https://elsewhere.example/"}))).toBeNull();
        expect(readArrival(arrival("3", {review_url: "javascript:alert(1)"}))).toBeNull();
        expect(readArrival(arrival("3", {review_url: "//elsewhere.example/"}))).toBeNull();
        expect(readArrival(arrival("3", {list_url: "//elsewhere.example/"}))).toBeNull();
        expect(readArrival(arrival("3", {review_url: ""}))?.review_url).toBe("");
    });

    it("opens the page when the one subtitle has no review address", () => {
        expect(burstToast([arrival("4", {review_url: ""})]).url).toBe("/new-subtitles");
    });

    it("drops a burst not yet shown when it stops listening", () => {
        fire(arrival("5"));
        uninstall();
        vi.advanceTimersByTime(BURST_MS);

        expect(toast.info).not.toHaveBeenCalled();
        uninstall = installSubtitleArrivalToast({go: (url) => visited.push(url)});
    });
});
