/**
 * The name Run Task gives the row a click selected, read from the path the grid holds for it. Its
 * own file, because it stands in for the grid's rows, which the other tests of the dialog do without.
 *
 * Mirrors: web/assets/js/app/task-picker.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {clearRowFocus, focusRowKey} from 'app/row-focus';
import {clearAll} from 'app/selection-model';
import 'app/task-picker';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

afterEach(() => {
    window.appState.pickerContextOverride = null;
    clearRowFocus();
    document.body.innerHTML = '';
});

describe('the name of the clicked row', () => {
    it.each([
        ['/tv/AC\\DC.mkv', 'AC\\DC.mkv'],
        ['C:/tv/Show.mkv', 'Show.mkv'],
    ])('of %s is %s', (path, name) => {
        installActionDelegation();
        clearAll();
        window.appState.taskDefinitions = [{key: 'rename', label: 'Rename Title', category: 'rename', task_picker_eligible: true, supports_multi_select: true}];
        document.body.innerHTML = `
            <button type="button" data-action="task-picker.configure-selection" data-task-key="rename">Rename Title</button>
            <table><tbody><tr class="media-row" data-row-id="41"></tr></tbody></table>`;
        document.querySelector('.media-row')?.setAttribute('data-file-path', path);
        focusRowKey('41');

        document.querySelector('button')?.click();

        expect(window.appState.pickerContextOverride).toEqual([{type: 'file', id: 41, path, name}]);
    });
});
