/**
 * Tests for the Actions status line in task-picker.js.
 *
 * The line sits in the selection panel, which is hidden while nothing is selected, so a
 * message from a folder's own menu said there was never seen. A message the line cannot show
 * goes to a toast, and the next message replaces it, as it replaces the line.
 *
 * Mirrors: web/assets/js/app/task-picker.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const {toast, dismissToast} = vi.hoisted(() => ({
    toast: {error: vi.fn(() => document.createElement('div')), info: vi.fn(() => document.createElement('div')),
        success: vi.fn(() => document.createElement('div')), warning: vi.fn(() => document.createElement('div'))},
    dismissToast: vi.fn(),
}));

vi.mock('app/toast', async (importOriginal) => ({
    ...(await importOriginal()),
    toast,
    dismissToast,
}));

import {setActionsLine, setActionsStatus} from 'app/task-picker';

/** Mounts the selection panel with its Actions line, hidden as it is with nothing selected. */
function mountPanel(hidden) {
    document.body.innerHTML = `<div id="media-actions-panel"${hidden ? ' hidden' : ''}>
        <div class="inline-status" id="actions-status" role="status"></div></div>`;
    return /** @type {HTMLElement} */ (document.getElementById('actions-status'));
}

describe('the Actions status line', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    afterEach(() => {
        setActionsStatus('');
        document.body.innerHTML = '';
    });

    it('writes the line while the selection panel shows it, and says nothing in a toast', () => {
        const line = mountPanel(false);

        setActionsStatus('Could not load the files in this folder.', 'error');

        expect(line.textContent).toContain('Could not load the files in this folder.');
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('says a message in a toast of its tone while the selection panel is hidden', () => {
        const line = mountPanel(true);

        setActionsStatus('Could not load the files in this folder.', 'error');
        setActionsStatus('Copied 2 paths to clipboard.', 'success');
        setActionsStatus('Download started.');

        expect(toast.error).toHaveBeenCalledWith('Could not load the files in this folder.');
        expect(toast.success).toHaveBeenCalledWith('Copied 2 paths to clipboard.');
        expect(toast.info).toHaveBeenCalledWith('Download started.');
        expect(line.textContent).toBe('');
    });

    it('says a message in a toast on a page with no Actions line', () => {
        document.body.innerHTML = '';

        setActionsStatus('Clipboard copy failed.', 'error');

        expect(toast.error).toHaveBeenCalledWith('Clipboard copy failed.');
    });

    it('reads the escaped markup as the text a reader sees', () => {
        mountPanel(true);

        setActionsStatus('Renaming to A &amp; B &lt;Extras&gt;…', 'busy');

        expect(toast.info).toHaveBeenCalledWith('Renaming to A & B <Extras>…');
    });

    it('replaces the toast of a message still running with the next message, as it replaces the line', () => {
        mountPanel(true);
        const running = document.createElement('div');
        toast.info.mockReturnValueOnce(running);

        setActionsStatus('Queuing scan…', 'busy');
        setActionsStatus('Failed to queue scan.', 'error');

        expect(dismissToast).toHaveBeenCalledWith(running);
        expect(toast.error).toHaveBeenCalledWith('Failed to queue scan.');
    });

    it('takes the toast of a running message away when the line is cleared', () => {
        mountPanel(true);
        const running = document.createElement('div');
        toast.info.mockReturnValueOnce(running);

        setActionsStatus('Opening…', 'busy');
        setActionsStatus('');

        expect(dismissToast).toHaveBeenCalledWith(running);
        expect(toast.info).toHaveBeenCalledTimes(1);
    });

    it('lets a caller that says the message in its own toast write the line alone', () => {
        mountPanel(true);
        const running = document.createElement('div');
        toast.info.mockReturnValueOnce(running);

        setActionsStatus('Opening…', 'busy');
        setActionsLine('Could not open the item.', 'error');

        expect(toast.error).not.toHaveBeenCalled();
        expect(dismissToast).toHaveBeenCalledWith(running);
    });
});
