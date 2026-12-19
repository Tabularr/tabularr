/**
 * Tests for confirm.js. The styled confirm dialog, focused on the `task`
 * option added for async actions (e.g. "Purge Scanned Data") that show
 * a spinner during work and only resolve once the real outcome is
 * known, either from the fallback fetch result or a Mercure-driven window
 * event.
 *
 * Mirrors: web/assets/js/app/confirm.js
 */

import { describe, it, expect, vi, afterEach } from 'vitest';

// The jobs a `followJob` dialog follows, by ID, with the callback that settles each, so a test
// ends a job the way its terminal task event would.
const followedJobs = vi.hoisted(() => new Map());
vi.mock('app/restore-job', async (importOriginal) => ({
    ...(await importOriginal()),
    followJob: (jobId, done) => followedJobs.set(jobId, done),
}));

import { confirmAsk } from 'app/confirm';
import { setHelpTopics } from 'app/help-topics';

/** Wait a few microtask/macrotask turns for pending promise chains to settle. */
async function flush() {
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/** Deferred promise helper for controlling submit() resolution timing. */
function deferred() {
    let resolve;
    const promise = new Promise((r) => { resolve = r; });
    return { promise, resolve };
}

function okBtn() { return document.querySelector('.confirm-dialog__ok'); }
function cancelBtn() { return document.querySelector('.confirm-dialog__cancel'); }
function spinnerEl() { return document.querySelector('.confirm-dialog__ok-spinner'); }
function errorEl() { return document.querySelector('.confirm-dialog__error'); }

afterEach(() => {
    // A test that fails with fake timers on would otherwise leave them on for every test after it.
    vi.useRealTimers();
    document.querySelectorAll('.confirm-backdrop').forEach((el) => el.remove());
});

describe('confirmAsk — plain dialogs (no task) are unaffected', () => {
    it('resolves confirmed immediately on OK click', async () => {
        const resPromise = confirmAsk({ message: 'Sure?', okLabel: 'Yes' });
        okBtn().click();
        const res = await resPromise;
        expect(res.confirmed).toBe(true);
    });
});

describe('confirmAsk — text input', () => {
    it('opens on the given value and reports what was typed over it', async () => {
        const resPromise = confirmAsk({ message: 'Rename', input: { label: 'Preset name', value: 'Nightly' } });
        const input = document.querySelector('.confirm-dialog__input');
        expect(input.value).toBe('Nightly');
        input.value = 'Weekly';
        okBtn().click();
        expect((await resPromise).inputValue).toBe('Weekly');
    });
});

describe('confirmAsk — dialog width', () => {
    it('widens substantial content within the medium width cap', async () => {
        const short = confirmAsk({message: 'Delete this file?'});
        expect(document.querySelector('.confirm-dialog')).not.toBeNull();
        expect(document.querySelector('.confirm-dialog--md')).toBeNull();
        cancelBtn().click();
        await short;
        document.querySelector('.confirm-backdrop').remove();

        const long = confirmAsk({
            message: 'Delete these file records?',
            detail: 'This confirmation includes a breakdown and an explanation of what the next scan will restore.',
            list: ['Records outside the library', 'Files on misfiled titles', 'Deleted library file records'],
        });
        expect(document.querySelector('.confirm-dialog--md')).not.toBeNull();
        cancelBtn().click();
        await long;
    });

    it('draws a name a line of the list marks as a name, and no mark as a character', async () => {
        const result = confirmAsk({message: 'Delete these runs?', list: ['The runs, from the \u2061Tasks\u2062 page and every report of past runs']});
        const item = document.querySelector('.confirm-dialog__list li');
        expect([...item.querySelectorAll('.option-name')].map((span) => span.textContent)).toEqual(['Tasks']);
        expect(item.textContent).toBe('The runs, from the Tasks page and every report of past runs');
        cancelBtn().click();
        await result;
    });

    it('respects an explicit narrow width', async () => {
        const result = confirmAsk({message: 'Delete these file records?', list: ['One', 'Two', 'Three'], size: 'sm'});
        expect(document.querySelector('.confirm-dialog')).not.toBeNull();
        expect(document.querySelector('.confirm-dialog--md')).toBeNull();
        cancelBtn().click();
        await result;
    });

    it('widens a long explanation without a list', async () => {
        const result = confirmAsk({message: 'Delete this data?', detail: 'This data cannot be restored. '.repeat(12)});
        expect(document.querySelector('.confirm-dialog--md')).not.toBeNull();
        cancelBtn().click();
        await result;
    });
});

describe('confirmAsk — lists', () => {
    it('widens for long items such as file names, and not for short ones', async () => {
        const ordinary = confirmAsk({message: 'Remove these?', list: ['First file'], listLabel: 'Files:'});
        expect(document.querySelector('.confirm-dialog--wide')).toBeNull();
        cancelBtn().click();
        await ordinary;
        document.querySelector('.confirm-backdrop').remove();

        const filenames = confirmAsk({
            message: 'Move selected files?',
            list: ['Season 01/Kestrel Linden - S01E02 - A Much Longer Episode Title That Wraps.mkv'],
            listLabel: 'Files in the directory hidden by filters:',
        });
        expect(document.querySelector('.confirm-dialog--wide')).not.toBeNull();
        expect(document.querySelector('.confirm-dialog__well > .confirm-dialog__list-label').textContent)
            .toBe('Files in the directory hidden by filters:');
        cancelBtn().click();
        await filenames;
    });

    it('puts the list an escalation reveals under its own label', () => {
        confirmAsk({
            message: 'Delete the library?', variant: 'warning',
            checkbox: {label: 'Also purge', escalate: {detail: 'This cannot be undone.', listLabel: 'What will also be deleted:', list: ['Titles']}},
        });
        const block = document.querySelector('.confirm-dialog__escalation');
        expect(block.querySelector('.confirm-dialog__escalation-list-label').textContent).toBe('What will also be deleted:');
        expect(block.querySelectorAll('.confirm-dialog__escalation-list li')).toHaveLength(1);
    });
});

describe('confirmAsk — styled detail', () => {
    it('styles control names as text while preserving colored and plain segments', async () => {
        const result = confirmAsk({
            message: 'Move these files?',
            detail: [
                {text: 'Trash selected', variant: 'option-name'},
                {text: ' moves matching files. '},
                {text: '<img src=x>Trash all', variant: 'option-name'},
                {text: ' moves hidden files too. ', variant: 'danger'},
            ],
        });
        const detail = document.querySelector('.confirm-dialog__detail');
        expect([...detail.querySelectorAll('.option-name')].map((el) => el.textContent))
            .toEqual(['Trash selected', '<img src=x>Trash all']);
        expect(detail.querySelector('img')).toBeNull();
        expect(detail.querySelector('.confirm-dialog__detail-segment--danger').textContent)
            .toBe(' moves hidden files too. ');
        expect(detail.textContent)
            .toBe('Trash selected moves matching files. <img src=x>Trash all moves hidden files too. ');
        cancelBtn().click();
        await result;
    });
});

describe('confirmAsk — task option, no Mercure (waitForExternal: false)', () => {
    it('skips a delayed spinner when the task finishes quickly', async () => {
        vi.useFakeTimers();
        const resPromise = confirmAsk({
            message: 'Move to trash?',
            task: {submit: () => Promise.resolve({ok: true}), spinnerDelayMs: 300},
        });

        const spinner = spinnerEl();
        okBtn().click();
        expect((await resPromise).confirmed).toBe(true);
        vi.advanceTimersByTime(300);
        expect(spinner.hidden).toBe(true);
        vi.useRealTimers();
    });

    it('delays an optional task spinner while disabling the action immediately', async () => {
        vi.useFakeTimers();
        const pending = deferred();
        const resPromise = confirmAsk({
            message: 'Move to trash?',
            task: {submit: () => pending.promise, spinnerDelayMs: 300},
        });

        okBtn().click();
        expect(okBtn().disabled).toBe(true);
        expect(spinnerEl().hidden).toBe(true);
        vi.advanceTimersByTime(300);
        expect(spinnerEl().hidden).toBe(false);

        pending.resolve({ok: true});
        expect((await resPromise).confirmed).toBe(true);
        vi.useRealTimers();
    });

    it('resolves confirmed once submit() resolves with ok:true', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: true });
        const resPromise = confirmAsk({
            message: 'Purge?',
            okLabel: 'Purge',
            task: { waitForExternal: false, submit },
        });

        okBtn().click();
        const res = await resPromise;

        expect(submit).toHaveBeenCalledTimes(1);
        expect(res.confirmed).toBe(true);
    });

    it('shows the error slot and does not resolve when submit() reports failure', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: false, error: 'Purge failed.' });
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            okLabel: 'Purge',
            task: { waitForExternal: false, submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();

        expect(settled).toBe(false);
        expect(errorEl().textContent).toBe('Purge failed.');
        expect(errorEl().classList.contains('inline-status--error')).toBe(true);
        expect(okBtn().hidden).toBe(true);

        // User dismisses via the repurposed Cancel/"Close" button.
        expect(cancelBtn().disabled).toBe(false);
        cancelBtn().click();
        const res = await resPromise;
        expect(res.confirmed).toBe(false);
    });

    it('shows the error slot when submit() itself throws', async () => {
        const submit = vi.fn().mockRejectedValue(new Error('network down'));
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: false, submit },
        });

        okBtn().click();
        await flush();

        expect(errorEl().textContent).toBe('network down');
        cancelBtn().click();
        await resPromise;
    });
});

describe('confirmAsk — task option, eager busy state', () => {
    it('shows the spinner and disables OK/Cancel synchronously on click, before submit() resolves', async () => {
        const pending = deferred();
        const submit = vi.fn(() => pending.promise);
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: false, submit },
        });

        expect(spinnerEl().hidden).toBe(true);

        okBtn().click();

        // Assertions run synchronously right after click. Before the
        // submit() promise has a chance to resolve.
        expect(spinnerEl().hidden).toBe(false);
        expect(okBtn().disabled).toBe(true);
        expect(cancelBtn().disabled).toBe(true);

        pending.resolve({ ok: true });
        await resPromise;
    });
});

describe('confirmAsk — task option, waitForExternal: true (Mercure-driven)', () => {
    it('does not close when submit() resolves — only when a matching completed event arrives', async () => {
        const submit = vi.fn().mockResolvedValue(undefined);
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-1', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();

        expect(submit).toHaveBeenCalledTimes(1);
        expect(settled).toBe(false); // submit() resolving alone must not close the dialog

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'completed', request_id: 'req-1' }),
        }));

        const res = await resPromise;
        expect(res.confirmed).toBe(true);
    });

    it('ignores events for a different request_id', async () => {
        const submit = vi.fn().mockResolvedValue(undefined);
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-1', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'completed', request_id: 'some-other-request' }),
        }));
        await flush();
        expect(settled).toBe(false);

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'completed', request_id: 'req-1' }),
        }));
        const res = await resPromise;
        expect(res.confirmed).toBe(true);
    });

    it('shows the error slot from a matching failed event and lets the user close', async () => {
        const submit = vi.fn().mockResolvedValue(undefined);
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-2', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'failed', request_id: 'req-2', message: 'Disk full.' }),
        }));
        await flush();

        expect(settled).toBe(false);
        expect(errorEl().textContent).toBe('Disk full.');
        expect(cancelBtn().disabled).toBe(false);

        cancelBtn().click();
        const res = await resPromise;
        expect(res.confirmed).toBe(false);
    });

    // Regression: the default isSuccess/isFailure only recognized the exact
    // strings 'completed' and 'failed'. Every other TERMINAL status.
    // completed_with_errors (the worker's status whenever any item failed) and
    // 'canceled'. Matched neither predicate, so the "any other status … keep
    // waiting" branch swallowed the run's final event.
    // The dialog then spun for the full 45s timeout and blamed a task that had
    // already finished: "Timed out waiting for a status update."
    it.each([
        ['completed_with_errors', 'Some items failed.'],
        ['canceled', 'Canceled.'],
    ])('treats a %s event as terminal instead of waiting for the timeout', async (status, message) => {
        const submit = vi.fn().mockResolvedValue(undefined);
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-term', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status, request_id: 'req-term', message }),
        }));
        await flush();

        // Resolved as a terminal outcome: the error slot carries the server's
        // own message rather than a bogus timeout, and Cancel is usable again.
        expect(errorEl().textContent).toBe(message);
        expect(cancelBtn().disabled).toBe(false);
        expect(settled).toBe(false);

        cancelBtn().click();
        const res = await resPromise;
        expect(res.confirmed).toBe(false);
    });

    // None of the dialogs that wait for an event runs its work on the Tasks page, so the
    // timeout may not send the reader there. It says that the result is not known and how
    // to learn it, with the wait the dialog actually gave.
    it.each([
        [45000, 'Tabularr did not receive the result within 45 seconds. The work may still be running, so reload the page in a minute to see whether it finished.'],
        [1000, 'Tabularr did not receive the result within 1 second. The work may still be running, so reload the page in a minute to see whether it finished.'],
    ])('says after a %i ms timeout that the result is not known yet', async (timeoutMs, expected) => {
        vi.useFakeTimers();
        const submit = vi.fn().mockResolvedValue(undefined);
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-timeout', submit, timeoutMs },
        });

        okBtn().click();
        await vi.advanceTimersByTimeAsync(timeoutMs);

        expect(errorEl().textContent).toBe(expected);
        expect(errorEl().textContent).not.toContain('task list');
        vi.useRealTimers();
        cancelBtn().click();
        expect((await resPromise).confirmed).toBe(false);
    });

    // A request refused before its work starts, such as by an expired sign-in or a missing
    // CSRF token, publishes no event. The dialog shows the refusal at once rather than wait
    // 45 seconds and then say that the work may still be running.
    it('shows a refused request at once instead of waiting for an event that never comes', async () => {
        vi.useFakeTimers();
        const submit = vi.fn().mockResolvedValue({ ok: false, error: 'Your sign-in has expired.' });
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-refused', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await vi.advanceTimersByTimeAsync(10);

        expect(errorEl().textContent).toBe('Your sign-in has expired.');
        expect(cancelBtn().disabled).toBe(false);

        // The timeout was stopped, so its sentence never replaces the refusal.
        await vi.advanceTimersByTimeAsync(60000);
        expect(errorEl().textContent).toBe('Your sign-in has expired.');
        expect(settled).toBe(false);
        vi.useRealTimers();
        cancelBtn().click();
        expect((await resPromise).confirmed).toBe(false);
    });

    // An answer that was lost on the way reads as a refusal, but the work may still finish, so
    // the outcome it publishes later still closes the dialog.
    it('closes on a completed event that arrives after a lost answer', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: false, error: 'Tabularr did not answer.' });
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-lost', submit },
        });

        okBtn().click();
        await flush();
        expect(errorEl().textContent).toBe('Tabularr did not answer.');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'completed', request_id: 'req-lost' }),
        }));
        expect((await resPromise).confirmed).toBe(true);
    });

    // A request that answers ok has started the work, so the dialog goes on waiting for the
    // event that reports how the work ended.
    it('keeps waiting for the event when the request answers ok', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: true });
        let settled = false;
        const resPromise = confirmAsk({
            message: 'Purge?',
            task: { waitForExternal: true, requestId: 'req-ok', submit },
        }).then((res) => { settled = true; return res; });

        okBtn().click();
        await flush();
        expect(settled).toBe(false);
        expect(errorEl().textContent).toBe('');

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'completed', request_id: 'req-ok' }),
        }));
        expect((await resPromise).confirmed).toBe(true);
    });

    it('blocks Escape and backdrop-click while busy, but allows closing after the error appears', async () => {
        const submit = vi.fn().mockResolvedValue(undefined);
        const resPromise = confirmAsk({
            message: 'Purge?',
            escapeClose: true,
            task: { waitForExternal: true, requestId: 'req-3', submit },
        });

        okBtn().click();
        await flush();

        // Busy: Escape must not cancel the dialog.
        document.querySelector('.confirm-backdrop').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await flush();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({ status: 'failed', request_id: 'req-3', message: 'Nope.' }),
        }));
        await flush();

        // No longer busy: Escape now works via the "Close" affordance.
        document.querySelector('.confirm-backdrop').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        const res = await resPromise;
        expect(res.confirmed).toBe(false);
    });
});

// Enter key routing (regression)
//
// The backdrop keydown handler used to treat EVERY Enter as "confirm": a
// keyboard user who tabbed to the Cancel button and pressed Enter confirmed
// the (possibly destructive) action instead of canceling it. Enter must
// activate the focused Cancel button; anywhere else it confirms as before.
describe('Enter key routing', () => {
    function pressEnter() {
        const backdrop = document.querySelector('.confirm-backdrop');
        backdrop.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    }

    it('cancels — not confirms — when the Cancel button is focused', async () => {
        const resPromise = confirmAsk({ message: 'Delete everything?', variant: 'danger', okLabel: 'Delete' });
        cancelBtn().focus();
        pressEnter();
        const res = await resPromise;
        expect(res.confirmed).toBe(false);
    });

    it('still confirms when focus is elsewhere in the dialog', async () => {
        const resPromise = confirmAsk({ message: 'Proceed?' });
        okBtn().focus();
        pressEnter();
        const res = await resPromise;
        expect(res.confirmed).toBe(true);
    });
});

// Escalating checkbox
//
// An option that widens the blast radius must widen the warning with it. These
// assert the three properties that make that true: the warning is hidden until
// opted into, OK is gated behind an acknowledgment while it shows, and
// unchecking fully reverts, including clearing the acknowledgment, so the
// answer can never be a toll already paid on an earlier check.

describe('confirmAsk — escalating checkbox', () => {
    const ESCALATION = {
        detail: [{ text: 'This cannot be undone.', variant: 'danger' }],
        list: ['File records', 'MediaInfo data'],
        okLabel: 'Delete & Purge',
        okVariant: 'danger',
        acknowledge: { label: 'I understand.', required: true },
    };

    /** @param {object} [over] */
    function openEscalating(over) {
        return confirmAsk(Object.assign({
            message: 'Delete this library?',
            variant: 'danger',
            okLabel: 'Delete',
            okVariant: 'danger',
            checkbox: { label: 'Also purge scanned data', escalate: ESCALATION },
        }, over || {}));
    }

    function escalationEl() { return document.querySelector('.confirm-dialog__escalation'); }
    function optInEl() { return document.querySelector('.confirm-dialog__checkbox input'); }
    function ackEl() { return document.querySelector('.confirm-dialog__ack input'); }
    function okLabel() { return document.querySelector('.confirm-dialog__ok-label').textContent; }

    /** Check/uncheck the opt-in and fire the change the dialog listens for. */
    function setOptIn(checked) {
        const el = optInEl();
        el.checked = checked;
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function setAck(checked) {
        const el = ackEl();
        el.checked = checked;
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    it('hides the escalation and keeps OK enabled until the user opts in', async () => {
        const resPromise = openEscalating();

        expect(escalationEl().hidden).toBe(true);
        // The gentler action must not be gated by a warning nobody asked for.
        expect(okBtn().disabled).toBe(false);
        expect(okLabel()).toBe('Delete');

        cancelBtn().click();
        await resPromise;
    });

    it('reveals the warning and DISABLES OK the moment the option is checked', async () => {
        const resPromise = openEscalating();

        setOptIn(true);

        expect(escalationEl().hidden).toBe(false);
        expect(document.querySelectorAll('.confirm-dialog__escalation-list li')).toHaveLength(2);
        expect(escalationEl().textContent).toContain('This cannot be undone.');
        // The whole point: you cannot confirm the heavier action without answering.
        expect(okBtn().disabled).toBe(true);
        expect(okLabel()).toBe('Delete & Purge');

        cancelBtn().click();
        await resPromise;
    });

    it('enables OK once the acknowledgment is checked', async () => {
        const resPromise = openEscalating();

        setOptIn(true);
        setAck(true);

        expect(okBtn().disabled).toBe(false);

        okBtn().click();
        const res = await resPromise;
        expect(res.confirmed).toBe(true);
        expect(res.checkboxChecked).toBe(true);
    });

    it('clears the acknowledgment when the option is unchecked, so re-checking asks again', async () => {
        const resPromise = openEscalating();

        setOptIn(true);
        setAck(true);
        setOptIn(false);

        expect(escalationEl().hidden).toBe(true);
        expect(ackEl().checked).toBe(false);
        expect(okBtn().disabled).toBe(false);
        expect(okLabel()).toBe('Delete');

        // Re-opting in must land back on an unanswered acknowledgment.
        setOptIn(true);
        expect(ackEl().checked).toBe(false);
        expect(okBtn().disabled).toBe(true);

        cancelBtn().click();
        await resPromise;
    });

    it('passes the opt-in state to a task submit(), which runs before the dialog resolves', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: true });
        const resPromise = openEscalating({ task: { waitForExternal: false, submit } });

        setOptIn(true);
        setAck(true);
        okBtn().click();
        await resPromise;

        expect(submit).toHaveBeenCalledTimes(1);
        expect(submit.mock.calls[0][1]).toMatchObject({ checkboxChecked: true });
    });

    it('reports checkboxChecked false to submit() when the user never opted in', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: true });
        const resPromise = openEscalating({ task: { waitForExternal: false, submit } });

        okBtn().click();
        await resPromise;

        expect(submit.mock.calls[0][1]).toMatchObject({ checkboxChecked: false });
    });

    it('leaves a plain required checkbox (no escalate) gating OK exactly as before', async () => {
        const resPromise = confirmAsk({
            message: 'Purge?',
            okLabel: 'Purge',
            checkbox: { label: 'I understand', required: true },
        });

        expect(okBtn().disabled).toBe(true);
        expect(document.querySelector('.confirm-dialog__escalation')).toBeNull();

        setOptIn(true);
        expect(okBtn().disabled).toBe(false);

        cancelBtn().click();
        await resPromise;
    });
});

/**
 * The second action button, added for the dropped-files question ("Move here / Copy here /
 * Cancel"). Read `choice`, not `confirmed`: both actions are confirmations, which is what
 * keeps the thirty-odd callers that never pass an `altOk` reading what they always did.
 */
describe('confirmAsk — altOk, a second action button', () => {
    function altBtn() { return document.querySelector('.confirm-dialog__alt'); }

    /** A dialog that never asked for one must not grow a button. */
    it('is absent unless it is asked for', async () => {
        const res = confirmAsk({ message: 'Sure?' });
        expect(altBtn()).toBeNull();
        cancelBtn().click();
        await res;
    });

    /** A dialog that opens by itself would otherwise take an Enter meant for the page. */
    it.each([[undefined, '.confirm-dialog__ok'], ['cancel', '.confirm-dialog__cancel']])('opens with %s focused', async (initialFocus, selector) => {
        const res = confirmAsk({message: 'Clear?', altOk: {label: 'Keep'}, initialFocus});
        await new Promise(resolve => requestAnimationFrame(resolve));
        expect(document.activeElement).toBe(document.querySelector(selector));
        cancelBtn().click();
        await res;
    });

    it.each([['cancel', false], [undefined, true]])('opened on %s, Enter on a checked box confirms: %s', async (initialFocus, confirms) => {
        const res = confirmAsk({message: 'Remove?', checkbox: {label: 'Remove them', required: true}, initialFocus});
        const box = document.querySelector('.confirm-dialog__checkbox input');
        box.checked = true;
        box.dispatchEvent(new Event('change'));
        box.focus();
        box.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        cancelBtn().click();
        expect((await res).confirmed).toBe(confirms);
    });

    it('reports its own choice, and reports it as a confirmation', async () => {
        const res = confirmAsk({ message: 'Import?', okLabel: 'Copy here', altOk: { label: 'Move here' } });
        expect(altBtn().textContent).toBe('Move here');
        altBtn().click();

        const answer = await res;
        expect(answer.choice).toBe('alt');
        expect(answer.confirmed).toBe(true);
    });

    it('runs the alt task while showing its own spinner and submits its choice', async () => {
        const pending = deferred();
        const submit = vi.fn(() => pending.promise);
        const result = confirmAsk({
            message: 'Trash hidden files?',
            altOk: {label: 'Trash all', runsTask: true},
            task: {submit},
        });

        expect(document.querySelector('.confirm-dialog__alt-spinner').hidden).toBe(true);

        altBtn().click();
        expect(submit.mock.calls[0][1]).toMatchObject({choice: 'alt'});
        expect(altBtn().disabled).toBe(true);
        expect(document.querySelector('.confirm-dialog__alt-spinner').hidden).toBe(false);
        expect(spinnerEl().hidden).toBe(true);
        pending.resolve({ok: true});
        expect(await result).toMatchObject({choice: 'alt', confirmed: true});
    });

    it('sends the primary choice to a task', async () => {
        const submit = vi.fn().mockResolvedValue({ok: true});
        const result = confirmAsk({message: 'Trash shown?', task: {submit}});
        okBtn().click();

        expect(await result).toMatchObject({choice: 'ok'});
        expect(submit.mock.calls[0][1]).toMatchObject({choice: 'ok'});
    });

    it('keeps an alt task error in the dialog', async () => {
        const result = confirmAsk({
            message: 'Trash hidden files?',
            altOk: {label: 'Trash all', runsTask: true},
            task: {submit: async () => ({ok: false, error: 'Selection changed.'})},
        });
        let settled = false;
        result.then(() => { settled = true; });
        altBtn().click();
        await flush();

        expect(settled).toBe(false);
        expect(errorEl().textContent).toBe('Selection changed.');
        cancelBtn().click();
        await result;
    });

    it('still reports the primary action distinctly', async () => {
        const res = confirmAsk({ message: 'Import?', altOk: { label: 'Move here' } });
        okBtn().click();
        expect(await res).toMatchObject({ choice: 'ok', confirmed: true });
    });

    it('still reports a cancel distinctly', async () => {
        const res = confirmAsk({ message: 'Import?', altOk: { label: 'Move here' } });
        cancelBtn().click();
        expect(await res).toMatchObject({ choice: 'cancel', confirmed: false });
    });

    /**
     * Enter on a focused second button must do what the button says. Without a guard the
     * dialog's Enter handler routes every keypress to the PRIMARY action. A keyboard user
     * aiming at "Move here" would get a copy, which is the same class of bug the Cancel guard
     * above already exists for.
     */
    it('does not turn Enter on the second button into the primary action', async () => {
        const res = confirmAsk({ message: 'Import?', okLabel: 'Copy here', altOk: { label: 'Move here' } });
        altBtn().focus();
        document.querySelector('.confirm-backdrop')
            .dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        expect((await res).choice).toBe('alt');
    });

    /** The footer's buttons in order, each as its label and its role class. */
    function footerRow() {
        return [...document.querySelectorAll('.confirm-dialog__footer .btn')]
            .map((btn) => [btn.textContent.trim(), [...btn.classList].find((c) => c.startsWith('btn--'))]);
    }

    /** An alternative commit is the accent wash between Cancel and the one solid commit. */
    it('draws a secondary alternative between Cancel and the commit', async () => {
        const res = confirmAsk({ message: 'Import?', okLabel: 'Copy here', altOk: { label: 'Move here', variant: 'secondary' } });
        expect(footerRow()).toEqual([['Cancel', 'btn--ghost'], ['Move here', 'btn--secondary'], ['Copy here', 'btn--primary']]);
        cancelBtn().click();
        await res;
    });

    /** A caller that names no variant gets the alternative commit, never a second solid button. */
    it('draws an alternative with no variant as secondary', async () => {
        const res = confirmAsk({ message: 'Import?', altOk: { label: 'Move here' } });
        expect(altBtn().classList.contains('btn--secondary')).toBe(true);
        cancelBtn().click();
        await res;
    });

    it.each(['primary', 'warning'])('draws a %s alternative as secondary, so the row keeps one solid button', async (variant) => {
        const res = confirmAsk({ message: 'Import?', okVariant: 'warning', altOk: { label: 'Move here', variant } });
        expect(altBtn().classList.contains('btn--secondary')).toBe(true);
        expect(document.querySelectorAll('.confirm-dialog__footer :is(.btn--primary, .btn--primary-warning, .btn--primary-danger)')).toHaveLength(1);
        cancelBtn().click();
        await res;
    });

    /** A warning and a danger confirm match: each commit is solid in the dialog's own tone. */
    it.each(['warning', 'danger'])('draws a solid commit in the tone of a %s confirm', async (variant) => {
        const res = confirmAsk({ message: 'Sure?', variant });
        expect(footerRow()).toEqual([['Cancel', 'btn--ghost'], ['OK', `btn--primary-${variant}`]]);
        cancelBtn().click();
        await res;
    });

    /** Trash selected and Trash all are two destructive commits, and the row keeps one solid button. */
    it('keeps a danger alternative beside a danger commit', async () => {
        const res = confirmAsk({ message: 'Trash?', okVariant: 'danger', okLabel: 'Trash selected', altOk: { label: 'Trash all', variant: 'danger' } });
        expect(footerRow()).toEqual([['Cancel', 'btn--ghost'], ['Trash all', 'btn--danger'], ['Trash selected', 'btn--primary-danger']]);
        cancelBtn().click();
        await res;
    });

    /** A caller that gives no label gets no button, rather than a nameless one. */
    it('ignores an altOk with nothing to put on it', async () => {
        const res = confirmAsk({ message: 'Sure?', altOk: { label: '' } });
        expect(altBtn()).toBeNull();
        cancelBtn().click();
        await res;
    });

    /** Every existing caller reads `.confirmed`; the new field must not disturb that. */
    it('leaves the result shape of an ordinary dialog alone', async () => {
        const res = confirmAsk({ message: 'Sure?' });
        okBtn().click();

        expect(await res).toEqual({
            confirmed: true,
            choice: 'ok',
            checkboxChecked: false,
            toggles: {},
            inputValue: '',
        });
    });
});

/**
 * Plain named options below the main checkbox, such as Delete Tag's "Also remove it from the
 * titles in ..." boxes. Each is reported by name, so a caller never depends on their order on screen.
 */
describe('confirmAsk — toggles', () => {
    function toggleBox(name) {
        return document.querySelector(`[data-toggle-name="${name}"] input`);
    }

    it('renders each toggle with its label and opening state', async () => {
        const res = confirmAsk({
            message: 'Trash?',
            toggles: [
                { name: 'ask_connections', label: 'Ask Connections', checked: true },
                { name: 'clean_up', label: 'Clean Up' },
            ],
        });

        expect(toggleBox('ask_connections').checked).toBe(true);
        expect(toggleBox('clean_up').checked).toBe(false);
        expect(document.querySelector('[data-toggle-name="ask_connections"]').textContent).toContain('Ask Connections');

        cancelBtn().click();
        await res;
    });

    it('reports every toggle by name to submit() and in the result', async () => {
        const submit = vi.fn().mockResolvedValue({ ok: true });
        const res = confirmAsk({
            message: 'Trash?',
            toggles: [
                { name: 'ask_connections', label: 'Ask Connections' },
                { name: 'clean_up', label: 'Clean Up', checked: true },
            ],
            task: { waitForExternal: false, submit },
        });

        toggleBox('ask_connections').checked = true;
        toggleBox('clean_up').checked = false;
        okBtn().click();

        const expected = { ask_connections: true, clean_up: false };
        expect((await res).toggles).toEqual(expected);
        expect(submit.mock.calls[0][1].toggles).toEqual(expected);
    });

    it('shows a disabled toggle as a dead row that reports unchecked', async () => {
        const res = confirmAsk({
            message: 'Trash?',
            toggles: [{ name: 'ask_connections', label: 'Ask Connections', checked: true, disabled: true, reason: 'No connection.' }],
        });

        const row = document.querySelector('[data-toggle-name="ask_connections"]');
        expect(row.classList.contains('is-disabled')).toBe(true);
        expect(row.hasAttribute('title')).toBe(false);
        expect(row.nextElementSibling.textContent).toBe('No connection.');
        expect(toggleBox('ask_connections').getAttribute('aria-describedby')).toBe(row.nextElementSibling.id);
        expect(toggleBox('ask_connections').disabled).toBe(true);
        okBtn().click();

        expect((await res).toggles).toEqual({ ask_connections: false });
    });

    it('leaves the main checkbox reading its own box', async () => {
        const res = confirmAsk({
            message: 'Trash?',
            checkbox: { label: 'I understand', required: true },
            toggles: [{ name: 'clean_up', label: 'Clean Up', checked: true }],
        });

        const main = document.querySelector('.confirm-dialog__checkbox input');
        expect(main.closest('[data-toggle-name]')).toBeNull();
        expect(okBtn().disabled).toBe(true);
        main.checked = true;
        main.dispatchEvent(new Event('change'));
        okBtn().click();

        expect(await res).toMatchObject({ checkboxChecked: true, toggles: { clean_up: true } });
    });
});

/**
 * A caller can take its question down. The desktop shell asks the busy question in the page
 * and falls back to its own dialog when the page is slow, and the page's question then has to
 * go rather than stand beside the native one.
 */
describe('confirmAsk — signal', () => {
    it('cancels the dialog when the signal aborts', async () => {
        const controller = new AbortController();
        const res = confirmAsk({ message: 'Quit?', signal: controller.signal });

        controller.abort();

        expect((await res).choice).toBe('cancel');
        expect(document.querySelector('.confirm-backdrop--leaving')).not.toBeNull();
    });

    it('does not open at all on a signal that already aborted', async () => {
        const controller = new AbortController();
        controller.abort();

        const res = await confirmAsk({ message: 'Quit?', signal: controller.signal });

        expect(res.choice).toBe('cancel');
        expect(document.querySelector('.confirm-dialog')).toBeNull();
    });

    it('leaves an answered dialog alone when the signal aborts later', async () => {
        const controller = new AbortController();
        const res = confirmAsk({ message: 'Quit?', signal: controller.signal });
        okBtn().click();
        controller.abort();

        expect((await res).choice).toBe('ok');
    });
});

// A warning or danger confirm with a robot in its pool is an alert, led by the robot. Every
// other confirm draws the plain layout. Both are one left-aligned column with the title in it.
describe('confirmAsk — alert and plain layouts', () => {
    const POOLS = { confirm_warning: ['/r/warning-box.svg'], confirm_error: ['/r/error-cone.svg'] };
    let saved;

    function dialog() { return document.querySelector('.confirm-dialog'); }

    afterEach(() => {
        if (saved !== undefined) {
            window.mediaUiBootstrap.illustrations = saved;
            saved = undefined;
        }
    });

    function withPools() {
        saved = window.mediaUiBootstrap.illustrations;
        window.mediaUiBootstrap.illustrations = POOLS;
    }

    it.each([['danger', '/r/error-cone.svg'], ['warning', '/r/warning-box.svg']])('draws a %s confirm with a robot as the alert, with no badge or header', (variant, src) => {
        withPools();
        confirmAsk({ title: 'Delete Preset', message: 'Delete the preset?', variant });

        expect(dialog().classList.contains('confirm-dialog--alert')).toBe(true);
        const img = dialog().querySelector('.confirm-dialog__art > img.confirm-dialog__illustration');
        expect(img.getAttribute('src')).toBe(src);
        expect(img.getAttribute('width')).toBe('500');
        expect(img.getAttribute('height')).toBe('300');
        expect(dialog().querySelector('.confirm-dialog__icon')).toBeNull();
        expect(dialog().querySelector('.modal-header')).toBeNull();
        const title = dialog().querySelector('#confirm-title');
        expect(title.classList.contains('confirm-dialog__title')).toBe(true);
        expect(title.textContent).toBe('Delete Preset');
    });

    it('labels an untitled alert with its message', () => {
        withPools();
        confirmAsk({ message: '<b>Stop</b> the scan?', variant: 'warning' });

        const label = dialog().querySelector('#confirm-title');
        expect(label.classList.contains('confirm-dialog__message')).toBe(true);
        expect(label.textContent).toBe('<b>Stop</b> the scan?');
        expect(dialog().querySelector('.confirm-dialog__title')).toBeNull();
    });

    it.each([[true], [false]])('puts the list in a well and the options in the column, with the robot %s', (robot) => {
        if (robot) {
            withPools();
        }
        confirmAsk({
            message: 'Delete 3 files?', variant: 'danger', list: ['a.mkv', 'b.mkv', 'c.mkv'],
            checkbox: { label: 'Also remove from Sonarr' }, toggles: [{ name: 'tags', label: 'Keep tags' }],
        });

        expect(dialog().querySelectorAll('.confirm-dialog__text > .confirm-dialog__well > .confirm-dialog__list li')).toHaveLength(3);
        expect(dialog().querySelectorAll('.confirm-dialog__body > .confirm-dialog__checkbox')).toHaveLength(2);
        expect(dialog().querySelector('.confirm-dialog__options')).toBeNull();
    });

    it.each([['danger', 'Danger'], ['warning', 'Warning']])('draws a %s confirm with no robot as the plain dialog with its label', (variant, label) => {
        confirmAsk({ title: 'Delete Preset', message: 'Delete the preset?', variant });

        expect(dialog().classList.contains('confirm-dialog--plain')).toBe(true);
        expect(dialog().querySelector('.confirm-dialog__label').textContent).toBe(label);
        expect(dialog().querySelector('.confirm-dialog__illustration')).toBeNull();
        expect(dialog().querySelector('.confirm-dialog__icon')).toBeNull();
        expect(dialog().querySelector('.modal-header')).toBeNull();
        expect(dialog().querySelector('#confirm-title').textContent).toBe('Delete Preset');
    });

    it('draws the plain dialog when the caller opts out of the robot', () => {
        withPools();
        confirmAsk({ message: 'Delete?', variant: 'danger', illustration: false });

        expect(dialog().classList.contains('confirm-dialog--plain')).toBe(true);
        expect(dialog().querySelector('.confirm-dialog__illustration')).toBeNull();
    });

    it('draws every other variant as the plain dialog with no label', () => {
        withPools();
        confirmAsk({ title: 'Save Preset', message: 'Save it?', variant: 'primary' });

        expect(dialog().classList.contains('confirm-dialog--plain')).toBe(true);
        expect(dialog().querySelector('.confirm-dialog__label')).toBeNull();
        expect(dialog().querySelector('.confirm-dialog__illustration')).toBeNull();
        expect(dialog().querySelector('.confirm-dialog__icon')).toBeNull();
        expect(dialog().querySelector('.modal-header')).toBeNull();
        expect(dialog().querySelector('#confirm-title').textContent).toBe('Save Preset');
    });

    it('names an info confirm with its label', () => {
        confirmAsk({ message: 'Rescan the library?', variant: 'info' });

        expect(dialog().classList.contains('confirm-dialog--plain')).toBe(true);
        expect(dialog().querySelector('.confirm-dialog__label').textContent).toBe('Info');
    });
});

// Help and dependent options
//
// A confirm with options explains them the way a dialog does: a help button in the corner
// for the page, and a popover for each option.

describe('confirmAsk — help and escalation', () => {
    function dialog() { return document.querySelector('.confirm-dialog'); }
    function optIn() { return document.querySelector('.confirm-dialog__checkbox:not([data-toggle-name]) input'); }
    function setOptIn(checked) {
        optIn().checked = checked;
        optIn().dispatchEvent(new Event('change', { bubbles: true }));
    }

    afterEach(() => setHelpTopics([]));

    it('draws the help button of a page that claims the dialog in the corner', async () => {
        setHelpTopics(['dialog:delete-tag']);
        const res = confirmAsk({ message: 'Delete?', helpDialog: 'delete-tag' });

        const button = dialog().querySelector('.confirm-dialog__help .help-button');
        expect(button.getAttribute('data-help-topic')).toBe('dialog:delete-tag');

        cancelBtn().click();
        await res;
    });

    it('draws no corner for a dialog no page claims', async () => {
        const res = confirmAsk({ message: 'Delete?', helpDialog: 'delete-tag' });

        expect(dialog().querySelector('.confirm-dialog__help .help-button')).toBeNull();

        cancelBtn().click();
        await res;
    });

    it('says what each option that has help does in a line under it, with its text escaped', async () => {
        const res = confirmAsk({
            message: 'Delete?',
            checkbox: { label: 'Remove from Sonarr', help: 'Sonarr <stops> watching it.' },
            toggles: [{ name: 'notify', label: 'Clean Up', help: 'Plex rescans the folder.' }, { name: 'plain', label: 'Plain' }],
        });

        const note = dialog().querySelector('.confirm-dialog__checkbox + .confirm-dialog__note');
        expect(note.textContent).toBe('Sonarr <stops> watching it.');
        expect(note.querySelector('stops')).toBeNull();
        expect(dialog().querySelector('.confirm-dialog__checkbox input').getAttribute('aria-describedby')).toBe(note.id);
        expect(document.querySelector('[data-toggle-name="notify"] + .confirm-dialog__note').textContent).toBe('Plex rescans the folder.');
        expect(document.querySelector('[data-toggle-name="plain"] + .confirm-dialog__note')).toBeNull();
        expect(document.querySelector('.help-icon')).toBeNull();

        cancelBtn().click();
        await res;
    });

    it('turns OK red while the checkbox is checked and back when it is unchecked', async () => {
        const res = confirmAsk({
            message: 'Delete?',
            variant: 'warning',
            checkbox: { label: 'Remove from Sonarr', escalate: { okVariant: 'danger' } },
        });

        expect(okBtn().classList.contains('btn--primary-warning')).toBe(true);
        setOptIn(true);
        expect([okBtn().classList.contains('btn--primary-danger'), okBtn().classList.contains('btn--primary-warning')]).toEqual([true, false]);
        setOptIn(false);
        expect([okBtn().classList.contains('btn--primary-danger'), okBtn().classList.contains('btn--primary-warning')]).toEqual([false, true]);
        expect(document.querySelector('.confirm-dialog__escalation')).toBeNull();

        cancelBtn().click();
        await res;
    });

    it('leaves Enter on the help button to the help button', async () => {
        setHelpTopics(['dialog:delete-tag']);
        let settled = false;
        const res = confirmAsk({ message: 'Delete?', helpDialog: 'delete-tag' }).then((answer) => { settled = true; return answer; });
        const help = dialog().querySelector('.confirm-dialog__help .help-button');

        help.focus();
        help.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await flush();
        expect(settled).toBe(false);

        cancelBtn().click();
        expect((await res).confirmed).toBe(false);
    });
});

describe('confirmAsk — task option that follows a queued job (followJob)', () => {
    /** Sends a task progress event for job `jobId`, as the Mercure bridge does. */
    function progress(jobId, percent, message) {
        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: jobId, status: 'running', percent, message}),
        }));
    }

    function openFollowing(submit) {
        return confirmAsk({
            title: 'Purge Scanned Data',
            message: 'This permanently removes the scanned data.',
            okLabel: 'Purge Scanned Data',
            task: {followJob: true, jobStarting: 'The purge is queued.', submit},
        });
    }

    it('shows the queued job progress under the text and closes when the job completes', async () => {
        followedJobs.clear();
        const promise = openFollowing(() => Promise.resolve({ok: true, jobId: '12'}));
        okBtn().click();
        await flush();

        const progressEl = document.querySelector('.confirm-dialog__progress');
        expect(progressEl.hidden).toBe(false);
        expect(progressEl.textContent).toContain('The purge is queued.');
        expect(okBtn().hidden).toBe(true);
        expect(cancelBtn().textContent).toBe('Close');
        expect(cancelBtn().disabled).toBe(false);

        progress('12', 40, 'Removed 800 of 2,000 files.');
        progress('99', 90, 'Another job.');
        expect(progressEl.textContent).toContain('Removed 800 of 2,000 files.');
        expect(progressEl.querySelector('.progress__fill').style.width).toBe('40%');

        followedJobs.get('12')({status: 'completed', message: 'Purged the scanned data.'});
        const res = await promise;
        expect(res.confirmed).toBe(true);
        expect(res.jobId).toBe('12');
        expect(res.jobEnd).toEqual({status: 'completed', message: 'Purged the scanned data.'});
    });

    it('leaves the job running and answers its ID when Close is pressed before it ends', async () => {
        followedJobs.clear();
        const promise = openFollowing(() => Promise.resolve({ok: true, jobId: '13'}));
        okBtn().click();
        await flush();

        cancelBtn().click();
        const res = await promise;
        expect(res.confirmed).toBe(true);
        expect(res.jobId).toBe('13');
        expect(res.jobEnd).toBeNull();
    });

    it('shows how a failed job ended and answers it when the dialog is closed', async () => {
        followedJobs.clear();
        const promise = openFollowing(() => Promise.resolve({ok: true, jobId: '14'}));
        okBtn().click();
        await flush();

        followedJobs.get('14')({status: 'failed', message: 'The database is locked.'});
        expect(errorEl().textContent).toContain('The database is locked.');
        expect(document.querySelector('.confirm-dialog__progress').hidden).toBe(true);

        cancelBtn().click();
        const res = await promise;
        expect(res.jobId).toBe('14');
        expect(res.jobEnd).toEqual({status: 'failed', message: 'The database is locked.'});
    });

    it('closes as a plain task does when the request finished the work and queued no job', async () => {
        followedJobs.clear();
        const promise = openFollowing(() => Promise.resolve({ok: true}));
        okBtn().click();
        await flush();

        const res = await promise;
        expect(res.confirmed).toBe(true);
        expect(res.jobId).toBeUndefined();
        expect(followedJobs.size).toBe(0);
    });

    it('shows a refused request in the dialog and follows nothing', async () => {
        followedJobs.clear();
        openFollowing(() => Promise.resolve({ok: false, error: 'A removal of libraries is held.'}));
        okBtn().click();
        await flush();

        expect(errorEl().textContent).toContain('A removal of libraries is held.');
        expect(followedJobs.size).toBe(0);
        cancelBtn().click();
    });
});
