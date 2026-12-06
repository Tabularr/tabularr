/**
 * The Triggers page: the enabled switch, the row menu and the activity dialog.
 *
 * Mirrors: web/assets/js/app/settings-triggers.js
 *
 * The fixture is one row of `src/Web/Views/partials/settings/triggers/trigger-list.php`
 * and the activity modal, reduced to what the module reads.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import {
    deleteTrigger,
    handleTriggerAction,
    initTriggersPage,
    openActivity,
    openTriggerFromAddress,
    refreshTriggerList,
    rowFields,
    toggleTrigger,
} from 'app/settings-triggers';
import { confirmAsk } from 'app/confirm';
import { toast } from 'app/toast';
import { initTriggerWizard, openTriggerWizard } from 'app/trigger-wizard';
import { copyText } from 'app/clipboard';

vi.mock('app/confirm', () => ({
    confirmAsk: vi.fn(async (options) => {
        const outcome = await options.task.submit();
        return { confirmed: outcome.ok, error: outcome.error };
    }),
}));
vi.mock('app/toast', () => ({
    toast: { error: vi.fn(), success: vi.fn(), warning: vi.fn() },
}));
vi.mock('app/trigger-wizard', () => ({
    initTriggerWizard: vi.fn(),
    openTriggerWizard: vi.fn(),
    buildTriggerUrl: vi.fn((origin, base, trigger) => origin + base + '/triggers/' + trigger.uid),
    triggerUrlOrigin: vi.fn(() => 'http://192.168.1.10:7676'),
}));
vi.mock('app/clipboard', () => ({
    copyText: vi.fn(async () => true),
}));

/** @type {{trigger: ReturnType<typeof vi.fn>, ajax: ReturnType<typeof vi.fn>}} */
let htmx;

function renderPage() {
    document.body.innerHTML = `
<div class="settings-page">
  <div id="triggers-list">
    <table><tbody>
      <tr class="triggers-row" data-trigger-id="7" data-trigger-uid="4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87" data-trigger-name="Imports" data-trigger-source="sonarr"
          data-task-key="4b48ea81" data-preset-ids="4,5" data-token-id="2">
        <td><input type="checkbox" class="toggle-switch__input" data-action-change="triggers.toggle" checked></td>
        <td><div id="trigger-actions-7" class="triggers-actions-combo"
          data-trigger-combo="${JSON.stringify({ icon: '', options: [{ value: 'activity', label: 'Activity' }, { value: 'edit', label: 'Edit' }, { value: 'delete', label: 'Delete' }] }).replace(/"/g, '&quot;')}"></div></td>
      </tr>
    </tbody></table>
  </div>
  <div id="trigger-activity-modal" class="modal-backdrop" hidden>
    <div id="trigger-activity-body"><p>Old rows</p></div>
  </div>
</div>`;
}

/** @returns {HTMLElement} */
function row() {
    return /** @type {HTMLElement} */ (document.querySelector('.triggers-row'));
}

/** @returns {HTMLInputElement} */
function toggle() {
    return /** @type {HTMLInputElement} */ (document.querySelector('[data-action-change="triggers.toggle"]'));
}

/**
 * @param {boolean} ok
 * @param {string} [message]
 * @returns {ReturnType<typeof vi.fn>}
 */
function answer(ok, message = '') {
    const fetchMock = vi.fn(() => Promise.resolve({
        ok,
        status: ok ? 200 : 404,
        json: () => Promise.resolve(ok ? { ok: true, data: {} } : { ok: false, error: { message } }),
    }));
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

beforeEach(() => {
    vi.clearAllMocks();
    htmx = { trigger: vi.fn(), ajax: vi.fn(() => Promise.resolve()) };
    vi.stubGlobal('htmx', htmx);
    renderPage();
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('rowFields()', () => {
    it('reads the stored fields the wizard opens on', () => {
        expect(rowFields(row())).toEqual({
            id: 7, uid: '4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87', name: 'Imports', source: 'sonarr', taskKey: '4b48ea81', presetIds: ['4', '5'], tokenId: '2',
        });
    });

    it('reads no presets from an empty list', () => {
        row().dataset.presetIds = '';

        expect(rowFields(row()).presetIds).toEqual([]);
    });
});

describe('the enabled switch', () => {
    it('stores the new state and dims a disabled row', async () => {
        const fetchMock = answer(true);
        toggle().checked = false;
        await toggleTrigger(toggle());

        expect(String(fetchMock.mock.calls[0][0])).toBe('/ui/settings/triggers/7/enabled');
        expect(JSON.parse(String(fetchMock.mock.calls[0][1].body))).toEqual({ enabled: false });
        expect(row().classList.contains('is-disabled')).toBe(true);
    });

    it('takes away the sentence of a trigger Tabularr turned off once it is on again', async () => {
        answer(true);
        row().cells[0].insertAdjacentHTML('afterbegin', '<span data-turned-off-note>Tabularr turned this off.</span>');
        toggle().checked = true;
        await toggleTrigger(toggle());

        expect(row().querySelector('[data-turned-off-note]')).toBeNull();
    });

    it('puts the switch back and says why when the server refuses', async () => {
        answer(false, 'This trigger no longer exists.');
        toggle().checked = false;
        await toggleTrigger(toggle());

        expect(toggle().checked).toBe(true);
        expect(row().classList.contains('is-disabled')).toBe(false);
        expect(toast.error).toHaveBeenCalledWith('This trigger no longer exists.');
    });
});

describe('the row menu', () => {
    it('opens the wizard on the row for Edit', async () => {
        await handleTriggerAction(row(), 'edit');

        expect(openTriggerWizard).toHaveBeenCalledWith(rowFields(row()));
    });

    it('deletes after the confirmation and asks for the list again', async () => {
        const fetchMock = answer(true);
        await handleTriggerAction(row(), 'delete');

        expect(confirmAsk).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0][0])).toBe('/ui/settings/triggers/7/delete');
        expect(htmx.trigger).toHaveBeenCalledWith(document.getElementById('triggers-list'), 'triggers-refresh');
    });

    it('copies the URL, and records it copied only on a row that names an old one', async () => {
        const fetchMock = answer(true);
        await handleTriggerAction(row(), 'copy-url');

        expect(copyText).toHaveBeenCalledWith('http://192.168.1.10:7676/hooks/triggers/4f9c2e1a0b7d4c3e8a6f5b2d1c0e9a87');
        expect(fetchMock).not.toHaveBeenCalled();

        row().dataset.retiredHookPath = '/hooks/triggers/7';
        await handleTriggerAction(row(), 'copy-url');

        expect(String(fetchMock.mock.calls[0][0])).toBe('/ui/settings/triggers/7/url-copied');
        expect(htmx.trigger).toHaveBeenCalledWith(document.getElementById('triggers-list'), 'triggers-refresh');
    });

    it('says so and records nothing when the URL cannot be copied', async () => {
        const fetchMock = answer(true);
        vi.mocked(copyText).mockResolvedValueOnce(false);
        row().dataset.retiredHookPath = '/hooks/triggers/7';
        await handleTriggerAction(row(), 'copy-url');

        expect(toast.error).toHaveBeenCalled();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('says for each webhook Tabularr added whether the delete removed it or where it still is', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ ok: true, data: { id: 7, deleted: true, webhooks: [
                { line: 'Removed the webhook "Tabularr: Imports" from Sonarr.', error: false },
                { line: 'Sonarr 4K did not answer, so the webhook is still there. Remove it in Sonarr 4K under Settings → Connect.', error: true },
            ] } }),
        })));

        expect(await deleteTrigger(7, 'Imports')).toBe(true);

        // The confirmation closes as these show, so they join the page's stack rather than the
        // dialog, which would take them with it.
        expect(toast.success).toHaveBeenCalledWith('Removed the webhook "Tabularr: Imports" from Sonarr.', { placement: 'stack' });
        expect(toast.warning).toHaveBeenCalledWith('Sonarr 4K did not answer, so the webhook is still there. Remove it in Sonarr 4K under Settings → Connect.', { placement: 'stack' });
    });

    it('says before a Sonarr, Radarr, or Lidarr trigger is deleted that its webhook goes too', async () => {
        answer(true, '');

        await deleteTrigger(7, 'Imports', 'sonarr');
        await deleteTrigger(8, 'Subtitles', 'bazarr');

        expect(vi.mocked(confirmAsk).mock.calls[0][0].message)
            .toBe("This deletes the trigger “\u2068Imports\u2069” and its activity, and removes from Sonarr the webhook that Tabularr added for it. Its app's requests are refused from then on.");
        expect(vi.mocked(confirmAsk).mock.calls[1][0].message)
            .toBe("This deletes the trigger “\u2068Subtitles\u2069” and its activity. Its app's requests are refused from then on.");
    });

    it('keeps the list when the delete is refused', async () => {
        answer(false, 'Could not delete the trigger.');

        expect(await deleteTrigger(7, 'Imports')).toBe(false);
        expect(htmx.trigger).not.toHaveBeenCalled();
    });

    it('opens the activity dialog for Activity', async () => {
        await handleTriggerAction(row(), 'activity');

        expect(document.getElementById('trigger-activity-modal')?.hidden).toBe(false);
        expect(htmx.ajax).toHaveBeenCalledWith('GET', '/settings/triggers/7/activity', expect.objectContaining({ swap: 'innerHTML' }));
    });

    it('ignores a row without an id', async () => {
        row().dataset.triggerId = '';
        await handleTriggerAction(row(), 'edit');

        expect(openTriggerWizard).not.toHaveBeenCalled();
    });
});

describe('the activity dialog', () => {
    it('empties the previous trigger rows before loading the next', () => {
        openActivity(7);

        expect(document.getElementById('trigger-activity-body')?.textContent).toBe('');
        expect(htmx.ajax.mock.calls[0][2].target).toBe(document.getElementById('trigger-activity-body'));
    });
});

describe('openTriggerFromAddress()', () => {
    afterEach(() => history.replaceState(null, '', '/'));

    it('opens the wizard on the trigger the address names and drops the query', () => {
        history.replaceState(null, '', '/settings/triggers?edit_trigger=7&view=all');
        openTriggerFromAddress();

        expect(openTriggerWizard).toHaveBeenCalledWith(rowFields(row()));
        expect(window.location.search).toBe('?view=all');
    });

    it('opens nothing for a trigger that is gone, or with no trigger named', () => {
        history.replaceState(null, '', '/settings/triggers?edit_trigger=8');
        openTriggerFromAddress();
        openTriggerFromAddress();

        expect(openTriggerWizard).not.toHaveBeenCalled();
        expect(window.location.search).toBe('');
    });

    it('runs with the page', () => {
        history.replaceState(null, '', '/settings/triggers?edit_trigger=7');
        initTriggersPage();

        expect(openTriggerWizard).toHaveBeenCalledTimes(1);
    });
});

describe('the page', () => {
    it('builds the row menu and wires the wizard to refresh the list', () => {
        initTriggersPage();

        expect(document.getElementById('trigger-actions-7')?.classList.contains('combo-initialized')).toBe(true);
        expect(initTriggerWizard).toHaveBeenCalledWith({ onSaved: refreshTriggerList });
    });
});
