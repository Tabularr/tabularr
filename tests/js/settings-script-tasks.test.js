/**
 * The Script Tasks page while script tasks are off: Docker's Folder and Volume steps, and the
 * Restart button that is the system menu's own.
 *
 * Mirrors: web/assets/js/app/settings-script-tasks.js
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

import {installActionDelegation} from 'app/actions';
import {showSteps} from 'app/settings-script-tasks';
import {initSystemMenu} from 'app/system-menu';

installActionDelegation();

describe('the Folder and Volume steps', () => {
    beforeEach(() => {
        document.body.innerHTML =
            '<input type="radio" name="d" value="folder" data-action-change="script-tasks.show-steps" checked>'
            + '<input type="radio" name="d" value="volume" data-action-change="script-tasks.show-steps">'
            + '<ol data-script-tasks-steps="folder"></ol><ol data-script-tasks-steps="volume" hidden></ol>';
    });

    const shown = () => [...document.querySelectorAll('[data-script-tasks-steps]')]
        .filter((steps) => !steps.hidden)
        .map((steps) => steps.dataset.scriptTasksSteps);

    it('shows the chosen list alone', () => {
        showSteps('volume');
        expect(shown()).toEqual(['volume']);
        showSteps('folder');
        expect(shown()).toEqual(['folder']);
    });

    it('follows the radio', () => {
        const volume = document.querySelector('[value="volume"]');
        volume.checked = true;
        volume.dispatchEvent(new Event('change', {bubbles: true}));
        expect(shown()).toEqual(['volume']);
    });
});

describe('the Restart button', () => {
    const page = (item) => {
        document.body.innerHTML =
            '<div id="system-menu"><button id="system-menu-toggle"></button>'
            + '<div id="system-menu-panel" hidden>' + item + '</div></div>'
            + '<button id="step" data-action="system.restart"></button>';
        initSystemMenu();
    };

    it('chooses the menu item, whose confirmation is the only one', () => {
        page('<button class="system-menu-item" data-power-action="restart"></button>'
            + '<button class="system-menu-item" data-power-action="shutdown"></button>');
        const restart = vi.fn();
        const shutdown = vi.fn();
        document.querySelector('[data-power-action="restart"]').addEventListener('click', restart);
        document.querySelector('[data-power-action="shutdown"]').addEventListener('click', shutdown);

        document.getElementById('step').click();

        expect(restart).toHaveBeenCalledTimes(1);
        expect(shutdown).not.toHaveBeenCalled();
        expect(document.getElementById('system-menu-panel').hidden).toBe(true);
    });

    it('does nothing on a menu that offers no Restart', () => {
        page('<div class="menu-note"></div>');
        expect(() => document.getElementById('step').click()).not.toThrow();
    });
});

describe('Remove', () => {
    // Remove is offered only for a file that left the folder, and it deletes the user's switch
    // and approved fingerprint, which no check or restart writes again. A returned file is New.
    it('asks in red, because the record does not come back', async () => {
        const confirm = await import('app/confirm');
        const ask = vi.spyOn(confirm, 'confirmAsk').mockResolvedValue({confirmed: false});
        document.body.innerHTML = '<div class="script-tasks-row" data-script-file="Gone.php">'
            + '<button data-action="script-tasks.remove"></button></div>';
        const {removeScriptTask} = await import('app/settings-script-tasks');

        expect(await removeScriptTask(document.querySelector('button'))).toBe(false);

        expect(ask).toHaveBeenCalledTimes(1);
        expect(ask.mock.calls[0][0]).toMatchObject({title: 'Remove Script Task', variant: 'danger'});
        expect(ask.mock.calls[0][0].message).toBe('This removes the record of Gone.php, and its past runs show its key in place of its name.'
            + ' If the file comes back, it is New and waits to be switched on again.');
        ask.mockRestore();
    });
});
