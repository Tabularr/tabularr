/**
 * The file context menu's Open Task Log item, the keyboard route to the log a row's status
 * lane opens on a click.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

/** @type {any} */
let grid = null;
vi.mock('app/media-grid', async (importOriginal) => ({
    ...(await importOriginal()),
    getMediaGrid: () => grid,
}));

vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    openTaskPicker: vi.fn(),
    launchPinnedTask: vi.fn(),
}));

import {showContextMenu} from 'app/context-menus';
import {GridStore} from '../../web/assets/js/app/grid-store.js';

/**
 * Files 7 and 8 as copies of the grid's rows, with the same task state in the grid's store.
 *
 * @param {string} attrs
 */
function table(attrs) {
    const store = new GridStore(() => {});
    const job = /data-task-job-id="(\d+)"/.exec(attrs)?.[1];
    if (job) {
        store.setMany([7, 8], {lane: 'failed', taskJobId: job});
    }
    grid = {store, indexOfId: () => -1};
    document.body.innerHTML = `<div id="task-log-modal-anchor"></div>
        <div id="media-table-wrapper"><table><tbody>
            <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"${attrs}>
                <td class="col-select row-lane"></td></tr>
            <tr class="media-row" data-row-id="8" data-file-path="/library/Shows/Other.mkv"${attrs}>
                <td class="col-select row-lane"></td></tr>
        </tbody></table></div>`;
}

afterEach(() => {
    document.querySelectorAll('.ctx-menu').forEach((menu) => menu.remove());
    document.body.innerHTML = '';
    delete window.htmx;
    grid = null;
});

describe('Open Task Log', () => {
    it('opens the task log of the job the row names', () => {
        table(' data-row-status="failed" data-task-job-id="12"');
        window.htmx = {ajax: vi.fn()};

        showContextMenu(20, 20, [7], 'Episode.mkv');
        const item = document.querySelector('[data-action="task-log"]');
        expect(item?.textContent.trim()).toBe('Open Task Log');
        item.click();

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/task-log/12?media_file_id=7', {
            target: '#task-log-modal-anchor', swap: 'innerHTML',
        });
    });

    it('is absent from a row no task has touched', () => {
        table('');

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(document.querySelector('[data-action="task-log"]')).toBeNull();
    });

    /** Several files may name several jobs, so the item belongs to one row. */
    it('is absent from a menu for several files', () => {
        table(' data-row-status="failed" data-task-job-id="12"');

        showContextMenu(20, 20, [7, 8], '2 files selected');

        expect(document.querySelector('[data-action="task-log"]')).toBeNull();
    });
});
