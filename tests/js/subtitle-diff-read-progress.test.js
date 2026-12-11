/**
 * While Sync to Audio waits for its check, the line under the waiting panel's sentence says how
 * many minutes of the video's audio the read has read, from the progress events of that video
 * alone, and stops listening once the check's end arrives.
 */
import {beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn()}));
vi.mock('app/csrf', () => ({postJson: vi.fn()}));
vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn(),
    onMercureEvent: vi.fn(() => vi.fn()),
    onMercureOpen: vi.fn(() => vi.fn()),
    removeMercureTopics: vi.fn(),
}));

const {onMercureEvent} = await import('app/mercure-stream');
const {paintStep, readProgressText} = await import('app/subtitle-diff');

/** @param {string} name @returns {(frame: {data: unknown}) => void} the handler the step gave for this event */
function handlerOf(name) {
    const call = vi.mocked(onMercureEvent).mock.calls.findLast((args) => args[0] === name);
    expect(call).toBeDefined();
    return /** @type {(frame: {data: unknown}) => void} */ (call?.[1]);
}

describe('the minutes a Sync to Audio check has read', () => {
    beforeEach(() => {
        vi.mocked(onMercureEvent).mockClear();
        window.mediaUiBootstrap = /** @type {any} */ ({mercure: {events: {SPEECH_CHECKED: 'subtitles.speech.checked', SPEECH_READ_PROGRESS: 'subtitles.speech.read.progress'}}});
        document.body.innerHTML = `<div id="subtitle-manager">
            <div data-step-pending data-video-id="5" data-mercure-url="/.well-known/mercure?topic=%2Fsubtitles%2Fspeech%2F5" data-pending-event="SPEECH_CHECKED">
                <p>Tabularr is checking the subtitle against the audio of the video.</p><span data-speech-read-progress></span>
            </div></div>`;
        paintStep(/** @type {HTMLElement} */ (document.getElementById('subtitle-manager')));
    });

    it('writes the minutes read of the minutes the audio plays for its own video only', () => {
        const progress = handlerOf('subtitles.speech.read.progress');
        const line = /** @type {HTMLElement} */ (document.querySelector('[data-speech-read-progress]'));

        progress({data: JSON.stringify({media_file_id: 6, read_minutes: 30, total_minutes: 90})});
        expect(line.textContent).toBe('');

        progress({data: JSON.stringify({media_file_id: 5, read_minutes: 12, total_minutes: 43})});
        expect(line.textContent).toBe("It has read 12 of the video's 43 minutes.");

        progress({data: {media_file_id: 5, read_minutes: 1, total_minutes: null}});
        expect(line.textContent).toBe('It has read 1 minute of the video.');
    });

    it('says the minutes read of the minutes the track plays, with a minute alone in the singular', () => {
        expect(readProgressText(12, 43)).toBe("It has read 12 of the video's 43 minutes.");
        expect(readProgressText(0, 1)).toBe("It has read 0 of the video's 1 minute.");
        expect(readProgressText(330, null)).toBe('It has read 330 minutes of the video.');
    });
});
