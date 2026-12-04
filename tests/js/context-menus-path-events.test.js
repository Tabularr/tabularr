/**
 * The move/copy launch events, from the wire to the status line.
 *
 * These handlers are one half of a PHP→JS contract that nothing tested. PathActionController
 * emits an HX-Trigger-After-Swap payload; wireCtxDialogHtmxEvents() reads it. The PHP side
 * pins the exact JSON it emits, and the JS side pinned nothing at all. So renaming a field
 * in the payload would leave BOTH suites green while the status line silently read
 * "Moving 0 files…". That is the same shape as the Servarr filter seam that compiled to
 * `1 = 0` with both halves green in isolation.
 *
 * So the payloads below are the LITERAL strings asserted in
 * tests/Unit/Web/Controllers/PathActionControllerTest.php. TestMovingFilesLaunchesTheWholePlan
 * and testCopyingReportsTheEntryCountRatherThanTheSelectionCount. Copy them verbatim when
 * either side changes; if the PHP payload moves, its own test fails and this comment is what
 * says to come here too.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

// vi.hoisted, because vi.mock is lifted above every const in this file.
const {setActionsStatus} = vi.hoisted(() => ({setActionsStatus: vi.fn()}));

// Keep the real module and replace ONE export. A hand-written stub of task-picker looks
// tidier and is a trap: global-events.js and panel-layout.js import from it too, so a stub that
// lists only what THIS file needs breaks an unrelated module halfway across the graph.
vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    setActionsStatus,
}));

import {wireCtxDialogHtmxEvents} from 'app/context-menus';

/** The exact HX-Trigger-After-Swap body PathActionController::moveDialogPost() emits. */
const MOVE_PAYLOAD = '{"ctx:pathMoved":{"succeeded":2,"fileIds":[7,8],"folderPaths":[]}}';

/** The exact body copyDialogPost() emits. */
const COPY_PAYLOAD = '{"ctx:pathCopied":{"succeeded":1}}';

/** Dispatch a server payload the way htmx does: one event per key, value as `detail`. */
function fireServerEvent(payloadJson) {
    const parsed = JSON.parse(payloadJson);
    for (const [name, detail] of Object.entries(parsed)) {
        document.body.dispatchEvent(new CustomEvent(name, {detail}));
    }
}

const lastStatus = () => String(setActionsStatus.mock.calls.at(-1)?.[0] ?? '');

describe('ctx:pathMoved / ctx:pathCopied status line', () => {
    beforeAll(() => {
        // Listeners live on document.body and jsdom keeps it between tests, so wire once.
        // wiring per test would stack handlers and fire the status N times.
        wireCtxDialogHtmxEvents();
    });

    beforeEach(() => {
        setActionsStatus.mockClear();
        document.body.innerHTML = '';
    });

    it('reads the count out of the real move payload', () => {
        fireServerEvent(MOVE_PAYLOAD);

        expect(setActionsStatus).toHaveBeenCalledTimes(1);
        expect(lastStatus()).toContain('Moving 2 files');
    });

    it('reads the count out of the real copy payload', () => {
        fireServerEvent(COPY_PAYLOAD);

        expect(lastStatus()).toContain('Copying 1 file');
        expect(lastStatus()).not.toContain('Rescan');
    });

    /**
     * The task has only been LAUNCHED. Claiming it is done is the thing this wording exists
     * to avoid. The reconciler reports the real outcome later, over its own channel.
     */
    it('does not claim the work is finished', () => {
        fireServerEvent(MOVE_PAYLOAD);
        expect(lastStatus()).not.toContain('Moved ');

        fireServerEvent(COPY_PAYLOAD);
        expect(lastStatus()).not.toContain('Copied ');
    });

    /**
     * The guard for the seam this file exists for: if the server ever stops sending
     * `succeeded` under that name, the count silently reads 0 rather than throwing. Nothing
     * would go red on either side, so it is pinned here as the known failure mode.
     */
    it('falls back to zero when the count field is missing', () => {
        fireServerEvent('{"ctx:pathMoved":{"fileIds":[],"folderPaths":[]}}');

        expect(lastStatus()).toContain('Moving 0 files');
    });

    /** A rename is launched too, and List mode answers no names while it numbers taken ones. */
    it('says a rename is under way and counts its files', () => {
        fireServerEvent('{"ctx:filesRenamed":{"renamed":[],"fileIds":[4,5],"taskKey":"ee3206ea","jobId":9}}');
        expect(lastStatus()).toBe('Renaming 2 files…');

        fireServerEvent('{"ctx:pathRenamed":{"kind":"file","fileId":4,"newName":"New.mkv","jobId":9}}');
        expect(lastStatus()).toBe('Renaming to New.mkv…');

        fireServerEvent('{"ctx:pathRenamed":{"kind":"folder","folderPath":"/m/Old","newName":"New","jobId":9}}');
        expect(lastStatus()).toBe('Renaming the folder to New…');
    });

    /** `failed` is gone from the payload, and formatting it must not come back. */
    it('never formats a failure count', () => {
        fireServerEvent(MOVE_PAYLOAD);
        expect(lastStatus()).not.toContain('failed');

        fireServerEvent(COPY_PAYLOAD);
        expect(lastStatus()).not.toContain('failed');
    });

    /** A missing detail must not throw. The handler is on document.body for every event. */
    it('survives an event with no detail', () => {
        expect(() => document.body.dispatchEvent(new CustomEvent('ctx:pathMoved'))).not.toThrow();
        expect(lastStatus()).toContain('Moving 0 files');
    });
});
