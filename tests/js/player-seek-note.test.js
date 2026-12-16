import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {copyingNoteText, createSeekNote, seekNoteText} from "app/player-seek-note";

/**
 * The note about a seek that landed elsewhere. The video is an element whose position, length and
 * seeking state the test sets, because jsdom plays nothing, and each step fires the events a
 * browser fires.
 */
describe("the note about a seek that landed elsewhere", () => {
    /** @type {HTMLElement} */
    let host;
    /** @type {*} */
    let video;
    /** @type {ReturnType<typeof createSeekNote>} */
    let note;

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = "<div id=\"host\"></div>";
        host = /** @type {HTMLElement} */ (document.getElementById("host"));
        video = document.createElement("video");
        const state = {currentTime: 0, duration: 1200, seeking: false};
        for (const name of Object.keys(state)) {
            Object.defineProperty(video, name, {configurable: true, get: () => state[name], set: (value) => {
                state[name] = value;
            }});
        }
        note = createSeekNote(host, video);
    });

    afterEach(() => {
        note.destroy();
        vi.useRealTimers();
    });

    const shown = () => String(host.querySelector("[role=status]")?.textContent);
    const fire = (name) => video.dispatchEvent(new Event(name));
    /** Moves the video as shaka's seek bar or a script does, with no word to the note. */
    const move = (time) => {
        video.currentTime = time;
        video.seeking = true;
        fire("seeking");
    };
    const settle = () => {
        video.seeking = false;
        fire("seeked");
    };
    /** Shaka finds no picture at the time asked for and jumps to the first one it has. */
    const jump = (time) => {
        video.currentTime = time;
        note.nudge();
        fire("seeking");
        settle();
    };
    const open = (converted = true, startTime = null, at = 0) => {
        note.begin(converted, startTime);
        video.currentTime = at;
        fire("seeking");
        settle();
        fire("canplay");
    };

    it("names both times when the video went on more than a second away", () => {
        open();
        move(81.2);
        expect(shown()).toBe("");

        jump(106.4);

        expect(shown()).toBe("This video can only start at certain points, so it plays from 1:46 instead of 1:21.");
    });

    it("says the video is still being copied when the player went back to the newest part copied", () => {
        open();
        move(600);
        video.currentTime = 170;
        note.nudge("copying");
        fire("seeking");
        settle();

        expect(shown()).toBe("This video is still being copied, so it plays from 2:50, the last part copied so far.");
        expect(shown()).toBe(copyingNoteText(170));
    });

    it("names the points again for the next seek after one past what was copied", () => {
        open();
        move(600);
        video.currentTime = 170;
        note.nudge("copying");
        fire("seeking");
        settle();
        move(81);
        jump(106);

        expect(shown()).toBe(seekNoteText(81, 106));
    });

    it("says the same for a seek a caller asks for, in either direction", () => {
        open();
        video.currentTime = 81;
        note.ask(81);
        fire("seeking");
        jump(60);

        expect(shown()).toBe(seekNoteText(81, 60));
    });

    it("says nothing when the video plays where it was asked to", () => {
        open();
        move(81);
        settle();
        move(300);
        jump(301);

        expect(shown()).toBe("");
    });

    it("goes away by itself, and shows once for a seek", () => {
        open();
        move(81);
        jump(106);
        vi.advanceTimersByTime(3000);
        expect(shown()).not.toBe("");
        vi.advanceTimersByTime(7000);
        expect(shown()).toBe("");

        jump(140);

        expect(shown()).toBe("");
    });

    it("goes away at the next seek, and then names the times of that one", () => {
        open();
        move(81);
        jump(106);
        move(200);
        expect(shown()).toBe("");
        jump(230);

        expect(shown()).toBe(seekNoteText(200, 230));
    });

    it("names the last of several quick seeks", () => {
        open();
        move(81);
        move(400);
        move(200);
        jump(230);

        expect(shown()).toBe(seekNoteText(200, 230));
    });

    it("says nothing for a file that plays directly", () => {
        open(false);
        move(81);
        note.ask(81);
        jump(106);

        expect(shown()).toBe("");
    });

    it("says nothing at the start of a video, even when its first picture comes late", () => {
        open(true, null, 4.5);
        move(0);
        jump(4.5);
        expect(shown()).toBe("");
        move(2.9);
        jump(4.5);

        expect(shown()).toBe("");
    });

    it("says nothing when the player moves the video itself", () => {
        open();
        // A nudge out of a stall, a jump over a gap during playback, and a stream loaded again at
        // the playhead, as after a change of the sound track.
        jump(81.1);
        jump(106);
        expect(shown()).toBe("");
        move(300);
        note.begin(true, 300);
        video.currentTime = 331;
        fire("seeking");
        settle();
        fire("canplay");

        expect(shown()).toBe("");
    });

    it("counts a seek made while the stream still loads", () => {
        note.begin(true, null);
        video.currentTime = 81;
        note.ask(81);
        video.seeking = true;
        fire("seeking");
        jump(106);

        expect(shown()).toBe(seekNoteText(81, 106));
    });

    it("takes a seek past the end as one to the end", () => {
        open();
        video.currentTime = 1200;
        note.ask(1300);
        fire("seeking");
        settle();

        expect(shown()).toBe("");
    });

    it("stands in a live region that was on the page before the text", () => {
        const region = host.querySelector("[role=status]");
        expect(region?.childElementCount).toBe(0);
        open();
        move(81);
        jump(106);

        expect(host.querySelector("[role=status]")).toBe(region);
        note.destroy();
        expect(shown()).toBe("");
    });
});
